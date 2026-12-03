<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetScenario;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Annual budgets by month, account and (optionally) department, one budget per branch or for the whole business; capital budgets; budget against actual,
 * rolling forecasts and what-if scenarios. Amounts are in each account's natural direction (revenue earned, cost incurred, capital spent), in cents.
 */
class BudgetService
{
    public const KINDS = ['operating' => 'Operating budget', 'capex' => 'Capital budget'];

    public const METHODS = ['budget' => 'Rest of the year at budget', 'runrate' => 'Average of the last three months', 'lastyear' => 'Same month last year plus growth'];

    public const BUCKETS = ['revenue' => 'Revenue', 'cogs' => 'Cost of sales', 'staff' => 'Staff costs', 'opex' => 'Other costs'];

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    public function visible(User $u, Budget $b): void
    {
        $this->need($u, 'accounting.view');
        $mine = $u->siteIds();
        if ($mine !== null && ($b->site_id === null || ! in_array((int) $b->site_id, $mine, true))) {
            throw new ApiError('That budget is not available to you.', 'FORBIDDEN', 403);
        }
    }

    /** Budgets the user may open. */
    public function listFor(User $u)
    {
        $mine = $u->siteIds();

        return Budget::query()->when($mine !== null, fn ($q) => $q->whereIn('site_id', $mine))->orderByDesc('fiscal_year')->orderBy('name')->get();
    }

    private function draft(Budget $b): void
    {
        if ($b->status !== 'draft') {
            throw new ApiError('An approved budget is locked. Revise it to change it.', 'BAD_STATE', 409);
        }
    }

    public function save(User $by, ?Budget $b, array $in): Budget
    {
        $this->need($by, 'accounting.post');
        $name = trim((string) ($in['name'] ?? ''));
        $year = (int) ($in['fiscal_year'] ?? 0);
        $kind = (string) ($in['kind'] ?? 'operating');
        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Name the budget.']);
        }
        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['fiscal_year' => 'Enter the year.']);
        }
        if (! isset(self::KINDS[$kind])) {
            throw ValidationException::withMessages(['kind' => 'Choose a kind.']);
        }
        $site = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        $mine = $by->siteIds();
        if ($mine !== null && ($site === null || ! in_array($site, $mine, true))) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        if ($b) {
            $this->draft($b);
        }
        $data = ['name' => $name, 'fiscal_year' => $year, 'kind' => $kind, 'site_id' => $site];
        $b = $b ? tap($b)->update($data) : Budget::create($data + ['created_by' => $by->id]);
        Audit::record('budget.save', 'budget', $b->id, null, $data);

        return $b;
    }

    private function cents(mixed $v): int
    {
        $v = trim((string) $v);
        if ($v === '') {
            return 0;
        }
        if (! preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $v)) {
            throw ValidationException::withMessages(['grid' => 'Amounts look like 1200 or 1200.50.']);
        }

        return (int) round((float) $v * 100);
    }

    private function allowedTypes(Budget $b): array
    {
        return $b->kind === 'capex' ? ['asset'] : ['revenue', 'expense'];
    }

    /** Replace the grid. @param list<array{account: int|string, department?: int|string|null, months: array<int, mixed>}> $rows */
    public function saveGrid(User $by, Budget $b, array $rows): void
    {
        $this->need($by, 'accounting.post');
        $this->visible($by, $b);
        $this->draft($b);
        $ids = collect($rows)->pluck('account')->map(fn ($i) => (int) $i)->unique()->all();
        $ok = GlAccount::whereIn('id', $ids)->whereIn('type', $this->allowedTypes($b))->pluck('id')->all();
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $acc = (int) ($r['account'] ?? 0);
            if ($acc === 0) {
                continue;
            }
            if (! in_array($acc, $ok, true)) {
                throw ValidationException::withMessages(['grid' => 'A row uses an account that does not belong in this budget.']);
            }
            $dept = ($r['department'] ?? '') === '' || ($r['department'] ?? null) === null ? null : (int) $r['department'];
            if (isset($seen[$acc.'|'.$dept])) {
                throw ValidationException::withMessages(['grid' => 'The same account and department appear twice.']);
            }
            $seen[$acc.'|'.$dept] = 1;
            for ($m = 1; $m <= 12; $m++) {
                $c = $this->cents($r['months'][$m] ?? ($r['months'][$m - 1] ?? 0));
                if ($c !== 0) {
                    $out[] = ['budget_id' => $b->id, 'gl_account_id' => $acc, 'department_id' => $dept, 'period' => sprintf('%d-%02d', $b->fiscal_year, $m), 'amount_cents' => $c, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        DB::transaction(function () use ($b, $out) {
            DB::table('budget_lines')->where('budget_id', $b->id)->delete();
            foreach (array_chunk($out, 200) as $chunk) {
                DB::table('budget_lines')->insert($chunk);
            }
        });
        Audit::record('budget.grid', 'budget', $b->id, null, ['lines' => count($out)]);
    }

    /** Fill the grid from a past year's posted actuals, with an uplift in percent. Replaces what is there. */
    public function generate(User $by, Budget $b, int $baseYear, float $uplift): int
    {
        $this->need($by, 'accounting.post');
        $this->visible($by, $b);
        $this->draft($b);
        if ($uplift < -90 || $uplift > 500) {
            throw ValidationException::withMessages(['uplift' => 'Enter a percentage between -90 and 500.']);
        }
        $rows = [];
        foreach ($this->actualRows($by, $b, $baseYear) as $r) {
            $key = $r['account'].'|'.$r['department'];
            $rows[$key]['account'] = $r['account'];
            $rows[$key]['department'] = $r['department'];
            $rows[$key]['months'][(int) substr($r['period'], 5, 2)] = number_format($r['amount'] / 100 * (1 + $uplift / 100), 2, '.', '');
        }
        $this->saveGrid($by, $b, array_values($rows));

        return count($rows);
    }

    public function approve(User $by, Budget $b): Budget
    {
        $this->need($by, 'accounting.manage');
        $this->visible($by, $b);
        $this->draft($b);
        if ((int) $b->created_by === $by->id) {
            throw new ApiError('A budget is approved by someone other than its author.', 'BAD_STATE', 409);
        }
        if (! $b->lines()->exists()) {
            throw new ApiError('The budget has no figures yet.', 'BAD_STATE', 409);
        }
        $b->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::record('budget.approve', 'budget', $b->id, ['status' => 'draft'], ['status' => 'approved']);

        return $b;
    }

    /** Take an approved budget back to a draft, as the next version. */
    public function revise(User $by, Budget $b, string $reason): Budget
    {
        $this->need($by, 'accounting.manage');
        $this->visible($by, $b);
        if ($b->status !== 'approved') {
            throw new ApiError('Only an approved budget is revised.', 'BAD_STATE', 409);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why it is being revised.']);
        }
        $b->update(['status' => 'draft', 'version' => $b->version + 1, 'approved_by' => null, 'approved_at' => null]);
        Audit::record('budget.revise', 'budget', $b->id, ['status' => 'approved'], ['status' => 'draft', 'version' => $b->version], $reason);

        return $b;
    }

    // ------------------------------------------------------------ actuals and variance

    /** Posted actuals by account, department and month for a year. @return list<array{account: int, department: ?int, period: string, amount: int}> */
    public function actualRows(User $u, Budget $b, int $year): array
    {
        $sites = $b->site_id ? [(int) $b->site_id] : $u->siteIds();
        $types = $this->allowedTypes($b);
        $q = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.status', 'posted')->whereIn('gl_accounts.type', $types)->whereDate('journal_entries.entry_date', '>=', $year.'-01-01')->whereDate('journal_entries.entry_date', '<=', $year.'-12-31')
            ->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites));

        return $q->groupBy('journal_lines.gl_account_id', 'journal_lines.department_id', DB::raw('substr(journal_entries.entry_date, 1, 7)'), 'gl_accounts.type')
            ->selectRaw('journal_lines.gl_account_id as a, journal_lines.department_id as d, substr(journal_entries.entry_date, 1, 7) as p, gl_accounts.type as t, sum(journal_lines.debit_cents) as dr, sum(journal_lines.credit_cents) as cr')->get()
            ->map(fn ($r) => ['account' => (int) $r->a, 'department' => $r->d === null ? null : (int) $r->d, 'period' => (string) $r->p, 'amount' => in_array($r->t, ['revenue', 'liability', 'equity'], true) ? (int) $r->cr - (int) $r->dr : (int) $r->dr - (int) $r->cr])->all();
    }

    private function bucket(object $a): string
    {
        if ($a->type === 'revenue') {
            return 'revenue';
        }

        return in_array($a->class, ['cogs', 'staff'], true) ? $a->class : 'opex';
    }

    /**
     * Budget against actual, by account (and department where the budget has one), up to and including a month.
     *
     * @return array{rows: list<array<string, mixed>>, upto: string}
     */
    public function variance(User $u, Budget $b, ?string $upto = null): array
    {
        $this->visible($u, $b);
        $upto = $upto && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $upto) ? $upto : min($b->fiscal_year.'-12', now()->format('Y-m'));
        $lines = $b->lines()->get();
        $accts = GlAccount::whereIn('id', $lines->pluck('gl_account_id')->merge(collect($this->actualRows($u, $b, $b->fiscal_year))->pluck('account'))->unique())->get()->keyBy('id');
        $deptNames = DB::table('departments')->pluck('name', 'id');
        $budgetDepts = $lines->whereNotNull('department_id')->groupBy('gl_account_id')->map(fn ($g) => $g->pluck('department_id')->unique()->all());
        $keys = [];
        foreach ($lines as $l) {
            $keys[$l->gl_account_id.'|'.$l->department_id] = [(int) $l->gl_account_id, $l->department_id === null ? null : (int) $l->department_id];
        }
        $actual = $this->actualRows($u, $b, $b->fiscal_year);
        foreach ($actual as $r) {
            $inBudgetDept = $r['department'] !== null && in_array($r['department'], $budgetDepts[$r['account']] ?? [], true);
            $k = $r['account'].'|'.($inBudgetDept ? $r['department'] : null);
            $keys[$k] ??= [$r['account'], $inBudgetDept ? $r['department'] : null];
        }
        $rows = [];
        foreach ($keys as [$acc, $dept]) {
            $a = $accts[$acc] ?? null;
            if (! $a) {
                continue;
            }
            $bl = $lines->where('gl_account_id', $acc)->where('department_id', $dept);
            $ytdB = (int) $bl->where('period', '<=', $upto)->sum('amount_cents');
            $year = (int) $bl->sum('amount_cents');
            $ytdA = 0;
            foreach ($actual as $r) {
                if ($r['account'] !== $acc || $r['period'] > $upto) {
                    continue;
                }
                $inBudgetDept = $r['department'] !== null && in_array($r['department'], $budgetDepts[$acc] ?? [], true);
                if (($inBudgetDept ? $r['department'] : null) === $dept) {
                    $ytdA += $r['amount'];
                }
            }
            $good = $a->type === 'revenue' ? $ytdA - $ytdB : $ytdB - $ytdA;      // favourable is positive
            $rows[] = ['account' => $a->code.' '.$a->name, 'department' => $dept ? ($deptNames[$dept] ?? '#'.$dept) : '', 'type' => $a->type, 'bucket' => $this->bucket($a), 'budget_ytd' => $ytdB, 'actual_ytd' => $ytdA, 'variance' => $good,
                'variance_pct' => $ytdB !== 0 ? round($good / abs($ytdB) * 100, 1) : null, 'budget_year' => $year, 'used_pct' => $year !== 0 ? round($ytdA / $year * 100, 1) : null, 'code' => $a->code];
        }
        usort($rows, fn ($x, $y) => [$x['type'] === 'revenue' ? 0 : 1, $x['code'], $x['department']] <=> [$y['type'] === 'revenue' ? 0 : 1, $y['code'], $y['department']]);

        return ['rows' => $rows, 'upto' => $upto];
    }

    // ------------------------------------------------------------ forecasts and what-if

    /**
     * A forecast for the budget's year: months already over use actuals, the rest is projected. Totals by bucket and month, with profit and cash.
     *
     * @return array{months: list<string>, actual_through: ?string, buckets: array<string, array<string, int>>, profit: array<string, int>, cash: array<string, int>, opening_cash: int, method: string}
     */
    public function forecast(User $u, Budget $b, string $method = 'budget', float $growth = 0.0): array
    {
        $this->visible($u, $b);
        if ($b->kind !== 'operating') {
            throw new ApiError('Forecasts are for operating budgets.', 'BAD_STATE', 409);
        }
        if (! isset(self::METHODS[$method])) {
            throw ValidationException::withMessages(['method' => 'Choose a method.']);
        }
        $y = $b->fiscal_year;
        $months = array_map(fn ($m) => sprintf('%d-%02d', $y, $m), range(1, 12));
        $thisMonth = now()->format('Y-m');
        $through = $y < (int) now()->format('Y') ? $y.'-12' : ($y > (int) now()->format('Y') ? null : now()->subMonthNoOverflow()->format('Y-m'));
        if ($through !== null && substr($through, 0, 4) !== (string) $y) {
            $through = null;
        }
        $accts = GlAccount::whereIn('type', $this->allowedTypes($b))->get()->keyBy('id');
        $act = [];
        foreach ($this->actualRows($u, $b, $y) as $r) {
            $act[$r['account']][$r['period']] = ($act[$r['account']][$r['period']] ?? 0) + $r['amount'];
        }
        $prev = [];
        if ($method === 'lastyear') {
            foreach ($this->actualRows($u, $b, $y - 1) as $r) {
                $prev[$r['account']][(int) substr($r['period'], 5, 2)] = ($prev[$r['account']][(int) substr($r['period'], 5, 2)] ?? 0) + $r['amount'];
            }
        }
        $bud = [];
        foreach ($b->lines()->get() as $l) {
            $bud[$l->gl_account_id][$l->period] = ($bud[$l->gl_account_id][$l->period] ?? 0) + (int) $l->amount_cents;
        }
        $buckets = array_fill_keys(array_keys(self::BUCKETS), array_fill_keys($months, 0));
        $ids = array_unique(array_merge(array_keys($act), array_keys($bud), array_keys($prev)));
        foreach ($ids as $id) {
            $a = $accts[$id] ?? null;
            if (! $a) {
                continue;
            }
            $bk = $this->bucket($a);
            $lastThree = [];
            if ($through !== null) {
                $i = array_search($through, $months, true);
                foreach (array_slice($months, max(0, $i - 2), min(3, $i + 1)) as $m) {
                    $lastThree[] = $act[$id][$m] ?? 0;
                }
            }
            foreach ($months as $i => $m) {
                if ($through !== null && $m <= $through) {
                    $v = $act[$id][$m] ?? 0;
                } else {
                    $v = match ($method) {
                        'runrate' => $lastThree ? (int) round(array_sum($lastThree) / count($lastThree)) : ($bud[$id][$m] ?? 0),
                        'lastyear' => (int) round(($prev[$id][$i + 1] ?? 0) * (1 + $growth / 100)),
                        default => $bud[$id][$m] ?? 0,
                    };
                }
                $buckets[$bk][$m] += $v;
            }
        }
        $profit = [];
        $cash = [];
        $open = (int) $this->openingCash($u, $b, $y);
        $run = $open;
        foreach ($months as $m) {
            $profit[$m] = $buckets['revenue'][$m] - $buckets['cogs'][$m] - $buckets['staff'][$m] - $buckets['opex'][$m];
            $run += $profit[$m];
            $cash[$m] = $run;
        }

        return ['months' => $months, 'actual_through' => $through, 'buckets' => $buckets, 'profit' => $profit, 'cash' => $cash, 'opening_cash' => $open, 'method' => $method];
    }

    /** Cash and bank balance at the start of the year (a rough cash-flow forecast: opening cash plus each month's projected profit). */
    private function openingCash(User $u, Budget $b, int $year): int
    {
        $sites = $b->site_id ? [(int) $b->site_id] : $u->siteIds();

        return (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.status', 'posted')->where('gl_accounts.class', 'cash')->whereDate('journal_entries.entry_date', '<', $year.'-01-01')->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites))
            ->sum(DB::raw('journal_lines.debit_cents - journal_lines.credit_cents'));
    }

    /**
     * Apply percentage changes to the months still to come and see the effect on the year's profit.
     *
     * @param  array{revenue?: float, cogs?: float, staff?: float, opex?: float}  $adj
     * @return array{base: array<string, int>, scenario: array<string, int>, months: array<string, array{base: int, scenario: int}>}
     */
    public function whatIf(array $forecast, array $adj): array
    {
        $through = $forecast['actual_through'];
        $base = $scen = array_fill_keys(array_keys(self::BUCKETS), 0);
        $perMonth = [];
        foreach ($forecast['months'] as $m) {
            $bp = $sp = 0;
            foreach (self::BUCKETS as $k => $_) {
                $v = $forecast['buckets'][$k][$m];
                $s = ($through !== null && $m <= $through) ? $v : (int) round($v * (1 + (float) ($adj[$k] ?? 0) / 100));
                $base[$k] += $v;
                $scen[$k] += $s;
                $bp += $k === 'revenue' ? $v : -$v;
                $sp += $k === 'revenue' ? $s : -$s;
            }
            $perMonth[$m] = ['base' => $bp, 'scenario' => $sp];
        }
        $base['profit'] = $base['revenue'] - $base['cogs'] - $base['staff'] - $base['opex'];
        $scen['profit'] = $scen['revenue'] - $scen['cogs'] - $scen['staff'] - $scen['opex'];

        return ['base' => $base, 'scenario' => $scen, 'months' => $perMonth];
    }

    public function saveScenario(User $by, Budget $b, string $name, array $adj): BudgetScenario
    {
        $this->need($by, 'accounting.post');
        $this->visible($by, $b);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['name' => 'Name the scenario.']);
        }
        $clean = [];
        foreach (array_keys(self::BUCKETS) as $k) {
            $v = $adj[$k] ?? 0;
            if (! is_numeric($v) || $v < -100 || $v > 1000) {
                throw ValidationException::withMessages(['adj' => 'Changes are percentages from -100 to 1000.']);
            }
            $clean[$k] = (float) $v;
        }

        return BudgetScenario::create(['budget_id' => $b->id, 'name' => $name, 'adjustments' => $clean, 'created_by' => $by->id]);
    }
}
