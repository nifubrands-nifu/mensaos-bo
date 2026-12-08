<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\IncentiveAccrual;
use App\Models\IncentiveProgram;
use App\Models\PayrollRun;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employee incentive programs (modelled on the Syrve incentive-program constructor).
 *
 * A program says WHO takes part (people and/or designations), WHAT counts (personal sales, sales at a production place, or each order, optionally
 * limited to categories or items), and HOW it pays: a fixed bonus, a bonus by revenue thresholds (an amount or a percentage, per shift, month, date range
 * or the whole validity), or a bonus per quantity sold ("1.00 for every 10 cocktails"). A program is either remunerating (pay) or only informing.
 *
 * Earned bonuses are worked out from the closed sales the tills have sent. They are stored as accruals, one per program, person and period, so running
 * the calculation again changes figures in place and never duplicates. An accrual already handed to payroll is never touched.
 * Money is integer cents.
 */
class IncentiveService
{
    public const BASES = ['personal' => 'Personal sales', 'place' => 'Sales at a production place', 'order' => 'Each order'];

    public const MODES = ['fixed' => 'Fixed bonus', 'revenue' => 'By revenue thresholds', 'quantity' => 'By quantity sold'];

    public const PERIODS = ['shift' => 'Each till shift', 'month' => 'Each month', 'range' => 'The calculated dates together', 'all' => 'The whole time the program is valid'];

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function money(mixed $v): int
    {
        return (int) round(((float) str_replace(',', '', (string) $v)) * 100);
    }

    /** @param array<string, mixed> $in */
    public function save(User $by, ?IncentiveProgram $p, array $in): IncentiveProgram
    {
        $this->need($by, 'payroll.manage');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail('name', 'Give the program a name (up to 100 characters).');
        }
        $basis = (string) ($in['basis'] ?? 'personal');
        $mode = (string) ($in['mode'] ?? 'revenue');
        $period = (string) ($in['period'] ?? 'shift');
        $unit = ($in['unit'] ?? 'percent') === 'amount' ? 'amount' : 'percent';
        isset(self::BASES[$basis]) || $this->fail('basis', 'Choose what the program counts.');
        isset(self::MODES[$mode]) || $this->fail('mode', 'Choose how it pays.');
        isset(self::PERIODS[$period]) || $this->fail('period', 'Choose the period.');
        $from = ($in['starts_on'] ?? '') === '' ? null : date('Y-m-d', strtotime((string) $in['starts_on']));
        $to = ($in['ends_on'] ?? '') === '' ? null : date('Y-m-d', strtotime((string) $in['ends_on']));
        if ($from && $to && $to < $from) {
            $this->fail('ends_on', 'The end date cannot be before the start date.');
        }
        $restrictOn = in_array($in['restrict_on'] ?? 'none', ['category', 'item'], true) ? $in['restrict_on'] : 'none';
        $list = fn ($v) => array_values(array_filter(array_map('trim', is_array($v) ? $v : preg_split('/[\r\n,]+/', (string) $v)), fn ($x) => $x !== ''));
        $restrictions = $restrictOn === 'none' ? [] : $list($in['restrictions'] ?? '');
        if ($restrictOn !== 'none' && ! $restrictions) {
            $this->fail('restrictions', 'List the categories or items the program applies to.');
        }
        $tiers = [];
        foreach ((array) ($in['tiers'] ?? []) as $r) {
            if (! is_array($r) || ($r['from'] ?? '') === '') {
                continue;
            }
            $tiers[] = ['name' => mb_substr(trim((string) ($r['name'] ?? '')), 0, 60), 'from_cents' => $this->money($r['from']), 'amount_cents' => $this->money($r['amount'] ?? 0), 'percent' => round((float) ($r['percent'] ?? 0), 3)];
        }
        usort($tiers, fn ($a, $b) => $a['from_cents'] <=> $b['from_cents']);
        $rules = [];
        foreach ((array) ($in['rules'] ?? []) as $r) {
            if (! is_array($r) || trim((string) ($r['every'] ?? '')) === '') {
                continue;
            }
            $rules[] = ['match' => trim((string) ($r['match'] ?? '*')) ?: '*', 'every' => max(1, (int) $r['every']), 'amount_cents' => $this->money($r['amount'] ?? 0)];
        }
        if ($mode === 'revenue' && ! $tiers) {
            $this->fail('tiers', 'Add at least one revenue threshold.');
        }
        if ($mode === 'quantity' && ! $rules) {
            $this->fail('rules', 'Add at least one quantity rule.');
        }
        $titles = array_values(array_filter(array_map('intval', (array) ($in['designations'] ?? []))));
        $people = array_values(array_filter(array_map('intval', (array) ($in['employees'] ?? []))));
        if (! $titles && ! $people) {
            $this->fail('employees', 'Choose who takes part: people, designations, or both.');
        }
        $data = ['name' => $name, 'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 255) ?: null, 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN),
            'site_id' => ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'], 'starts_on' => $from, 'ends_on' => $to, 'basis' => $basis, 'place' => trim((string) ($in['place'] ?? '')) ?: null,
            'kind' => ($in['kind'] ?? 'pay') === 'info' ? 'info' : 'pay', 'mode' => $mode, 'unit' => $unit, 'period' => $period, 'once' => filter_var($in['once'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'progressive' => filter_var($in['progressive'] ?? false, FILTER_VALIDATE_BOOLEAN), 'share' => ($in['share'] ?? 'everyone') === 'split' ? 'split' : 'everyone',
            'fixed_cents' => $this->money($in['fixed_amount'] ?? 0), 'fixed_percent' => round((float) ($in['fixed_percent'] ?? 0), 3), 'restrict_on' => $restrictOn, 'restrictions' => $restrictions,
            'tiers' => $tiers, 'rules' => $rules, 'designations' => $titles, 'employees' => $people];
        $before = $p?->only(['name', 'mode', 'basis', 'is_active']);
        $p = $p ? tap($p)->update($data) : IncentiveProgram::create($data);
        Audit::record('incentive.'.($before ? 'update' : 'create'), 'incentive_program', $p->id, $before, ['name' => $name, 'mode' => $mode, 'basis' => $basis]);

        return $p;
    }

    /** @return array<int, string> employee id => display name */
    public function participants(IncentiveProgram $p): array
    {
        $ids = (array) $p->employees;
        $q = Employee::query()->where('status', '!=', 'pending')->where(function ($q) use ($ids, $p) {
            $ids && $q->orWhereIn('id', $ids);
            (array) $p->designations && $q->orWhereIn('job_title_id', (array) $p->designations);
        });

        return $q->orderBy('display_name')->pluck('display_name', 'id')->all();
    }

    /**
     * Work out what a program earns for the given dates. Returns the rows; with $save they are stored as accruals.
     *
     * @return list<array<string, mixed>>
     */
    public function calculate(IncentiveProgram $p, string $from, string $to, bool $save = true): array
    {
        $from = $p->starts_on && $p->starts_on->format('Y-m-d') > $from ? $p->starts_on->format('Y-m-d') : $from;
        $to = $p->ends_on && $p->ends_on->format('Y-m-d') < $to ? $p->ends_on->format('Y-m-d') : $to;
        $rows = [];
        if ($p->is_active && $from <= $to) {
            $rows = $this->rows($p, $from, $to);
        }
        if ($save) {
            $this->store($p, $from, $to, $rows);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function rows(IncentiveProgram $p, string $from, string $to): array
    {
        $people = $this->participants($p);
        if (! $people) {
            return [];
        }
        $byName = [];
        foreach ($people as $id => $n) {
            $byName[mb_strtolower($n)] = $id;
        }
        $q = DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')->where('s.status', 'closed')->whereBetween('s.business_date', [$from, $to])
            ->when($p->site_id, fn ($q) => $q->where('s.site_id', $p->site_id))
            ->select('l.name', 'l.sku', 'l.category', 'l.qty', 'l.total_cents', 'l.production_place', 's.id as sale_id', 's.site_id', 's.waiter', 's.pos_shift_id', 's.pos_order_id', 's.business_date', 's.closed_at');
        if ($p->basis === 'place' && $p->place) {
            $q->whereRaw('lower(l.production_place) = ?', [mb_strtolower($p->place)]);
        }
        $lines = $q->orderBy('s.closed_at')->orderBy('l.id')->get();
        $limit = array_map('mb_strtolower', (array) $p->restrictions);
        if ($p->restrict_on === 'category') {
            $lines = $lines->filter(fn ($l) => in_array(mb_strtolower((string) $l->category), $limit, true));
        } elseif ($p->restrict_on === 'item') {
            $lines = $lines->filter(fn ($l) => in_array(mb_strtolower((string) $l->name), $limit, true) || in_array(mb_strtolower((string) $l->sku), $limit, true));
        }
        if ($p->basis !== 'place') {
            $lines = $lines->filter(fn ($l) => isset($byName[mb_strtolower((string) $l->waiter)]));
        }
        $groups = [];
        foreach ($lines as $l) {
            $who = $p->basis === 'place' ? '*' : (string) $byName[mb_strtolower((string) $l->waiter)];
            [$key, $label] = $this->period($p, $l, $from, $to);
            $groups[$who.'|'.$key] = $groups[$who.'|'.$key] ?? ['who' => $who, 'key' => $key, 'label' => $label, 'site' => $l->site_id, 'lines' => []];
            $groups[$who.'|'.$key]['lines'][] = $l;
        }
        $out = [];
        foreach ($groups as $g) {
            [$amount, $note] = $this->amount($p, $g['lines']);
            if ($amount <= 0) {
                continue;
            }
            $basis = (int) collect($g['lines'])->sum('total_cents');
            $qty = (float) collect($g['lines'])->sum('qty');
            $date = (string) collect($g['lines'])->max('business_date');
            $recipients = $p->basis === 'place' ? $this->present($people, $g['lines']) : [(int) $g['who'] => $people[(int) $g['who']]];
            $shares = $p->basis === 'place' && $p->share === 'split' ? $this->split($amount, array_keys($recipients)) : array_fill_keys(array_keys($recipients), $amount);
            foreach ($shares as $emp => $cents) {
                $out[] = ['employee_id' => $emp, 'employee' => $people[$emp], 'site_id' => $g['site'], 'period_key' => $g['key'], 'label' => $g['label'], 'business_date' => $date, 'basis_cents' => $basis, 'qty' => $qty, 'amount_cents' => $cents, 'payable' => $p->kind === 'pay', 'note' => $note];
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: string} */
    private function period(IncentiveProgram $p, object $l, string $from, string $to): array
    {
        if ($p->basis === 'order') {
            return ["order:{$l->site_id}:{$l->pos_order_id}", 'Order '.$l->pos_order_id.' · '.$l->business_date];
        }

        return match ($p->period) {
            'shift' => $l->pos_shift_id ? ["shift:{$l->site_id}:{$l->pos_shift_id}", 'Till shift '.$l->pos_shift_id.' · '.$l->business_date] : ["shift:{$l->site_id}:d{$l->business_date}", 'Day '.$l->business_date],
            'month' => ['month:'.substr((string) $l->business_date, 0, 7).":{$l->site_id}", substr((string) $l->business_date, 0, 7)],
            'range' => ["range:$from:$to:{$l->site_id}", "$from to $to"],
            default => ["all:{$l->site_id}", 'Whole period'],
        };
    }

    /** @param list<object> $lines @return array{0: int, 1: string} */
    private function amount(IncentiveProgram $p, array $lines): array
    {
        $lines = array_values($lines);
        $revenue = (int) array_sum(array_map(fn ($l) => (int) $l->total_cents, $lines));
        if ($p->mode === 'fixed') {
            return [$p->unit === 'amount' ? (int) $p->fixed_cents : (int) round($revenue * $p->fixed_percent / 100), $p->unit === 'amount' ? 'Fixed' : $p->fixed_percent.'% of '.number_format($revenue / 100, 2)];
        }
        if ($p->mode === 'quantity') {
            $total = 0;
            $notes = [];
            foreach ((array) $p->rules as $r) {
                $m = mb_strtolower((string) $r['match']);
                $qty = 0.0;
                foreach ($lines as $l) {
                    if ($m === '*' || in_array($m, [mb_strtolower((string) $l->category), mb_strtolower((string) $l->name), mb_strtolower((string) $l->sku)], true)) {
                        $qty += (float) $l->qty;
                    }
                }
                $n = (int) floor($qty / max(1, (int) $r['every']));
                $n = $p->once ? min($n, 1) : $n;
                if ($n > 0) {
                    $total += $n * (int) $r['amount_cents'];
                    $notes[] = $n.' × (every '.$r['every'].($m === '*' ? '' : ' '.$r['match']).')';
                }
            }
            return [$total, implode(', ', $notes)];
        }
        $tiers = array_values((array) $p->tiers);
        $reached = array_values(array_filter($tiers, fn ($t) => $revenue >= (int) $t['from_cents']));
        if (! $reached) {
            return [0, ''];
        }
        $top = end($reached);
        if ($p->unit === 'amount') {
            $sum = $p->once ? (int) $top['amount_cents'] : (int) array_sum(array_column($reached, 'amount_cents'));

            return [$sum, 'Revenue '.number_format($revenue / 100, 2).' reached '.($top['name'] ?: number_format($top['from_cents'] / 100, 2))];
        }
        if (! $p->progressive) {
            return [(int) round($revenue * $top['percent'] / 100), $top['percent'].'% of '.number_format($revenue / 100, 2)];
        }
        $cum = 0;
        $sum = 0.0;
        foreach ($lines as $l) {   // each line pays the rate of the highest threshold reached once that line is counted
            $cum += (int) $l->total_cents;
            $rate = 0.0;
            foreach ($tiers as $t) {
                $cum >= (int) $t['from_cents'] && $rate = (float) $t['percent'];
            }
            $sum += (int) $l->total_cents * $rate / 100;
        }

        return [(int) round($sum), 'Progressive, up to '.$top['percent'].'%'];
    }

    /**
     * Who counts as being there for a group of sales: participants clocked in while those sales were rung. When the Back Office holds no attendance for
     * them at all (a site without clocking), every participant counts.
     *
     * @param  array<int, string>  $people
     * @param  list<object>  $lines
     * @return array<int, string>
     */
    private function present(array $people, array $lines): array
    {
        $site = $lines[0]->site_id;
        $first = collect($lines)->min('closed_at');
        $last = collect($lines)->max('closed_at');
        $q = DB::table('attendance_records')->where('site_id', $site)->whereNull('voided_at')->whereIn('employee_id', array_keys($people));
        if (! (clone $q)->exists()) {
            return $people;
        }
        $ids = $q->where('clock_in_at', '<=', $last)->where(fn ($w) => $w->whereNull('clock_out_at')->orWhere('clock_out_at', '>=', $first))->pluck('employee_id')->unique()->all();

        return $ids ? array_intersect_key($people, array_flip($ids)) : [];
    }

    /** @param list<int> $ids @return array<int, int> */
    private function split(int $cents, array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $each = intdiv($cents, count($ids));
        $out = array_fill_keys($ids, $each);
        $out[$ids[0]] += $cents - $each * count($ids);   // the odd cents go to the first person so the total is exact

        return $out;
    }

    /** @param list<array<string, mixed>> $rows */
    private function store(IncentiveProgram $p, string $from, string $to, array $rows): void
    {
        DB::transaction(function () use ($p, $from, $to, $rows) {
            $keep = [];
            foreach ($rows as $r) {
                $a = IncentiveAccrual::where(['program_id' => $p->id, 'employee_id' => $r['employee_id'], 'period_key' => $r['period_key']])->first();
                $keep[] = $r['employee_id'].'|'.$r['period_key'];
                if ($a?->payroll_adjustment_id) {
                    continue;   // already in payroll
                }
                $data = ['site_id' => $r['site_id'], 'label' => $r['label'], 'business_date' => $r['business_date'], 'basis_cents' => $r['basis_cents'], 'qty' => $r['qty'], 'amount_cents' => $r['amount_cents'], 'payable' => $r['payable'], 'note' => $r['note']];
                $a ? $a->update($data) : IncentiveAccrual::create($data + ['program_id' => $p->id, 'employee_id' => $r['employee_id'], 'period_key' => $r['period_key']]);
            }
            // What no longer qualifies (a sale was voided, a rule changed) goes, unless payroll already holds it.
            foreach (IncentiveAccrual::where('program_id', $p->id)->whereNull('payroll_adjustment_id')->whereBetween('business_date', [$from, $to])->get() as $a) {
                in_array($a->employee_id.'|'.$a->period_key, $keep, true) || $a->delete();
            }
        });
    }

    /** Calculate every active program for the dates. */
    public function run(User $by, string $from, string $to): int
    {
        $this->need($by, 'payroll.manage');
        $n = 0;
        foreach (IncentiveProgram::where('is_active', true)->get() as $p) {
            $n += count($this->calculate($p, $from, $to));
        }
        Audit::record('incentive.run', 'incentive_program', 0, null, ['from' => $from, 'to' => $to, 'accruals' => $n]);

        return $n;
    }

    /** Hand the unpaid, payable accruals dated inside a payroll run to that run, one earning per person. Returns how many people were added. */
    public function toPayroll(User $by, PayrollRun $run): int
    {
        $this->need($by, 'payroll.manage');
        $by->siteIds() === null || throw new ApiError('Payroll is for users who can see every site.', 'FORBIDDEN', 403);
        $rows = IncentiveAccrual::where('payable', true)->whereNull('payroll_adjustment_id')->where('amount_cents', '>', 0)
            ->whereBetween('business_date', [$run->period_start->format('Y-m-d'), $run->period_end->format('Y-m-d')])->get()->groupBy('employee_id');
        $pay = app(PayrollService::class);
        $people = 0;
        foreach ($rows as $employeeId => $set) {
            $names = IncentiveProgram::whereIn('id', $set->pluck('program_id'))->pluck('name')->implode(', ');
            $adj = $pay->addAdjustment($by, $run, (int) $employeeId, 'earning', mb_substr('Incentives: '.$names, 0, 80), $set->sum('amount_cents') / 100, true, 'Employee incentive programs, '.$run->period_start->format('Y-m-d').' to '.$run->period_end->format('Y-m-d'));
            IncentiveAccrual::whereIn('id', $set->pluck('id'))->update(['payroll_adjustment_id' => $adj->id]);
            $people++;
        }

        return $people;
    }
}
