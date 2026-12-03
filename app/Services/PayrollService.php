<?php

namespace App\Services;

use App\Mail\PayslipMail;
use App\Models\Employee;
use App\Models\EmployeePayItem;
use App\Models\EmployeePayProfile;
use App\Models\EmployeeTaxId;
use App\Models\JobTitle;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayComponent;
use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Pay profiles, recurring pay items, payroll runs and payslips.
 *
 * A run covers one calendar month for everyone employed in it and moves draft -> calculated -> approved -> paid (or cancelled, or voided after
 * approval). Calculation uses the approved statutory rates in force on the last day of the month and the pay profile in force then; each payslip
 * keeps a copy of the rates, profile and employee details it used, so history never shifts. Approval needs a second person (when the policy is on),
 * blocks while anything is unresolved (missing profile, missed punches, negative net pay) and locks attendance up to the period end. Paying posts
 * one entry on a financial account; voiding a paid run posts its reversal. Payroll is organisation-wide, so these actions need access to every site.
 */
class PayrollService
{
    public const MOVES = ['approve' => [['calculated'], 'approved'], 'pay' => [['approved'], 'paid'], 'void' => [['approved', 'paid'], 'voided'], 'cancel' => [['draft', 'calculated'], 'cancelled']];
    public const PAY_TYPES = ['monthly' => 'Monthly salary', 'hourly' => 'Hourly rate', 'excluded' => 'Not paid through payroll'];
    public const MAX_EMAILS_PER_CALL = 100;

    public function __construct(private readonly StatutoryRateService $rates, private readonly TimekeepingService $time, private readonly LeaveService $leave, private readonly FinanceService $finance) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($u->siteIds() !== null) {
            throw new ApiError('Payroll is for users who can see every site.', 'FORBIDDEN', 403);
        }
    }

    private function date(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $this->fail($field, 'Dates look like 2026-12-31.');
        }

        return $v;
    }

    private function cents(mixed $v, string $field, bool $positive = false): int
    {
        if (! is_numeric($v) || (float) $v < 0 || (float) $v > 1000000000 || ($positive && (float) $v <= 0)) {
            $this->fail($field, $positive ? 'Enter an amount above zero.' : 'Enter an amount of zero or more.');
        }

        return (int) round((float) $v * 100);
    }

    // ------------------------------------------------------------ set-up

    public function saveComponent(User $by, ?PayComponent $c, array $in): PayComponent
    {
        $this->need($by, 'payroll.manage');
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9_-]{2,20}$/', $code)) {
            $this->fail('code', 'The code is 2 to 20 letters, digits, dashes or underscores.');
        }
        if (PayComponent::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('code', 'That code already exists.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name.');
        }
        if (! in_array($in['kind'] ?? '', ['earning', 'deduction'], true)) {
            $this->fail('kind', 'Choose earning or deduction.');
        }
        $data = ['code' => $code, 'name' => $name, 'kind' => $in['kind'], 'is_taxable' => $in['kind'] === 'earning' && filter_var($in['is_taxable'] ?? true, FILTER_VALIDATE_BOOLEAN), 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];
        $before = $c?->only(array_keys($data));
        $c = $c ? tap($c)->update($data) : PayComponent::create($data);
        Audit::record('pay_component.'.($before ? 'update' : 'create'), 'pay_component', $c->id, $before, $data);

        return $c;
    }

    /** Payslips already approved for the employee on or after this date make a change to their pay profile a correction, not a new rate. */
    private function lockedFor(int $employeeId, string $from): bool
    {
        return Payslip::where('employee_id', $employeeId)->whereIn('payroll_run_id', PayrollRun::whereIn('status', ['approved', 'paid'])->where('period_end', '>=', $from)->select('id'))->exists();
    }

    public function setProfile(User $by, Employee $e, array $in): EmployeePayProfile
    {
        $this->need($by, 'payroll.manage');
        $from = $this->date($in['effective_from'] ?? '', 'effective_from');
        if (! isset(self::PAY_TYPES[$in['pay_type'] ?? ''])) {
            $this->fail('pay_type', 'Choose how this person is paid.');
        }
        $type = $in['pay_type'];
        $base = $type === 'excluded' ? 0 : $this->cents($in['base'] ?? '', 'base', true);
        $cur = strtoupper(trim((string) ($in['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $this->fail('currency', 'Use a 3-letter currency code like KES.');
        }
        $mult = ($in['overtime_multiplier'] ?? '') === '' ? null : $in['overtime_multiplier'];
        if ($mult !== null && (! is_numeric($mult) || (float) $mult < 1 || (float) $mult > 4)) {
            $this->fail('overtime_multiplier', 'The overtime multiplier is from 1 to 4.');
        }
        $bool = fn ($k, $d = true) => array_key_exists($k, $in) ? filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) : $d;
        $data = ['pay_type' => $type, 'base_cents' => $base, 'currency' => $cur, 'overtime_multiplier' => $mult === null ? null : round((float) $mult, 2), 'pays_paye' => $bool('pays_paye'), 'pays_nssf' => $bool('pays_nssf'), 'pays_shif' => $bool('pays_shif'),
            'pays_housing' => $bool('pays_housing'), 'personal_relief' => $bool('personal_relief'), 'insurance_premium_cents' => ($in['insurance_premium'] ?? '') === '' ? 0 : $this->cents($in['insurance_premium'], 'insurance_premium')];

        return DB::transaction(function () use ($by, $e, $from, $data) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            if ($this->lockedFor($e->id, $from)) {
                throw new ApiError('Pay for that period is already approved. Use a one-off adjustment on the next run, or a later effective date.', 'LOCKED', 409);
            }
            $row = EmployeePayProfile::where('employee_id', $e->id)->where('effective_from', $from)->first();
            $before = $row?->only(array_keys($data));
            $row = $row ? tap($row)->update($data) : EmployeePayProfile::create($data + ['employee_id' => $e->id, 'effective_from' => $from, 'created_by' => $by->id]);
            Audit::record('pay_profile.'.($before ? 'update' : 'create'), 'employee', $e->id, $before, $data + ['effective_from' => $from]);

            return $row;
        });
    }

    public function profileFor(int $employeeId, string $date): ?EmployeePayProfile
    {
        return EmployeePayProfile::where('employee_id', $employeeId)->where('effective_from', '<=', $date)->orderByDesc('effective_from')->first();
    }

    public function saveTaxIds(User $by, Employee $e, array $in): EmployeeTaxId
    {
        $this->need($by, 'payroll.manage');
        $clean = function (string $k, int $max) use ($in) {
            $v = strtoupper(trim((string) ($in[$k] ?? '')));
            if ($v !== '' && (! preg_match('/^[A-Z0-9\/-]+$/', $v) || mb_strlen($v) > $max)) {
                $this->fail($k, 'Use letters, digits, dashes and slashes only (up to '.$max.').');
            }

            return $v ?: null;
        };
        $data = ['kra_pin' => $clean('kra_pin', 20), 'nssf_number' => $clean('nssf_number', 30), 'shif_number' => $clean('shif_number', 30)];
        if ($data['kra_pin'] && EmployeeTaxId::where('kra_pin', $data['kra_pin'])->where('employee_id', '!=', $e->id)->exists()) {
            $this->fail('kra_pin', 'Another employee already has that PIN.');
        }
        $row = EmployeeTaxId::updateOrCreate(['employee_id' => $e->id], $data);
        Audit::record('tax_ids.save', 'employee', $e->id, null, ['kra_pin' => (bool) $data['kra_pin'], 'nssf' => (bool) $data['nssf_number'], 'shif' => (bool) $data['shif_number']]);

        return $row;
    }

    public function addItem(User $by, Employee $e, int $componentId, mixed $amount, mixed $from, mixed $to, ?string $note): EmployeePayItem
    {
        $this->need($by, 'payroll.manage');
        $c = PayComponent::find($componentId);
        if (! $c || ! $c->is_active) {
            $this->fail('pay_component_id', 'Choose an active pay component.');
        }
        $start = $this->date($from, 'starts_on');
        $end = ($to ?? '') === '' ? null : $this->date($to, 'ends_on');
        if ($end && $end < $start) {
            $this->fail('ends_on', 'The end cannot be before the start.');
        }
        $item = EmployeePayItem::create(['employee_id' => $e->id, 'pay_component_id' => $c->id, 'amount_cents' => $this->cents($amount, 'amount', true), 'starts_on' => $start, 'ends_on' => $end, 'note' => $note ? mb_substr(trim($note), 0, 255) : null]);
        Audit::record('pay_item.add', 'employee', $e->id, null, ['component' => $c->code, 'amount_cents' => $item->amount_cents, 'from' => $start, 'to' => $end]);

        return $item;
    }

    public function endItem(User $by, EmployeePayItem $item, mixed $on): EmployeePayItem
    {
        $this->need($by, 'payroll.manage');
        $d = $this->date($on, 'ends_on');
        if ($d < $item->starts_on->format('Y-m-d')) {
            $this->fail('ends_on', 'The end cannot be before the start.');
        }
        $item->update(['ends_on' => $d]);
        Audit::record('pay_item.end', 'employee', $item->employee_id, null, ['item' => $item->id, 'ends_on' => $d]);

        return $item;
    }

    // ------------------------------------------------------------ runs

    public function createRun(User $by, mixed $periodStart, ?string $currency = null): PayrollRun
    {
        $this->need($by, 'payroll.manage');
        $start = Carbon::parse($this->date($periodStart, 'period_start'));
        if ($start->day !== 1) {
            $this->fail('period_start', 'A pay period is a calendar month: start on the 1st.');
        }
        $end = $start->copy()->endOfMonth();
        if ($end->gt(now())) {
            $this->fail('period_start', 'That month has not finished yet.');
        }
        $cur = strtoupper(trim((string) $currency)) ?: (string) Site::query()->value('currency');
        if (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $this->fail('currency', 'Use a 3-letter currency code like KES.');
        }

        return DB::transaction(function () use ($by, $start, $end, $cur) {
            if (PayrollRun::where('period_start', $start->toDateString())->whereNotIn('status', ['cancelled', 'voided'])->lockForUpdate()->exists()) {
                $this->fail('period_start', 'There is already a payroll run for that month.');
            }
            $r = PayrollRun::create(['period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'currency' => $cur, 'created_by' => $by->id]);
            $r->update(['number' => 'PR-'.$start->format('Ym').'-'.str_pad((string) $r->id, 3, '0', STR_PAD_LEFT)]);
            Audit::record('payroll.create', 'payroll_run', $r->id, null, ['number' => $r->number]);

            return $r;
        });
    }

    /** Change the month or currency of a run that is not yet approved. The figures are stale afterwards, so it goes back to draft to be calculated again. */
    public function amendRun(User $by, PayrollRun $run, mixed $periodStart, ?string $currency = null): PayrollRun
    {
        $this->need($by, 'payroll.manage');
        $start = Carbon::parse($this->date($periodStart, 'period_start'));
        if ($start->day !== 1) {
            $this->fail('period_start', 'A pay period is a calendar month: start on the 1st.');
        }
        $end = $start->copy()->endOfMonth();
        if ($end->gt(now())) {
            $this->fail('period_start', 'That month has not finished yet.');
        }
        $cur = strtoupper(trim((string) $currency)) ?: $run->currency;
        if (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $this->fail('currency', 'Use a 3-letter currency code like KES.');
        }

        return DB::transaction(function () use ($by, $run, $start, $end, $cur) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if (! in_array($run->status, ['draft', 'calculated'], true)) {
                $this->fail('status', "A {$run->status} run can no longer be edited.");
            }
            if (PayrollRun::where('id', '!=', $run->id)->where('period_start', $start->toDateString())->whereNotIn('status', ['cancelled', 'voided'])->lockForUpdate()->exists()) {
                $this->fail('period_start', 'There is already a payroll run for that month.');
            }
            $before = ['period_start' => $run->period_start?->toDateString(), 'currency' => $run->currency];
            $run->update(['period_start' => $start->toDateString(), 'period_end' => $end->toDateString(), 'currency' => $cur, 'status' => 'draft']);
            Audit::record('payroll.edit', 'payroll_run', $run->id, $before, ['period_start' => $start->toDateString(), 'currency' => $cur], null, null, $by->id);

            return $run;
        });
    }

    public function addAdjustment(User $by, PayrollRun $run, int $employeeId, string $kind, string $label, mixed $amount, bool $taxable, string $reason): PayrollAdjustment
    {
        $this->need($by, 'payroll.manage');
        if (! in_array($kind, ['earning', 'deduction'], true)) {
            $this->fail('kind', 'Choose earning or deduction.');
        }
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80 || trim($reason) === '') {
            $this->fail('label', 'Give a label and a reason.');
        }
        $cents = $this->cents($amount, 'amount', true);

        return DB::transaction(function () use ($by, $run, $employeeId, $kind, $label, $cents, $taxable, $reason) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if (! in_array($run->status, ['draft', 'calculated'], true)) {
                throw new ApiError('This run can no longer be changed.', 'BAD_STATE', 409);
            }
            Employee::findOrFail($employeeId);
            $a = PayrollAdjustment::create(['payroll_run_id' => $run->id, 'employee_id' => $employeeId, 'kind' => $kind, 'label' => $label, 'amount_cents' => $cents, 'is_taxable' => $kind === 'earning' && $taxable, 'reason' => mb_substr(trim($reason), 0, 255), 'created_by' => $by->id]);
            $run->update(['status' => 'draft']);   // the figures are stale until it is calculated again
            Audit::record('payroll.adjust', 'payroll_run', $run->id, null, ['employee' => $employeeId, 'kind' => $kind, 'amount_cents' => $cents], $reason);

            return $a;
        });
    }

    public function removeAdjustment(User $by, PayrollAdjustment $a): void
    {
        $this->need($by, 'payroll.manage');
        DB::transaction(function () use ($a) {
            $run = PayrollRun::lockForUpdate()->findOrFail($a->payroll_run_id);
            if (! in_array($run->status, ['draft', 'calculated'], true)) {
                throw new ApiError('This run can no longer be changed.', 'BAD_STATE', 409);
            }
            Audit::record('payroll.adjust_remove', 'payroll_run', $run->id, ['label' => $a->label, 'amount_cents' => $a->amount_cents]);
            $a->delete();
            $run->update(['status' => 'draft']);
        });
    }

    private function overlapDays(string $from, string $to, Carbon|string $a, Carbon|string $b): float
    {
        $s = max($from, $a instanceof Carbon ? $a->toDateString() : $a);
        $e = min($to, $b instanceof Carbon ? $b->toDateString() : $b);

        return $s > $e ? 0.0 : $this->leave->workingDays($s, $e);
    }

    public function calculate(User $by, PayrollRun $run): PayrollRun
    {
        $this->need($by, 'payroll.manage');

        return DB::transaction(function () use ($by, $run) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if (! in_array($run->status, ['draft', 'calculated'], true)) {
                throw new ApiError("A run that is {$run->status} cannot be calculated.", 'BAD_STATE', 409);
            }
            $ps = $run->period_start->format('Y-m-d');
            $pe = $run->period_end->format('Y-m-d');
            $rates = $this->rates->allFor($pe);
            $rateParams = collect($rates)->map(fn ($r) => $r->params)->all();
            $rateInfo = collect($rates)->map(fn ($r) => ['id' => $r->id, 'effective_from' => $r->effective_from->format('Y-m-d'), 'source' => $r->source, 'params' => $r->params])->values()->all();
            $sheet = collect($this->time->timesheet($by, $ps, $pe))->keyBy('employee_id');
            $unpaidTypes = LeaveType::where('is_paid', false)->pluck('id')->all();
            $total = $this->leave->workingDays($ps, $pe);
            $titles = JobTitle::pluck('name', 'id');
            $issues = [];
            Payslip::where('payroll_run_id', $run->id)->delete();
            $sum = ['gross' => 0, 'net' => 0, 'cost' => 0, 'n' => 0];
            $people = Employee::whereIn('status', ['active', 'suspended', 'left'])->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $pe))->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $ps))->orderBy('id')->get();
            foreach ($people as $e) {
                $p = $this->profileFor($e->id, $pe);
                if (! $p) {
                    $issues[] = "{$e->display_name} ({$e->number}) has no pay profile.";
                    continue;
                }
                if ($p->pay_type === 'excluded') {
                    continue;
                }
                if ($p->currency !== $run->currency) {
                    $issues[] = "{$e->display_name} is paid in {$p->currency}, this run is in {$run->currency}.";
                    continue;
                }
                $from = max($ps, $e->start_date?->format('Y-m-d') ?? $ps);
                $to = min($pe, $e->end_date?->format('Y-m-d') ?? $pe);
                $empDays = $from > $to ? 0.0 : $this->leave->workingDays($from, $to);
                if ($empDays <= 0 && $p->pay_type === 'monthly') {
                    continue;
                }
                $lines = [];
                $taxable = 0;
                $non = 0;
                $other = 0;
                $warn = [];
                if ($p->pay_type === 'monthly') {
                    $basic = $total > 0 && $empDays < $total ? PayrollCalculator::round($p->base_cents * $empDays / $total) : $p->base_cents;
                    $lines[] = ['section' => 'earning', 'label' => 'Basic salary'.($empDays < $total ? " ($empDays of $total working days)" : ''), 'amount_cents' => $basic, 'taxable' => true];
                    $taxable += $basic;
                    $unpaid = 0.0;
                    foreach (LeaveRequest::where('employee_id', $e->id)->where('status', 'approved')->whereIn('leave_type_id', $unpaidTypes)->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)->get() as $lr) {
                        $unpaid += $lr->half_day ? 0.5 : $this->overlapDays($from, $to, $lr->starts_on, $lr->ends_on);
                    }
                    if ($unpaid > 0 && $total > 0) {
                        $cut = min($basic, PayrollCalculator::round($p->base_cents * $unpaid / $total));
                        $lines[] = ['section' => 'earning', 'label' => "Unpaid leave ($unpaid days)", 'amount_cents' => -$cut, 'taxable' => true];
                        $taxable -= $cut;
                    }
                } else {
                    $row = $sheet[$e->id] ?? null;
                    $hours = (float) ($row['hours'] ?? 0);
                    $ot = min($hours, (float) ($row['overtime_hours'] ?? 0));
                    if (($row['open'] ?? 0) > 0) {
                        $issues[] = "{$e->display_name} has {$row['open']} attendance record(s) without a clock-out in this period.";
                    }
                    $reg = PayrollCalculator::round(($hours - $ot) * $p->base_cents);
                    $lines[] = ['section' => 'earning', 'label' => 'Hours worked ('.round($hours - $ot, 2).' h at '.number_format($p->base_cents / 100, 2).')', 'amount_cents' => $reg, 'taxable' => true];
                    $taxable += $reg;
                    if ($ot > 0) {
                        $otPay = PayrollCalculator::round($ot * $p->base_cents * ($p->overtime_multiplier ?? 1.0));
                        $lines[] = ['section' => 'earning', 'label' => 'Overtime ('.round($ot, 2).' h x '.($p->overtime_multiplier ?? 1.0).')', 'amount_cents' => $otPay, 'taxable' => true];
                        $taxable += $otPay;
                    }
                }
                $comps = PayComponent::pluck(null, 'id');
                foreach (EmployeePayItem::where('employee_id', $e->id)->where('starts_on', '<=', $pe)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $ps))->get() as $it) {
                    $c = $comps[$it->pay_component_id] ?? null;
                    if (! $c) {
                        continue;
                    }
                    $lines[] = ['section' => $c->kind, 'label' => $c->name, 'amount_cents' => $it->amount_cents, 'taxable' => $c->kind === 'earning' && $c->is_taxable];
                    if ($c->kind === 'earning') {
                        $c->is_taxable ? $taxable += $it->amount_cents : $non += $it->amount_cents;
                    } else {
                        $other += $it->amount_cents;
                    }
                }
                foreach (PayrollAdjustment::where('payroll_run_id', $run->id)->where('employee_id', $e->id)->get() as $a) {
                    $lines[] = ['section' => $a->kind, 'label' => $a->label.' (one-off)', 'amount_cents' => $a->amount_cents, 'taxable' => $a->is_taxable];
                    if ($a->kind === 'earning') {
                        $a->is_taxable ? $taxable += $a->amount_cents : $non += $a->amount_cents;
                    } else {
                        $other += $a->amount_cents;
                    }
                }
                foreach (app(StaffChargeService::class)->plannedFor($run->id, $e->id) as $d) {      // what the person owes the business, taken from pay
                    $lines[] = ['section' => 'deduction', 'label' => 'Staff charge: '.mb_substr((string) (\App\Models\StaffCharge::find($d->staff_charge_id)?->reason ?: 'owed to the business'), 0, 60), 'amount_cents' => $d->amount_cents, 'taxable' => false];
                    $other += $d->amount_cents;
                }
                $r = PayrollCalculator::compute(['taxable_cents' => max(0, $taxable), 'nontaxable_cents' => $non, 'other_deductions_cents' => $other, 'pays_paye' => $p->pays_paye, 'pays_nssf' => $p->pays_nssf, 'pays_shif' => $p->pays_shif,
                    'pays_housing' => $p->pays_housing, 'personal_relief' => $p->personal_relief, 'insurance_premium_cents' => $p->insurance_premium_cents, 'rates' => $rateParams]);
                if ($r['net_cents'] < 0) {
                    $warn[] = 'Deductions are more than pay: net pay is negative.';
                    $issues[] = "{$e->display_name}: deductions are more than pay.";
                }
                foreach ([['paye_cents', 'PAYE'], ['nssf_employee_cents', 'NSSF'], ['shif_cents', 'SHIF'], ['housing_employee_cents', 'Housing levy']] as [$k, $l]) {
                    $r[$k] > 0 && $lines[] = ['section' => 'statutory', 'label' => $l, 'amount_cents' => $r[$k], 'taxable' => false];
                }
                $ids = EmployeeTaxId::where('employee_id', $e->id)->first();
                $slip = Payslip::create(['payroll_run_id' => $run->id, 'employee_id' => $e->id, 'lines' => $lines, 'warnings' => $warn ?: null, 'email_status' => $e->email ? 'pending' : 'no_email', 'snapshot' => [
                    'employee' => ['number' => $e->number, 'name' => $e->display_name, 'email' => $e->email, 'job_title' => $titles[$e->job_title_id] ?? null, 'kra_pin' => $ids?->kra_pin, 'nssf_number' => $ids?->nssf_number, 'shif_number' => $ids?->shif_number],
                    'profile' => $p->only(['pay_type', 'base_cents', 'currency', 'overtime_multiplier', 'pays_paye', 'pays_nssf', 'pays_shif', 'pays_housing', 'personal_relief', 'insurance_premium_cents', 'effective_from']),
                    'period' => ['start' => $ps, 'end' => $pe, 'currency' => $run->currency], 'rates' => $rateInfo,
                ]] + $r);
                $slip->update(['number' => 'PS-'.str_pad((string) $slip->id, 6, '0', STR_PAD_LEFT)]);
                $sum['gross'] += $r['gross_cents'];
                $sum['net'] += $r['net_cents'];
                $sum['cost'] += $r['gross_cents'] + $r['nssf_employer_cents'] + $r['housing_employer_cents'];
                $sum['n']++;
            }
            if ($sum['n'] === 0 && ! $issues) {
                $issues[] = 'No employee is paid in this period; add pay profiles first.';
            }
            $run->update(['status' => 'calculated', 'issues' => $issues ?: null, 'payslip_count' => $sum['n'], 'gross_cents' => $sum['gross'], 'net_cents' => $sum['net'], 'employer_cost_cents' => $sum['cost'], 'calculated_by' => $by->id, 'calculated_at' => now()]);
            Audit::record('payroll.calculate', 'payroll_run', $run->id, null, ['payslips' => $sum['n'], 'net_cents' => $sum['net'], 'issues' => count($issues)]);

            return $run;
        });
    }

    public function act(User $by, PayrollRun $run, string $action, ?string $reason = null, ?int $accountId = null, ?string $reference = null): PayrollRun
    {
        $move = self::MOVES[$action] ?? $this->fail('action', 'Unknown action.');
        $this->need($by, $action === 'cancel' ? 'payroll.manage' : 'payroll.approve');
        $reason = trim((string) $reason);
        if (in_array($action, ['cancel', 'void'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }
        if (in_array($action, ['pay', 'void'], true) && ! $by->allows('finance.manage')) {
            throw new ApiError('Paying or reversing a payroll also needs finance access.', 'FORBIDDEN', 403);
        }

        return DB::transaction(function () use ($by, $run, $action, $move, $reason, $accountId, $reference) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if (! in_array($run->status, $move[0], true)) {
                throw new ApiError("Cannot $action a run that is {$run->status}.", 'BAD_STATE', 409);
            }
            $patch = ['status' => $move[1], 'status_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null];
            if ($action === 'approve') {
                if ($run->issues) {
                    throw new ApiError('Resolve the issues listed on the run first, then calculate again.', 'BAD_STATE', 409);
                }
                if ($run->payslip_count < 1 || Payslip::where('payroll_run_id', $run->id)->where('net_cents', '<', 0)->exists()) {
                    throw new ApiError('There is nothing to approve, or a payslip has negative net pay.', 'BAD_STATE', 409);
                }
                if (Setting::needsSecond($by) && in_array($by->id, [$run->created_by, $run->calculated_by], true)) {
                    throw new ApiError('Someone who did not prepare this payroll must approve it.', 'SELF_APPROVAL', 403);
                }
                $patch += ['approved_by' => $by->id, 'approved_at' => now()];
                $end = $run->period_end->format('Y-m-d');
                $lock = Setting::get('attendance_locked_until');
                Setting::put('attendance_locked_until', $lock && $lock > $end ? $lock : $end);
            }
            if ($action === 'pay') {
                if (! $accountId) {
                    $this->fail('account', 'Choose the account the salaries are paid from.');
                }
                $acct = $this->finance->lockAccountFor($by, $accountId);
                if ($acct->currency !== $run->currency) {
                    throw new ApiError('That account is in '.$acct->currency.', the payroll is in '.$run->currency.'.', 'CURRENCY_MISMATCH', 422);
                }
                $e = $this->finance->postEntry($acct, -$run->net_cents, 'payroll', $by, ['ref_type' => 'payroll_run', 'ref_id' => $run->id, 'reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'reason' => 'Payroll '.$run->number]);
                $patch += ['financial_account_id' => $acct->id, 'payment_reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'payment_entry_id' => $e->id, 'paid_by' => $by->id, 'paid_at' => now()];
            }
            if ($action === 'void' && $run->payment_entry_id) {
                $acct = $this->finance->lockAccountFor($by, (int) $run->financial_account_id);
                $this->finance->postEntry($acct, $run->net_cents, 'reversal', $by, ['reverses_id' => $run->payment_entry_id, 'ref_type' => 'payroll_run', 'ref_id' => $run->id, 'reason' => mb_substr($reason, 0, 255)]);
            }
            if ($action === 'approve') {
                app(StaffChargeService::class)->recover($by, $run);
            }
            if ($action === 'void') {
                app(StaffChargeService::class)->restore($by, $run);
            }
            $before = ['status' => $run->status];
            $run->update($patch);
            Audit::record("payroll.$action", 'payroll_run', $run->id, $before, ['status' => $move[1]], $reason ?: null);

            return $run;
        });
    }

    // ------------------------------------------------------------ payslips by email

    /**
     * Email payslips that have not been sent (or failed). A run must be approved or paid. At most MAX_EMAILS_PER_CALL per call; call again for the rest.
     *
     * @return array{sent: int, failed: int, no_email: int, remaining: int}
     */
    public function sendPayslips(User $by, PayrollRun $run, ?int $payslipId = null, bool $resend = false): array
    {
        $this->need($by, 'payroll.manage');
        $run = PayrollRun::findOrFail($run->id);
        if (! in_array($run->status, ['approved', 'paid'], true)) {
            throw new ApiError('Payslips can be sent once the run is approved.', 'BAD_STATE', 409);
        }
        $q = Payslip::where('payroll_run_id', $run->id)->when($payslipId, fn ($x) => $x->where('id', $payslipId))->orderBy('id');
        $resend || $payslipId ? null : $q->whereIn('email_status', ['pending', 'failed']);
        $out = ['sent' => 0, 'failed' => 0, 'no_email' => 0, 'remaining' => 0];
        if ($payslipId && ! $resend) {
            $q->where('email_status', '!=', 'sent');
        }
        $batch = (clone $q)->limit(self::MAX_EMAILS_PER_CALL)->get();
        $out['no_email'] = Payslip::where('payroll_run_id', $run->id)->where('email_status', 'no_email')->when($payslipId, fn ($x) => $x->where('id', $payslipId))->count();   // people with no address are counted every time, not only when first found
        foreach ($batch as $s) {
            $emp = Employee::find($s->employee_id);
            $to = trim((string) $emp?->email);
            if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $out['no_email'] += $s->email_status === 'no_email' ? 0 : 1;
                $s->update(['email_status' => 'no_email', 'email_error' => 'The employee has no valid email address.']);
                continue;
            }
            try {
                Mail::to($to)->send(new PayslipMail($s, $run));
                $s->update(['email_status' => 'sent', 'emailed_at' => now(), 'email_error' => null, 'email_attempts' => $s->email_attempts + 1]);
                $out['sent']++;
            } catch (\Throwable $e) {
                $s->update(['email_status' => 'failed', 'email_error' => mb_substr($e->getMessage(), 0, 250), 'email_attempts' => $s->email_attempts + 1]);
                $out['failed']++;
            }
        }
        $out['remaining'] = $resend && ! $payslipId ? max(0, $q->count() - $batch->count()) : Payslip::where('payroll_run_id', $run->id)->whereIn('email_status', ['pending', 'failed'])->count() - $out['failed'];
        Audit::record('payroll.email', 'payroll_run', $run->id, null, $out);

        return $out;
    }

    // ------------------------------------------------------------ reports

    /** What is owed to each authority for a run, employee and employer shares. @return array<string, array<string, int>> */
    public function statutorySummary(PayrollRun $run): array
    {
        $q = Payslip::where('payroll_run_id', $run->id);

        return [
            'PAYE' => ['employee' => (int) (clone $q)->sum('paye_cents'), 'employer' => 0],
            'NSSF' => ['employee' => (int) (clone $q)->sum('nssf_employee_cents'), 'employer' => (int) (clone $q)->sum('nssf_employer_cents')],
            'SHIF' => ['employee' => (int) (clone $q)->sum('shif_cents'), 'employer' => 0],
            'Housing levy' => ['employee' => (int) (clone $q)->sum('housing_employee_cents'), 'employer' => (int) (clone $q)->sum('housing_employer_cents')],
        ];
    }

    public function registerCsv(PayrollRun $run): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['payslip', 'employee_number', 'name', 'kra_pin', 'nssf_number', 'shif_number', 'gross', 'taxable_pay', 'paye', 'nssf_employee', 'nssf_employer', 'shif', 'housing_employee', 'housing_employer', 'other_deductions', 'net']);
        foreach (Payslip::where('payroll_run_id', $run->id)->orderBy('id')->get() as $s) {
            $e = $s->snapshot['employee'];
            $m = fn ($c) => number_format($c / 100, 2, '.', '');
            fputcsv($out, [$s->number, $e['number'], $e['name'], $e['kra_pin'], $e['nssf_number'], $e['shif_number'], $m($s->gross_cents), $m($s->taxable_cents), $m($s->paye_cents), $m($s->nssf_employee_cents), $m($s->nssf_employer_cents),
                $m($s->shif_cents), $m($s->housing_employee_cents), $m($s->housing_employer_cents), $m($s->other_deductions_cents), $m($s->net_cents)]);
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
