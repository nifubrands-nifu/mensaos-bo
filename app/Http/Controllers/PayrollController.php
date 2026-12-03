<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\EmployeePayItem;
use App\Models\EmployeePayProfile;
use App\Models\EmployeeTaxId;
use App\Models\FinancialAccount;
use App\Models\PayComponent;
use App\Models\PayrollAdjustment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Site;
use App\Models\StatutoryRate;
use App\Services\PayrollService;
use App\Services\StatutoryRateService;
use Illuminate\Http\Request;

/** Payroll: statutory rate tables, pay profiles, runs and payslips. The services hold the rules. */
class PayrollController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly PayrollService $svc, private readonly StatutoryRateService $rates) {}

    /** Pay is organisation-wide: a user limited to some sites sees none of it. */
    private function everySite(Request $r): void
    {
        abort_if($r->user()->siteIds() !== null, 403, 'Payroll is for users who can see every site.');
    }

    private function flash(string $m)
    {
        return back()->with('ok', $m);
    }

    // ---- runs

    public function index(Request $r)
    {
        $this->everySite($r);
        $dr = \App\Support\DateRange::parse($r->all());
        $runs = $dr->apply(PayrollRun::query(), 'period_start')->orderByDesc('period_start')->orderByDesc('id')->limit(60)->get();
        $suggest = now()->subMonthNoOverflow()->startOfMonth()->toDateString();

        return view('payroll.index', ['runs' => $runs, 'suggest' => $suggest, 'dr' => $dr, 'currency' => (string) Site::query()->value('currency'), 'canManage' => $r->user()->allows('payroll.manage')]);
    }

    public function create(Request $r)
    {
        return $this->guard(function () use ($r) {
            $run = $this->svc->createRun($r->user(), $r->input('period_start'), $r->input('currency'));

            return redirect()->route('payroll.show', $run);
        });
    }

    public function edit(Request $r, PayrollRun $run)
    {
        $this->everySite($r);
        abort_unless($r->user()->allows('payroll.manage'), 403);
        abort_unless(in_array($run->status, ['draft', 'calculated'], true), 409, 'Only a draft or calculated run can be edited.');

        return view('payroll.edit', ['run' => $run]);
    }

    public function update(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            $this->svc->amendRun($r->user(), $run, $r->input('period_start'), $r->input('currency'));

            return redirect()->route('payroll.show', $run)->with('ok', 'Run updated. Calculate it again to refresh the figures.');
        });
    }

    public function show(Request $r, PayrollRun $run)
    {
        $this->everySite($r);
        $u = $r->user();

        return view('payroll.show', [
            'run' => $run, 'slips' => Payslip::where('payroll_run_id', $run->id)->orderBy('id')->get(), 'adjustments' => PayrollAdjustment::where('payroll_run_id', $run->id)->orderBy('id')->get(),
            'employees' => Employee::orderBy('display_name')->get(['id', 'display_name', 'number']), 'names' => Employee::pluck('display_name', 'id'),
            'accounts' => FinancialAccount::where('is_active', true)->where('currency', $run->currency)->orderBy('name')->get(), 'summary' => $this->svc->statutorySummary($run),
            'history' => AuditEntry::where('entity_type', 'payroll_run')->where('entity_id', (string) $run->id)->orderBy('id')->get(),
            'charges' => $this->charges4run($run), 'deductions' => \App\Models\StaffChargeDeduction::where('payroll_run_id', $run->id)->where('status', '!=', 'cancelled')->orderBy('id')->get(),
            'canManage' => $u->allows('payroll.manage'), 'canApprove' => $u->allows('payroll.approve'), 'canPay' => $u->allows('payroll.approve') && $u->allows('finance.manage'),
        ]);
    }

    public function calculate(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            $x = $this->svc->calculate($r->user(), $run);

            return $this->flash("Calculated {$x->payslip_count} payslip(s)".($x->issues ? ' with '.count($x->issues).' issue(s) to resolve.' : '.'));
        });
    }

    public function act(Request $r, PayrollRun $run, string $action)
    {
        return $this->guard(function () use ($r, $run, $action) {
            $this->svc->act($r->user(), $run, $action, $r->input('reason'), $r->filled('account') ? (int) $r->input('account') : null, $r->input('reference'));

            return $this->flash('Done.');
        });
    }

    public function adjust(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            $this->svc->addAdjustment($r->user(), $run, (int) $r->input('employee_id'), (string) $r->input('kind'), (string) $r->input('label'), $r->input('amount'), $r->boolean('taxable'), (string) $r->input('reason'));

            return $this->flash('Adjustment added. Calculate again to apply it.');
        });
    }

    public function removeAdjustment(Request $r, PayrollAdjustment $adjustment)
    {
        return $this->guard(function () use ($r, $adjustment) {
            $this->svc->removeAdjustment($r->user(), $adjustment);

            return $this->flash('Adjustment removed. Calculate again.');
        });
    }

    public function send(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            $o = $this->svc->sendPayslips($r->user(), $run, $r->filled('payslip') ? (int) $r->input('payslip') : null, $r->boolean('resend'));

            return $this->flash("Emailed {$o['sent']}, failed {$o['failed']}, no address {$o['no_email']}".($o['remaining'] > 0 ? ", {$o['remaining']} still to send: press the button again." : '.'));
        });
    }

    public function slip(Request $r, Payslip $payslip)
    {
        $this->everySite($r);
        return view('payroll.slip', ['s' => $payslip, 'run' => PayrollRun::findOrFail($payslip->payroll_run_id)]);
    }

    public function register(Request $r, PayrollRun $run)
    {
        $this->everySite($r);
        return response($this->svc->registerCsv($run), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.$run->number.'-register.csv"']);
    }

    // ---- statutory rates

    public function ratesIndex(Request $r)
    {
        return view('payroll.rates', ['rows' => StatutoryRate::orderBy('kind')->orderByDesc('effective_from')->orderByDesc('id')->get(), 'kinds' => StatutoryRateService::KINDS, 'svc' => $this->rates,
            'edit' => $r->filled('edit') ? StatutoryRate::find($r->input('edit')) : null, 'newKind' => $r->input('kind'), 'names' => \App\Models\User::pluck('name', 'id'),
            'canManage' => $r->user()->allows('payroll.manage'), 'canApprove' => $r->user()->allows('payroll.approve')]);
    }

    public function rateSave(Request $r)
    {
        return $this->guard(function () use ($r) {
            $row = $r->filled('id') ? StatutoryRate::findOrFail($r->input('id')) : null;
            $this->rates->save($r->user(), $row, $row?->kind ?? (string) $r->input('kind'), $r->input('effective_from'), $r->all(), (string) $r->input('source'));

            return redirect()->route('payroll.rates')->with('ok', 'Saved as a draft. It counts only after it is approved.');
        });
    }

    public function rateApprove(Request $r, StatutoryRate $rate)
    {
        return $this->guard(function () use ($r, $rate) {
            $this->rates->approve($r->user(), $rate);

            return $this->flash('Approved.');
        });
    }

    public function rateDelete(Request $r, StatutoryRate $rate)
    {
        return $this->guard(function () use ($r, $rate) {
            $this->rates->deleteDraft($r->user(), $rate);

            return $this->flash('Draft deleted.');
        });
    }

    // ---- people

    public function people(Request $r)
    {
        $this->everySite($r);
        $today = now()->toDateString();
        $profiles = EmployeePayProfile::where('effective_from', '<=', $today)->orderBy('effective_from')->get()->keyBy('employee_id');

        return view('payroll.people', ['employees' => Employee::whereIn('status', ['active', 'suspended'])->orderBy('display_name')->get(), 'profiles' => $profiles, 'ids' => EmployeeTaxId::get()->keyBy('employee_id'), 'canManage' => $r->user()->allows('payroll.manage')]);
    }

    public function employee(Request $r, Employee $employee)
    {
        $this->everySite($r);
        return view('payroll.employee', ['e' => $employee, 'profiles' => EmployeePayProfile::where('employee_id', $employee->id)->orderByDesc('effective_from')->get(), 'ids' => EmployeeTaxId::where('employee_id', $employee->id)->first(),
            'items' => EmployeePayItem::where('employee_id', $employee->id)->orderByDesc('starts_on')->get(), 'components' => PayComponent::orderBy('kind')->orderBy('name')->get(), 'types' => PayrollService::PAY_TYPES,
            'currency' => (string) Site::query()->value('currency'), 'canManage' => $r->user()->allows('payroll.manage')]);
    }

    public function saveProfile(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->setProfile($r->user(), $employee, $r->all());

            return $this->flash('Pay profile saved.');
        });
    }

    public function saveIds(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->saveTaxIds($r->user(), $employee, $r->all());

            return $this->flash('Saved.');
        });
    }

    public function addItem(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->addItem($r->user(), $employee, (int) $r->input('pay_component_id'), $r->input('amount'), $r->input('starts_on'), $r->input('ends_on'), $r->input('note'));

            return $this->flash('Added.');
        });
    }

    public function endItem(Request $r, EmployeePayItem $item)
    {
        return $this->guard(function () use ($r, $item) {
            $this->svc->endItem($r->user(), $item, $r->input('ends_on'));

            return $this->flash('Ended.');
        });
    }

    public function components(Request $r)
    {
        return view('payroll.components', ['rows' => PayComponent::orderBy('kind')->orderBy('name')->get(), 'edit' => $r->filled('edit') ? PayComponent::find($r->input('edit')) : null, 'canManage' => $r->user()->allows('payroll.manage')]);
    }

    public function saveComponent(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveComponent($r->user(), $r->filled('id') ? PayComponent::findOrFail($r->input('id')) : null, $r->all());

            return redirect()->route('payroll.components')->with('ok', 'Saved.');
        });
    }

    /** Open staff charges that still have something free to take from this run. */
    private function charges4run(PayrollRun $run)
    {
        return app(\App\Services\StaffChargeService::class)->open()->filter(fn ($c) => \App\Services\StaffChargeService::free($c) > 0)->values();
    }

    public function charges(Request $r)
    {
        $this->everySite($r);
        $svc = app(\App\Services\StaffChargeService::class);

        return view('payroll.charges', ['open' => $svc->open(), 'closed' => \App\Models\StaffCharge::where('status', '!=', 'open')->orderByDesc('id')->limit(50)->get(), 'names' => Employee::pluck('display_name', 'id'), 'numbers' => Employee::pluck('number', 'id'),
            'planned' => \App\Models\StaffChargeDeduction::where('status', 'planned')->get()->groupBy('staff_charge_id'), 'canManage' => $r->user()->allows('payroll.manage'),
            'payments' => \App\Models\StaffChargePayment::orderByDesc('id')->limit(50)->get(), 'chargeEmp' => \App\Models\StaffCharge::pluck('employee_id', 'id')]);
    }

    public function deductCharge(Request $r, PayrollRun $run)
    {
        return $this->guard(function () use ($r, $run) {
            app(\App\Services\StaffChargeService::class)->deduct($r->user(), $run, (int) $r->input('charge_id'), $r->input('amount'));

            return $this->flash('Deduction added. Calculate again to apply it to the payslip.');
        });
    }

    public function undoDeduction(Request $r, int $deduction)
    {
        return $this->guard(function () use ($r, $deduction) {
            app(\App\Services\StaffChargeService::class)->undo($r->user(), \App\Models\StaffChargeDeduction::findOrFail($deduction));

            return $this->flash('Deduction undone. The amount is still owed. Calculate again.');
        });
    }

    public function waiveCharge(Request $r, int $charge)
    {
        return $this->guard(function () use ($r, $charge) {
            app(\App\Services\StaffChargeService::class)->waive($r->user(), $charge, (string) $r->input('reason'));

            return $this->flash('Charge waived and written off.');
        });
    }

    public function payCharge(Request $r, int $charge)
    {
        return $this->guard(function () use ($r, $charge) {
            app(\App\Services\StaffChargeService::class)->settle($r->user(), $charge, (string) $r->input('method'), $r->input('amount'), $r->input('reference'));

            return $this->flash('Payment recorded.');
        });
    }

    public function undoPayment(Request $r, int $payment)
    {
        return $this->guard(function () use ($r, $payment) {
            app(\App\Services\StaffChargeService::class)->undoPayment($r->user(), $payment, (string) $r->input('reason'));

            return $this->flash('Payment undone. The amount is owed again.');
        });
    }
}
