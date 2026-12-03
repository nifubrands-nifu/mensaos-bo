<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One dashboard per module (Sales, Purchase Manager, Finance, HR, CRM): the figures that matter on top, then charts, then the
 * reports for that module. Inventory and Banqueting already have theirs and are linked from the same menu position.
 * Money is shown in the currency with the most activity, never added across currencies.
 */
class ModuleDashboardController extends Controller
{
    private const MODULES = [
        'sales' => ['Sales dashboard', 'sales.view'],
        'purchase' => ['Purchase Manager dashboard', 'purchasing.view'],
        'finance' => ['Finance dashboard', 'finance.view'],
        'hr' => ['HR dashboard', 'hr.view'],
        'crm' => ['CRM dashboard', 'customers.view'],
    ];

    public function show(Request $r, string $module)
    {
        abort_unless(isset(self::MODULES[$module]), 404);
        [$title, $perm] = self::MODULES[$module];
        abort_unless($r->user()->allows($perm), 403);
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $siteId = (int) $r->query('site') ?: null;
        $ids = $siteId && $sites->contains('id', $siteId) ? [$siteId] : $sites->pluck('id')->all();
        $data = $this->{$module}($r, $ids);

        return view('moduledash.show', $data + ['title' => $title, 'module' => $module, 'sites' => $sites, 'siteId' => $siteId]);
    }

    private function tile(string $label, string|int $value, string $sub = '', ?string $url = null): array
    {
        return ['label' => $label, 'value' => (string) $value, 'sub' => $sub, 'url' => $url];
    }

    private function money(int $cents, string $cur): string
    {
        return trim($cur.' '.number_format($cents / 100, 2));
    }

    private function chart(string $title, string $type, array $labels, array $values, string $fmt = 'num', string $cur = ''): array
    {
        return ['title' => $title, 'type' => $type, 'labels' => array_values($labels), 'fmt' => $fmt, 'cur' => $cur, 'values' => array_values($values)];
    }

    /** @return array<string, int> the last $n days as date => 0 */
    private function days(int $n): array
    {
        $o = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $o[now()->subDays($i)->toDateString()] = 0;
        }

        return $o;
    }

    private function months(int $n): array
    {
        $o = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $o[now()->startOfMonth()->subMonths($i)->format('Y-m')] = 0;
        }

        return $o;
    }

    // ------------------------------------------------------------------ Sales

    private function sales(Request $r, array $ids): array
    {
        $base = fn () => Sale::visibleTo($r->user())->whereIn('sales.site_id', $ids)->where('sales.status', 'closed');
        $cur = (string) ((clone $base())->whereDate('business_date', '>=', now()->subDays(30))->selectRaw('currency, sum(total_cents) t')->groupBy('currency')->orderByDesc('t')->value('currency') ?: '');
        $q = fn () => $base()->when($cur !== '', fn ($x) => $x->where('sales.currency', $cur));
        $sum = fn ($from, $to = null) => (int) (clone $q())->whereDate('business_date', '>=', $from)->when($to, fn ($x) => $x->whereDate('business_date', '<=', $to))->sum('total_cents');
        $cnt = fn ($from) => (int) (clone $q())->whereDate('business_date', '>=', $from)->count();
        $today = now()->toDateString();
        $week = now()->subDays(6)->toDateString();
        $month = now()->startOfMonth()->toDateString();
        $prev = $sum(now()->subDays(13)->toDateString(), now()->subDays(7)->toDateString());
        $thisWeek = $sum($week);
        $delta = $prev > 0 ? round(($thisWeek - $prev) / $prev * 100) : null;
        $orders30 = $cnt(now()->subDays(29)->toDateString());
        $total30 = $sum(now()->subDays(29)->toDateString());

        $perDay = $this->days(30);
        foreach ((clone $q())->whereDate('business_date', '>=', now()->subDays(29))->selectRaw('business_date d, sum(total_cents) t')->groupBy('business_date')->get() as $row) {
            $perDay[substr((string) $row->d, 0, 10)] = (int) $row->t;
        }
        $byType = (clone $q())->whereDate('business_date', '>=', now()->subDays(29))->selectRaw("coalesce(order_type,'other') k, sum(total_cents) t")->groupBy('k')->orderByDesc('t')->pluck('t', 'k')->map(fn ($v) => (int) $v)->all();
        $byServer = (clone $q())->whereDate('business_date', '>=', now()->subDays(29))->whereNotNull('waiter')->selectRaw('waiter k, sum(total_cents) t')->groupBy('waiter')->orderByDesc('t')->limit(8)->pluck('t', 'k')->map(fn ($v) => (int) $v)->all();
        $byHour = array_fill(0, 24, 0);
        foreach ((clone $q())->whereDate('business_date', '>=', now()->subDays(29))->whereNotNull('closed_at')->get(['closed_at', 'total_cents']) as $s) {
            $byHour[(int) Carbon::parse($s->closed_at)->setTimezone(config('app.timezone'))->format('G')] += (int) $s->total_cents;
        }
        $hours = array_filter($byHour, fn ($v) => $v > 0);

        return [
            'sub' => 'Trading across your sites. The last 30 days unless it says otherwise.',
            'tiles' => [
                $this->tile('Today', $this->money($sum($today), $cur), $cnt($today).' orders', route('sales.reports')),
                $this->tile('Last 7 days', $this->money($thisWeek, $cur), $delta === null ? '' : (($delta >= 0 ? '+' : '').$delta.'% on the 7 days before')),
                $this->tile('This month', $this->money($sum($month), $cur), $cnt($month).' orders'),
                $this->tile('Average order', $this->money($orders30 ? intdiv($total30, $orders30) : 0, $cur), 'last 30 days'),
            ],
            'charts' => [
                $this->chart('Sales by day', 'line', array_map(fn ($d) => substr($d, 5), array_keys($perDay)), $perDay, 'money', $cur),
                $this->chart('By order type', 'donut', array_keys($byType), $byType, 'money', $cur),
                $this->chart('Busiest hours (sales)', 'bar', array_map(fn ($h) => sprintf('%02d', $h), array_keys($hours)), $hours, 'money', $cur),
                $this->chart('Top servers', 'hbar', array_keys($byServer), $byServer, 'money', $cur),
            ],
            'links' => [['Quick reports (tender, order type, shift, waiter, item)', route('sales.reports')], ['Report catalogue', route('reports.index')], ['Till shifts', route('till.index')]],
        ];
    }

    // ------------------------------------------------------------------ Purchasing

    private function purchase(Request $r, array $ids): array
    {
        $cur = (string) ($this->currencyOf($ids) ?: '');
        $po = DB::table('purchase_orders')->whereIn('site_id', $ids);
        $spendOf = fn ($q) => (int) $q->join('purchase_order_lines as l', 'l.purchase_order_id', '=', 'purchase_orders.id')->selectRaw('coalesce(sum(l.qty * l.unit_cost_cents),0) s')->value('s');
        $live = fn () => DB::table('purchase_orders')->whereIn('site_id', $ids)->whereNotIn('purchase_orders.status', ['draft', 'cancelled', 'canceled']);
        $monthSpend = $spendOf($live()->where('purchase_orders.created_at', '>=', now()->startOfMonth()));
        $open = (clone $po)->whereIn('status', ['submitted', 'approved', 'partially_received'])->count();
        $inv = fn () => DB::table('supplier_invoices')->whereIn('site_id', $ids)->whereIn('status', ['entered', 'approved'])->whereNull('payment_batch_id');
        $payable = (int) $inv()->sum('lines_total_cents');
        $overdue = (int) $inv()->whereDate('due_date', '<', now())->sum('lines_total_cents');

        $weeks = [];
        for ($i = 11; $i >= 0; $i--) {
            $weeks[now()->startOfWeek()->subWeeks($i)->format('d M')] = 0;
        }
        foreach ($live()->join('purchase_order_lines as l', 'l.purchase_order_id', '=', 'purchase_orders.id')->where('purchase_orders.created_at', '>=', now()->startOfWeek()->subWeeks(11))->get(['purchase_orders.created_at as at', 'l.qty', 'l.unit_cost_cents']) as $x) {
            $k = Carbon::parse($x->at)->startOfWeek()->format('d M');
            if (isset($weeks[$k])) {
                $weeks[$k] += (int) round($x->qty * $x->unit_cost_cents);
            }
        }
        $bySupplier = $live()->join('purchase_order_lines as l', 'l.purchase_order_id', '=', 'purchase_orders.id')->join('suppliers as s', 's.id', '=', 'purchase_orders.supplier_id')->groupBy('s.name')->selectRaw('s.name n, sum(l.qty * l.unit_cost_cents) t')->orderByDesc('t')->limit(8)->pluck('t', 'n')->map(fn ($v) => (int) round($v))->all();
        $byStatus = (clone $po)->selectRaw('status k, count(*) c')->groupBy('status')->pluck('c', 'k')->map(fn ($v) => (int) $v)->all();
        $aging = ['Overdue' => 0, 'Due in 7 days' => 0, '8 to 30 days' => 0, 'Later' => 0];
        foreach ($inv()->get(['due_date', 'lines_total_cents']) as $i) {
            $d = Carbon::parse($i->due_date)->startOfDay()->diffInDays(now()->startOfDay(), false) * -1;
            $aging[$d < 0 ? 'Overdue' : ($d <= 7 ? 'Due in 7 days' : ($d <= 30 ? '8 to 30 days' : 'Later'))] += (int) $i->lines_total_cents;
        }

        return [
            'sub' => 'Orders, spend and what is owed to suppliers.',
            'tiles' => [
                $this->tile('Spend this month', $this->money($monthSpend, $cur), 'orders raised, not drafts', route('purchasing.orders')),
                $this->tile('Orders in progress', $open, 'submitted, approved or part received', route('purchasing.orders')),
                $this->tile('Owed to suppliers', $this->money($payable, $cur), 'approved invoices not yet paid'),
                $this->tile('Overdue', $this->money($overdue, $cur), 'past the due date'),
            ],
            'charts' => [
                $this->chart('Spend per week', 'bar', array_keys($weeks), $weeks, 'money', $cur),
                $this->chart('Spend by supplier', 'hbar', array_keys($bySupplier), $bySupplier, 'money', $cur),
                $this->chart('Orders by status', 'donut', array_map(fn ($s) => ucfirst(str_replace('_', ' ', $s)), array_keys($byStatus)), $byStatus),
                $this->chart('Invoices by due date', 'bar', array_keys($aging), $aging, 'money', $cur),
            ],
            'links' => [['List of orders', route('purchasing.orders')], ['Supplier rating', route('stockreports.show', 'supplier_rating')], ['Stock reports', route('stockreports.index')], ['Stock control dashboard', route('inventory.dashboard')]],
        ];
    }

    // ------------------------------------------------------------------ Finance

    private function finance(Request $r, array $ids): array
    {
        $cur = (string) ($this->currencyOf($ids) ?: '');
        $accounts = DB::table('financial_accounts')->where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->orWhereIn('site_id', $ids))->get(['id', 'name']);
        $bal = [];
        foreach ($accounts as $a) {
            $bal[$a->name] = (int) DB::table('account_entries')->where('financial_account_id', $a->id)->sum('amount_cents');
        }
        arsort($bal);
        $ex = fn () => DB::table('expenses')->whereIn('site_id', $ids);
        $monthEx = (int) $ex()->whereDate('expense_date', '>=', now()->startOfMonth())->sum('amount_cents');
        $await = (int) $ex()->whereIn('status', ['submitted', 'pending'])->count();
        $byCat = $ex()->join('expense_categories as c', 'c.id', '=', 'expenses.expense_category_id')->whereDate('expense_date', '>=', now()->startOfMonth()->subMonths(2))->groupBy('c.name')->selectRaw('c.name n, sum(amount_cents) t')->orderByDesc('t')->pluck('t', 'n')->map(fn ($v) => (int) $v)->all();
        $exMonth = $this->months(6);
        foreach ($ex()->whereDate('expense_date', '>=', now()->startOfMonth()->subMonths(5))->get(['expense_date', 'amount_cents']) as $e) {
            $k = substr((string) $e->expense_date, 0, 7);
            if (isset($exMonth[$k])) {
                $exMonth[$k] += (int) $e->amount_cents;
            }
        }
        $in = $out = $this->months(6);
        $aid = $accounts->pluck('id')->all();
        foreach (DB::table('account_entries')->whereIn('financial_account_id', $aid)->where('created_at', '>=', now()->startOfMonth()->subMonths(5))->where('type', '!=', 'opening')->get(['created_at', 'amount_cents']) as $e) {
            $k = Carbon::parse($e->created_at)->format('Y-m');
            if (isset($in[$k])) {
                $e->amount_cents >= 0 ? $in[$k] += (int) $e->amount_cents : $out[$k] += abs((int) $e->amount_cents);
            }
        }

        return [
            'sub' => 'Cash and bank, expenses and the movement of money.',
            'tiles' => [
                $this->tile('Cash and bank', $this->money((int) array_sum($bal), $cur), count($bal).' accounts', route('finance.accounts')),
                $this->tile('Expenses this month', $this->money($monthEx, $cur), '', route('expenses.index')),
                $this->tile('Expenses waiting', $await, 'submitted, to approve', route('expenses.index')),
                $this->tile('Money in, last 30 days', $this->money((int) DB::table('account_entries')->whereIn('financial_account_id', $aid)->where('amount_cents', '>', 0)->where('type', '!=', 'opening')->where('created_at', '>=', now()->subDays(30))->sum('amount_cents'), $cur)),
            ],
            'charts' => [
                $this->chart('Balance by account', 'hbar', array_keys($bal), $bal, 'money', $cur),
                $this->chart('Expenses by category (3 months)', 'donut', array_keys($byCat), $byCat, 'money', $cur),
                $this->chart('Expenses by month', 'bar', array_keys($exMonth), $exMonth, 'money', $cur),
                ['title' => 'Money in and out', 'type' => 'bar', 'labels' => array_keys($in), 'fmt' => 'money', 'cur' => $cur, 'sets' => [['name' => 'In', 'values' => array_values($in)], ['name' => 'Out', 'values' => array_values($out)]]],
            ],
            'links' => [['Profit & loss', route('accounting.report', 'profit_loss')], ['Balance sheet', route('accounting.report', 'balance_sheet')], ['Cash flow', route('accounting.report', 'cash_flow')], ['Trial balance', route('accounting.report', 'trial_balance')], ['Accounts', route('finance.accounts')]],
        ];
    }

    // ------------------------------------------------------------------ HR

    private function hr(Request $r, array $ids): array
    {
        $emp = fn () => DB::table('employees');
        $active = (int) $emp()->where('status', 'active')->count();
        $byDept = $emp()->where('employees.status', 'active')->leftJoin('departments as d', 'd.id', '=', 'employees.department_id')->selectRaw("coalesce(d.name,'No department') n, count(*) c")->groupBy('n')->orderByDesc('c')->pluck('c', 'n')->map(fn ($v) => (int) $v)->all();
        $byStatus = $emp()->selectRaw('status k, count(*) c')->groupBy('status')->pluck('c', 'k')->map(fn ($v) => (int) $v)->all();
        $runs = DB::table('payroll_runs')->orderByDesc('period_start')->limit(6)->get()->reverse()->values();
        $last = $runs->last();
        $hires = $this->months(12);
        foreach ($emp()->whereNotNull('start_date')->where('start_date', '>=', now()->startOfMonth()->subMonths(11))->pluck('start_date') as $d) {
            $k = substr((string) $d, 0, 7);
            if (isset($hires[$k])) {
                $hires[$k]++;
            }
        }
        $cur = (string) (DB::table('payroll_runs')->value('currency') ?: '');

        return [
            'sub' => 'People, departments and what payroll costs.',
            'tiles' => [
                $this->tile('Active people', $active, '', route('hr.index')),
                $this->tile('Departments', count($byDept)),
                $this->tile('Last payroll gross', $last ? $this->money((int) $last->gross_cents, $cur) : '-', $last ? (Carbon::parse($last->period_start)->format('M Y').', '.$last->status) : 'no run yet', route('payroll.index')),
                $this->tile('Last payroll net', $last ? $this->money((int) $last->net_cents, $cur) : '-', $last ? ($last->payslip_count.' payslips') : ''),
            ],
            'charts' => [
                $this->chart('People by department', 'hbar', array_keys($byDept), $byDept),
                $this->chart('People by status', 'donut', array_map('ucfirst', array_keys($byStatus)), $byStatus),
                ['title' => 'Payroll: gross and net', 'type' => 'bar', 'labels' => $runs->map(fn ($x) => Carbon::parse($x->period_start)->format('M y'))->all(), 'fmt' => 'money', 'cur' => $cur, 'sets' => [['name' => 'Gross', 'values' => $runs->map(fn ($x) => (int) $x->gross_cents)->all()], ['name' => 'Net', 'values' => $runs->map(fn ($x) => (int) $x->net_cents)->all()]]],
                $this->chart('Hires by month', 'bar', array_map(fn ($m) => substr($m, 2), array_keys($hires)), $hires),
            ],
            'links' => [['People', route('hr.index')], ['Payroll runs', route('payroll.index')]],
        ];
    }

    // ------------------------------------------------------------------ CRM

    private function crm(Request $r, array $ids): array
    {
        $c = fn () => DB::table('customers');
        $total = (int) $c()->count();
        $new30 = (int) $c()->where('created_at', '>=', now()->subDays(30))->count();
        $active30 = (int) $c()->where('last_activity_at', '>=', now()->subDays(30))->count();
        $growth = $this->months(12);
        foreach ($c()->where('created_at', '>=', now()->startOfMonth()->subMonths(11))->pluck('created_at') as $d) {
            $k = Carbon::parse($d)->format('Y-m');
            if (isset($growth[$k])) {
                $growth[$k]++;
            }
        }
        $bySource = $c()->selectRaw("coalesce(source,'other') k, count(*) n")->groupBy('k')->pluck('n', 'k')->map(fn ($v) => (int) $v)->all();
        $byType = $c()->selectRaw('type k, count(*) n')->groupBy('type')->pluck('n', 'k')->map(fn ($v) => (int) $v)->all();

        return [
            'sub' => 'Customers, how they arrive and how many are active.',
            'tiles' => [
                $this->tile('Customers', $total, '', route('customers.index')),
                $this->tile('New, last 30 days', $new30),
                $this->tile('Active, last 30 days', $active30, $total ? round($active30 / $total * 100).'% of all customers' : ''),
                $this->tile('Companies', (int) ($byType['company'] ?? 0)),
            ],
            'charts' => [
                $this->chart('New customers by month', 'bar', array_map(fn ($m) => substr($m, 2), array_keys($growth)), $growth),
                $this->chart('Where they came from', 'donut', array_map('ucfirst', array_keys($bySource)), $bySource),
                $this->chart('People and companies', 'donut', array_map('ucfirst', array_keys($byType)), $byType),
            ],
            'links' => [['Customers', route('customers.index')], ['Loyalty', route('programs.loyalty')], ['Accounts', route('programs.accounts')]],
        ];
    }

    /** The currency with the most sales (the Back Office never adds currencies together). */
    private function currencyOf(array $ids): ?string
    {
        return Schema::hasTable('sales') ? DB::table('sales')->whereIn('site_id', $ids)->where('status', 'closed')->selectRaw('currency, sum(total_cents) t')->groupBy('currency')->orderByDesc('t')->value('currency') : null;
    }
}
