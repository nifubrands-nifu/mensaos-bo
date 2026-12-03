<?php

namespace App\Services;

use App\Models\AllocationRule;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Income statements by department, cost centre, profit centre, outlet and project, with overhead allocated. Delegated to by FinanceReportService. Money is in cents. */
class CentreReportService
{
    public const GROUP = ['centres' => 'Cost and profit centres'];

    public const TYPES = [
        'departmental_income' => ['Departmental income statement', 'Revenue, cost of sales, staff and other direct costs by department, then the overhead allocated to it and its profit.', ['site', 'from', 'to'], 'accounting.view', 'centres'],
        'cost_centre_report' => ['Cost centre report', 'Costs charged to each cost centre (kitchen, bar, housekeeping, head office...), with allocated overhead.', ['site', 'from', 'to'], 'accounting.view', 'centres'],
        'profit_centre_report' => ['Profit centre report', 'Revenue, direct costs, allocated overhead and profit for each revenue centre (restaurant, bar, events, delivery...).', ['site', 'from', 'to'], 'accounting.view', 'centres'],
        'outlet_profitability' => ['Outlet profitability', 'Revenue, direct costs, allocated overhead and profit for each outlet.', ['site', 'from', 'to'], 'accounting.view', 'centres'],
        'project_profitability' => ['Project profitability', 'Revenue, direct costs, allocated overhead and profit for each project.', ['site', 'from', 'to'], 'accounting.view', 'centres'],
        'overhead_allocation' => ['Overhead allocation detail', 'How each rule shared its cost out, month by month: the basis value of each target and the amount it was charged.', ['from', 'to'], 'accounting.view', 'centres'],
        'labour_by_centre' => ['Labour cost by centre', 'Staff cost accounts by department and by cost centre for the period.', ['site', 'from', 'to'], 'accounting.view', 'centres'],
    ];

    private const COL = ['departmental_income' => 'department_id', 'cost_centre_report' => 'cost_centre_id', 'profit_centre_report' => 'revenue_centre_id', 'outlet_profitability' => 'outlet_id', 'project_profitability' => 'project_id'];

    private function sites(User $u, array $p): ?array
    {
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one) {
            abort_unless($u->canSeeSite($one), 403, 'That site is not available to you.');

            return [$one];
        }

        return $u->siteIds();
    }

    private function range(array $p): array
    {
        $d = fn (string $k, string $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p[$k] ?? '')) && checkdate((int) substr($p[$k], 5, 2), (int) substr($p[$k], 8, 2), (int) substr($p[$k], 0, 4)) ? $p[$k] : $def;
        $from = $d('from', now()->startOfMonth()->toDateString());
        $to = $d('to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    public function run(User $u, string $type, array $p): array
    {
        if (isset(self::COL[$type])) {
            return $this->statement($u, self::COL[$type], $p);
        }

        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    private function statement(User $u, string $col, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = CentreService::targets($col);
        $rules = $sites === null ? AllocationRule::where('is_active', true)->where('target_col', $col)->get() : collect();
        $poolAccts = $rules->pluck('source_account_ids')->flatten()->unique()->all();
        $q = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted')
            ->whereIn('gl_accounts.type', ['revenue', 'expense'])->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites))
            ->when($poolAccts, fn ($w) => $w->whereNotIn('journal_lines.gl_account_id', $poolAccts));
        $data = [];
        foreach ($q->groupBy('journal_lines.'.$col, 'gl_accounts.type', 'gl_accounts.class')->selectRaw('journal_lines.'.$col.' as k, gl_accounts.type as t, gl_accounts.class as c, sum(journal_lines.debit_cents) as dr, sum(journal_lines.credit_cents) as cr')->get() as $r) {
            $k = $r->k === null ? 0 : (int) $r->k;
            $data[$k] ??= ['revenue' => 0, 'cogs' => 0, 'staff' => 0, 'other' => 0, 'allocated' => 0];
            if ($r->t === 'revenue') {
                $data[$k]['revenue'] += (int) $r->cr - (int) $r->dr;
            } else {
                $data[$k][in_array($r->c, ['cogs', 'staff'], true) ? $r->c : 'other'] += (int) $r->dr - (int) $r->cr;
            }
        }
        $pool = 0;
        $svc = app(CentreService::class);
        foreach ($rules as $r) {
            $pool += $svc->pool($r, $from, $to);
        }
        $allocated = 0;
        if ($rules->isNotEmpty()) {
            foreach (DB::table('allocation_results')->whereIn('allocation_rule_id', $rules->pluck('id'))->where('period', '>=', substr($from, 0, 7))->where('period', '<=', substr($to, 0, 7))->groupBy('target_id')->selectRaw('target_id, sum(amount_cents) as a')->get() as $r) {
                $data[(int) $r->target_id] ??= ['revenue' => 0, 'cogs' => 0, 'staff' => 0, 'other' => 0, 'allocated' => 0];
                $data[(int) $r->target_id]['allocated'] += (int) $r->a;
                $allocated += (int) $r->a;
            }
        }
        $rows = [];
        $row = function (string $name, array $d) {
            $contrib = $d['revenue'] - $d['cogs'] - $d['staff'] - $d['other'];
            $profit = $contrib - $d['allocated'];

            return ['centre' => $name, 'revenue' => $d['revenue'], 'cogs' => $d['cogs'], 'staff' => $d['staff'], 'other' => $d['other'], 'contribution' => $contrib, 'allocated' => $d['allocated'], 'profit' => $profit, 'margin' => $d['revenue'] > 0 ? round($profit / $d['revenue'] * 100, 1) : null];
        };
        uksort($data, fn ($a, $b) => ($a === 0) <=> ($b === 0) ?: strcmp($names[$a] ?? '', $names[$b] ?? ''));
        $tot = ['revenue' => 0, 'cogs' => 0, 'staff' => 0, 'other' => 0, 'allocated' => 0];
        foreach ($data as $k => $d) {
            $rows[] = $row($k === 0 ? 'Not assigned to a centre' : ($names[$k] ?? '#'.$k), $d);
            foreach ($tot as $f => $_) {
                $tot[$f] += $d[$f];
            }
        }
        if ($pool - $allocated !== 0) {
            $un = ['revenue' => 0, 'cogs' => 0, 'staff' => 0, 'other' => 0, 'allocated' => $pool - $allocated];
            $rows[] = $row('Overhead not yet allocated', $un);
            $tot['allocated'] += $pool - $allocated;
        }
        $rows[] = $row('Total', $tot);

        return ['columns' => ['centre' => ['Centre', 'text'], 'revenue' => ['Revenue', 'money'], 'cogs' => ['Cost of sales', 'money'], 'staff' => ['Staff costs', 'money'], 'other' => ['Other direct costs', 'money'], 'contribution' => ['Contribution', 'money'], 'allocated' => ['Allocated overhead', 'money'], 'profit' => ['Profit', 'money'], 'margin' => ['Margin %', 'pct']], 'rows' => $rows,
            'note' => $sites === null
                ? 'The total is the ledger\'s profit for the period. Allocation is a management overlay and does not post to the ledger. Costs and revenue posted without this dimension appear under "Not assigned". Overhead is shared out by whole month, so run the allocation for each month in the range.'
                : 'Overhead allocation is shown for users who see every branch; this view has direct costs only.'];
    }

    private function overheadAllocation(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        $rules = AllocationRule::all()->keyBy('id');
        foreach (DB::table('allocation_results')->where('period', '>=', substr($from, 0, 7))->where('period', '<=', substr($to, 0, 7))->orderBy('period')->orderBy('allocation_rule_id')->orderByDesc('amount_cents')->get() as $r) {
            $rule = $rules[$r->allocation_rule_id] ?? null;
            $rows[] = ['period' => $r->period, 'rule' => $rule->name ?? '#'.$r->allocation_rule_id, 'basis' => $rule ? CentreService::BASES[$rule->basis] : '', 'target' => $rule ? (CentreService::targets($rule->target_col)[$r->target_id] ?? '#'.$r->target_id) : '#'.$r->target_id, 'value' => (float) $r->basis_value, 'amount' => (int) $r->amount_cents];
        }

        return ['columns' => ['period' => ['Month', 'text'], 'rule' => ['Rule', 'text'], 'basis' => ['Basis', 'text'], 'target' => ['Charged to', 'text'], 'value' => ['Basis value', 'qty'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'Basis value is revenue in cents, staff headcount, or the weight, depending on the rule.'];
    }

    private function labourByCentre(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = [];
        foreach (['department_id' => 'Department', 'cost_centre_id' => 'Cost centre'] as $col => $label) {
            $names = CentreService::targets($col);
            $q = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted')->where('gl_accounts.class', 'staff')
                ->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites));
            foreach ($q->groupBy('journal_lines.'.$col)->selectRaw('journal_lines.'.$col.' as k, sum(journal_lines.debit_cents - journal_lines.credit_cents) as a')->get() as $r) {
                $rows[] = ['by' => $label, 'centre' => $r->k === null ? 'Not assigned' : ($names[$r->k] ?? '#'.$r->k), 'amount' => (int) $r->a];
            }
        }

        return ['columns' => ['by' => ['Split by', 'text'], 'centre' => ['Centre', 'text'], 'amount' => ['Staff cost', 'money']], 'rows' => $rows, 'note' => 'Payroll postings carry the department of each employee; manual journals carry what you chose on the line.'];
    }
}
