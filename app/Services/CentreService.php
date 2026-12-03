<?php

namespace App\Services;

use App\Models\AllocationRule;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cost and profit centres. Any dimension on the journal lines (department, cost centre, revenue centre, outlet, project) is a centre. Overhead that is not
 * charged to a centre when it is posted (rent, utilities, head-office labour) is shared out by allocation rules as a management overlay: allocations never
 * post to the ledger, so the ledger totals stay as they are and the centre reports add up to them. Money is in cents.
 */
class CentreService
{
    public const COLUMNS = ['department_id' => 'Department', 'cost_centre_id' => 'Cost centre', 'revenue_centre_id' => 'Profit (revenue) centre', 'outlet_id' => 'Outlet', 'project_id' => 'Project'];

    public const BASES = ['revenue' => 'Share of revenue', 'headcount' => 'Number of staff (departments)', 'equal' => 'Equal shares', 'fixed' => 'Fixed weights (area, covers, agreed split)'];

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** Names of the targets for a column. @return array<int, string> */
    public static function targets(string $col): array
    {
        if ($col === 'department_id') {
            return DB::table('departments')->orderBy('name')->pluck('name', 'id')->all();
        }
        $kind = ['cost_centre_id' => 'cost_centre', 'revenue_centre_id' => 'revenue_centre', 'outlet_id' => 'outlet', 'project_id' => 'project'][$col] ?? null;

        return $kind ? DimensionService::names($kind) : [];
    }

    public function saveRule(User $by, ?AllocationRule $r, array $in): AllocationRule
    {
        $this->need($by, 'accounting.manage');
        $name = trim((string) ($in['name'] ?? ''));
        $col = (string) ($in['target_col'] ?? '');
        $basis = (string) ($in['basis'] ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['name' => 'Name the rule.']);
        }
        if (! isset(self::COLUMNS[$col])) {
            throw ValidationException::withMessages(['target_col' => 'Choose what the cost is shared between.']);
        }
        if (! isset(self::BASES[$basis])) {
            throw ValidationException::withMessages(['basis' => 'Choose a basis.']);
        }
        if ($basis === 'headcount' && $col !== 'department_id') {
            throw ValidationException::withMessages(['basis' => 'Staff numbers are known for departments only.']);
        }
        $src = array_values(array_unique(array_map('intval', (array) ($in['source_account_ids'] ?? []))));
        if (! $src || GlAccount::whereIn('id', $src)->where('type', 'expense')->count() !== count($src)) {
            throw ValidationException::withMessages(['source_account_ids' => 'Choose the expense accounts whose cost is shared out.']);
        }
        $clash = AllocationRule::where('is_active', true)->where('target_col', $col)->when($r, fn ($q) => $q->where('id', '!=', $r->id))->get()->filter(fn ($o) => array_intersect($o->source_account_ids, $src))->first();
        if ($clash && (bool) ($in['is_active'] ?? true)) {
            throw ValidationException::withMessages(['source_account_ids' => 'Rule "'.$clash->name.'" already shares out one of those accounts between the same kind of centre. An account is shared out once.']);
        }
        $valid = self::targets($col);
        $w = [];
        foreach ((array) ($in['weights'] ?? []) as $id => $v) {
            if (trim((string) $v) === '') {
                continue;
            }
            if (! isset($valid[(int) $id]) || ! is_numeric($v) || (float) $v <= 0) {
                throw ValidationException::withMessages(['weights' => 'Weights are numbers above zero, for targets in the list.']);
            }
            $w[(int) $id] = (float) $v;
        }
        if ($basis === 'fixed' && ! $w) {
            throw ValidationException::withMessages(['weights' => 'Give each target its weight.']);
        }
        $site = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        $data = ['name' => $name, 'source_account_ids' => $src, 'site_id' => $site, 'basis' => $basis, 'target_col' => $col, 'weights' => $w ?: null, 'is_active' => (bool) ($in['is_active'] ?? true)];
        $r = $r ? tap($r)->update($data) : AllocationRule::create($data + ['created_by' => $by->id]);
        Audit::record('allocation_rule.save', 'allocation_rule', $r->id, null, ['name' => $name, 'basis' => $basis]);

        return $r;
    }

    /** What the rule shares out in a month: net cost on its accounts, on posted journals. */
    public function pool(AllocationRule $r, string $from, string $to): int
    {
        return (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')->whereIn('journal_lines.gl_account_id', $r->source_account_ids)
            ->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->when($r->site_id, fn ($q) => $q->where('journal_lines.site_id', $r->site_id))->sum(DB::raw('journal_lines.debit_cents - journal_lines.credit_cents'));
    }

    /** @return array<int, float> basis value for each target */
    private function basisValues(AllocationRule $r, string $from, string $to): array
    {
        $set = array_keys((array) $r->weights);
        $names = self::targets($r->target_col);
        $ids = $set ?: array_keys($names);
        $v = [];
        if ($r->basis === 'fixed') {
            return array_map('floatval', (array) $r->weights);
        }
        if ($r->basis === 'equal') {
            return array_fill_keys($ids, 1.0);
        }
        if ($r->basis === 'headcount') {
            $rows = DB::table('employees')->where('status', 'active')->whereNotNull('department_id')->groupBy('department_id')->selectRaw('department_id as k, count(*) as n')->pluck('n', 'k');
            foreach ($ids as $id) {
                if (($rows[$id] ?? 0) > 0) {
                    $v[$id] = (float) $rows[$id];
                }
            }

            return $v;
        }
        $rows = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->where('journal_entries.status', 'posted')->where('gl_accounts.type', 'revenue')
            ->whereNotNull('journal_lines.'.$r->target_col)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->when($r->site_id, fn ($q) => $q->where('journal_lines.site_id', $r->site_id))
            ->groupBy('journal_lines.'.$r->target_col)->selectRaw('journal_lines.'.$r->target_col.' as k, sum(journal_lines.credit_cents - journal_lines.debit_cents) as v')->pluck('v', 'k');
        foreach ($ids as $id) {
            if (($rows[$id] ?? 0) > 0) {
                $v[$id] = (float) $rows[$id];
            }
        }

        return $v;
    }

    /** Split an amount by weights so the parts add up to it exactly (largest remainder). @param array<int, float> $w @return array<int, int> */
    public static function split(int $amount, array $w): array
    {
        $tot = array_sum($w);
        if ($amount === 0 || $tot <= 0) {
            return [];
        }
        $out = [];
        $rem = [];
        foreach ($w as $id => $x) {
            $exact = $amount * $x / $tot;
            $out[$id] = (int) floor($exact);
            $rem[$id] = $exact - $out[$id];
        }
        $left = $amount - array_sum($out);
        arsort($rem);
        foreach (array_keys($rem) as $id) {
            if ($left <= 0) {
                break;
            }
            $out[$id]++;
            $left--;
        }

        return $out;
    }

    /** Share out a month for every active rule. Running it again replaces that month's results. @return array{rules: int, allocated: int, unallocated: int} */
    public function run(User $by, string $period): array
    {
        $this->need($by, 'accounting.post');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Choose a month.']);
        }
        $from = $period.'-01';
        $to = date('Y-m-t', strtotime($from));
        $n = $alloc = $un = 0;
        DB::transaction(function () use ($by, $period, $from, $to, &$n, &$alloc, &$un) {
            foreach (AllocationRule::where('is_active', true)->orderBy('id')->get() as $r) {
                DB::table('allocation_results')->where('allocation_rule_id', $r->id)->where('period', $period)->delete();
                $pool = $this->pool($r, $from, $to);
                $w = $this->basisValues($r, $from, $to);
                $parts = $pool > 0 ? self::split($pool, $w) : [];
                foreach ($parts as $id => $c) {
                    DB::table('allocation_results')->insert(['allocation_rule_id' => $r->id, 'period' => $period, 'target_id' => $id, 'basis_value' => $w[$id], 'amount_cents' => $c]);
                }
                $n++;
                $alloc += array_sum($parts);
                $un += max(0, $pool) - array_sum($parts);
            }
            Audit::record('allocation.run', 'gl_period', $period, null, ['rules' => $n, 'allocated_cents' => $alloc, 'unallocated_cents' => $un]);
        });

        return ['rules' => $n, 'allocated' => $alloc, 'unallocated' => $un];
    }
}
