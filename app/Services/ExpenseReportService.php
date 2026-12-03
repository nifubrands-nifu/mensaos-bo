<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Expense reports: spend by branch, category and claimant, the approval queue, receipt compliance, policy exceptions and recurring utility bills. Money is in cents. */
class ExpenseReportService
{
    public const GROUP = ['expenses' => 'Expenses'];

    public const TYPES = [
        'expense_by_branch' => ['Expenses by branch', 'Approved and paid claims for each branch in the period.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
        'expense_by_category' => ['Expenses by category', 'Approved and paid claims for each category, with the category limit.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
        'expense_by_claimant' => ['Expenses by claimant', 'Approved and paid claims for each person.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
        'claims_pipeline' => ['Claims awaiting action', 'Claims submitted and not yet decided, and approved and not yet paid, oldest first.', ['site'], 'finance.view', 'expenses'],
        'receipt_compliance' => ['Receipt compliance', 'Each claim with how many receipt files it has, and whether the category rule needed one.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
        'policy_exceptions' => ['Policy exceptions', 'Claims that were flagged on submission: over the limit or looking like a duplicate.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
        'utilities_analysis' => ['Utilities and recurring bills', 'Recurring bills (rent, power, water, internet...) by month: what fell due and what was paid.', ['site', 'from', 'to'], 'finance.view', 'expenses'],
    ];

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
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    private function base(User $u, array $p, array $status = ['approved', 'paid'])
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);

        return DB::table('expenses')->whereIn('expenses.status', $status)->whereDate('expenses.expense_date', '>=', $from)->whereDate('expenses.expense_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('expenses.site_id', $sites));
    }

    private function grouped(User $u, array $p, string $label, array $join, string $name, string $note): array
    {
        $rows = [];
        foreach ($this->base($u, $p)->join($join[0], $join[1], '=', $join[2])->groupBy('g.id', 'g.'.$name)->selectRaw('g.'.$name.' as n, count(*) as c, sum(expenses.amount_cents) as t, sum(expenses.tax_cents) as x')->orderByDesc('t')->get() as $r) {
            $rows[] = ['name' => $r->n, 'claims' => (int) $r->c, 'tax' => (int) $r->x, 'total' => (int) $r->t];
        }

        return ['columns' => ['name' => [$label, 'text'], 'claims' => ['Claims', 'qty'], 'tax' => ['Tax in total', 'money'], 'total' => ['Total', 'money']], 'rows' => $rows, 'note' => $note];
    }

    private function expenseByBranch(User $u, array $p): array
    {
        return $this->grouped($u, $p, 'Branch', ['sites as g', 'g.id', 'expenses.site_id'], 'name', 'Claims that are approved or paid, by the date of the expense.');
    }

    private function expenseByClaimant(User $u, array $p): array
    {
        return $this->grouped($u, $p, 'Claimant', ['users as g', 'g.id', 'expenses.claimant_id'], 'name', 'Claims that are approved or paid, by the date of the expense.');
    }

    private function expenseByCategory(User $u, array $p): array
    {
        $rows = [];
        foreach ($this->base($u, $p)->join('expense_categories as g', 'g.id', '=', 'expenses.expense_category_id')->groupBy('g.id', 'g.name', 'g.max_cents')->selectRaw('g.name as n, g.max_cents as m, count(*) as c, sum(expenses.amount_cents) as t')->orderByDesc('t')->get() as $r) {
            $rows[] = ['name' => $r->n, 'claims' => (int) $r->c, 'limit' => $r->m === null ? null : (int) $r->m, 'total' => (int) $r->t];
        }

        return ['columns' => ['name' => ['Category', 'text'], 'claims' => ['Claims', 'qty'], 'limit' => ['Limit per claim', 'money'], 'total' => ['Total', 'money']], 'rows' => $rows, 'note' => 'Claims that are approved or paid.'];
    }

    private function claimsPipeline(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $rows = [];
        foreach (DB::table('expenses')->join('users', 'users.id', '=', 'expenses.claimant_id')->whereIn('expenses.status', ['submitted', 'approved'])->when($sites !== null, fn ($q) => $q->whereIn('expenses.site_id', $sites))->orderBy('expenses.expense_date')->orderBy('expenses.id')->select('expenses.number', 'expenses.status', 'expenses.expense_date', 'expenses.amount_cents', 'expenses.policy_flags', 'users.name')->limit(500)->get() as $r) {
            $rows[] = ['number' => $r->number, 'claimant' => $r->name, 'date' => substr((string) $r->expense_date, 0, 10), 'days' => (int) now()->startOfDay()->diffInDays(substr((string) $r->expense_date, 0, 10), false) * -1, 'step' => $r->status === 'submitted' ? 'Awaiting approval' : 'Awaiting payment', 'flagged' => $r->policy_flags ? 'Yes' : '', 'amount' => (int) $r->amount_cents];
        }

        return ['columns' => ['number' => ['Claim', 'text'], 'claimant' => ['Claimant', 'text'], 'date' => ['Spent on', 'date'], 'days' => ['Days old', 'qty'], 'step' => ['Waiting for', 'text'], 'flagged' => ['Flagged', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'Oldest first.'];
    }

    private function receiptCompliance(User $u, array $p): array
    {
        $policy = app(ExpensePolicyService::class);
        $rows = [];
        $cats = \App\Models\ExpenseCategory::all()->keyBy('id');
        foreach ($this->base($u, $p, ['submitted', 'approved', 'paid'])->join('users', 'users.id', '=', 'expenses.claimant_id')->orderBy('expenses.expense_date')->select('expenses.id', 'expenses.number', 'expenses.expense_category_id', 'expenses.amount_cents', 'users.name')->selectRaw('(select count(*) from expense_receipts r where r.expense_id = expenses.id) as n')->limit(1000)->get() as $r) {
            $need = isset($cats[$r->expense_category_id]) ? $policy->receiptThreshold($cats[$r->expense_category_id]) : null;
            $required = $need !== null && (int) $r->amount_cents > $need;
            $rows[] = ['number' => $r->number, 'claimant' => $r->name, 'amount' => (int) $r->amount_cents, 'files' => (int) $r->n, 'required' => $required ? 'Yes' : 'No', 'status' => $required && (int) $r->n === 0 ? 'Missing' : ((int) $r->n > 0 ? 'Attached' : 'Not needed')];
        }

        return ['columns' => ['number' => ['Claim', 'text'], 'claimant' => ['Claimant', 'text'], 'amount' => ['Amount', 'money'], 'files' => ['Receipt files', 'qty'], 'required' => ['Required', 'text'], 'status' => ['Status', 'text']], 'rows' => $rows, 'note' => 'Required means the claim is above the receipt threshold for its category today.'];
    }

    private function policyExceptions(User $u, array $p): array
    {
        $rows = [];
        foreach ($this->base($u, $p, ['submitted', 'approved', 'paid', 'rejected'])->join('users', 'users.id', '=', 'expenses.claimant_id')->whereNotNull('expenses.policy_flags')->orderBy('expenses.expense_date')->select('expenses.number', 'expenses.status', 'expenses.amount_cents', 'expenses.policy_flags', 'users.name')->limit(1000)->get() as $r) {
            $rows[] = ['number' => $r->number, 'claimant' => $r->name, 'status' => ucfirst($r->status), 'flags' => implode('; ', array_map(fn ($k) => ExpensePolicyService::FLAGS[$k] ?? $k, (array) json_decode((string) $r->policy_flags, true))), 'amount' => (int) $r->amount_cents];
        }

        return ['columns' => ['number' => ['Claim', 'text'], 'claimant' => ['Claimant', 'text'], 'status' => ['Status', 'text'], 'flags' => ['Flags', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'Flags are set when the claim is submitted.'];
    }

    private function utilitiesAnalysis(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = [];
        foreach (DB::table('recurring_bills as b')->join('recurring_payments as r', 'r.id', '=', 'b.recurring_payment_id')->leftJoin('expense_categories as c', 'c.id', '=', 'r.expense_category_id')->where('b.status', '!=', 'cancelled')->whereDate('b.due_date', '>=', $from)->whereDate('b.due_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('r.site_id', $sites))
            ->groupBy('month', 'r.name', 'c.name')->orderBy('month')->orderBy('r.name')->selectRaw("substr(b.due_date, 1, 7) as month, r.name as n, c.name as cat, count(*) as bills, sum(b.amount_cents) as due, sum(case when b.status = 'paid' then b.amount_cents else 0 end) as paid")->get() as $x) {
            $rows[] = ['month' => $x->month, 'name' => $x->n, 'category' => $x->cat ?? '—', 'bills' => (int) $x->bills, 'due' => (int) $x->due, 'paid' => (int) $x->paid, 'open' => (int) $x->due - (int) $x->paid];
        }

        return ['columns' => ['month' => ['Month', 'text'], 'name' => ['Bill', 'text'], 'category' => ['Category', 'text'], 'bills' => ['Bills', 'qty'], 'due' => ['Due', 'money'], 'paid' => ['Paid', 'money'], 'open' => ['Still open', 'money']], 'rows' => $rows, 'note' => 'Bills by their due date. Cancelled bills are left out.'];
    }
}
