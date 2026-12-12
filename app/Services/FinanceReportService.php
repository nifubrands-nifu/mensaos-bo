<?php

namespace App\Services;

use App\Models\GlAccount;
use App\Models\JournalLine;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Finance reports: sales, ledger and analytics. Same result shape as the stock reports:
 *   ['columns' => [key => [label, kind]], 'rows' => [[key => value]], 'note' => string]   kind: text | qty | money (cents) | pct | date
 * TYPES[type] = [label, description, params, permission, group]. Everything is limited to the sites the user can see.
 */
class FinanceReportService
{
    public const GROUPS = ['sales' => 'Sales reports', 'analytics' => 'Sales analytics', 'ledger' => 'Ledger reports', 'ledger_analytics' => 'Ledger analytics'] + PayablesReportService::GROUPS + ['tax' => 'Tax and compliance'] + CentreReportService::GROUP + ControlReportService::GROUP + ExpenseReportService::GROUP + GroupReportService::GROUP + StockReconService::GROUP;

    public const TYPES = [
        // sales reports (sales.view)
        'daily_sales' => ['Daily sales report', 'Each trading day: receipts, covers, sales before and after discount, service charge, tax, total, refunds and the average receipt.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'revenue_by_branch' => ['Revenue by branch', 'Sales, discounts, tax and average receipt for each branch.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'revenue_by_outlet' => ['Revenue by outlet', 'Revenue posted to the ledger for each outlet (the outlet dimension on the journal lines).', ['site', 'from', 'to'], 'accounting.view', 'sales'],
        'revenue_by_department' => ['Revenue by department', 'Revenue posted to the ledger for each department (the department dimension on the journal lines).', ['site', 'from', 'to'], 'accounting.view', 'sales'],
        'revenue_by_category' => ['Revenue by product category', 'Units, sales and share of sales for each menu category.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'revenue_by_payment' => ['Revenue by payment method', 'What was taken by cash, card, mobile money and every other tender, less refunds.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'sales_by_cashier' => ['Sales by cashier', 'Receipts and sales of each cashier (the person who ran the till shift), with discounts, refunds and any cash variance.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'sales_by_waiter' => ['Sales by waiter', 'Receipts, covers, sales, discounts and average receipt for each waiter.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'sales_by_period' => ['Sales by service period', 'Sales for breakfast, lunch, dinner and late hours, by the time the receipt was closed.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'discounts' => ['Discounts and promotions', 'Discounts given by branch and waiter: receipts discounted, amount, share of sales and the largest discount.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'voids_refunds' => ['Void and refund report', 'Voided receipts by reason and receipts that were refunded, with amounts and who served them.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'sales_tax' => ['Sales tax report', 'Tax collected on sales by branch and day, with the sales it was charged on and the effective rate.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'service_charge' => ['Service charge report', 'Service charge collected by branch and day, and its share of sales.', ['site', 'from', 'to'], 'sales.view', 'sales'],
        'sales_reconciliation' => ['Sales reconciliation', 'For each branch and day: sales on the receipts, what was paid, and what the ledger holds for those sales, with the differences.', ['site', 'from', 'to'], 'accounting.view', 'sales'],
        // sales analytics
        'revenue_growth' => ['Revenue growth', 'Net sales for each month, the change on the month before and on the same month a year earlier.', ['site', 'to'], 'sales.view', 'analytics'],
        'avg_transaction' => ['Average transaction value', 'The average receipt for each month and branch, with receipts and covers.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'revenue_per_customer' => ['Revenue per customer and per seat', 'Sales per cover for each branch, and sales per available seat per day where the floor plan has seats.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'weekday_weekend' => ['Weekday and weekend sales', 'Sales for each day of the week, and weekdays against weekends.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'channel_profitability' => ['Sales channel profitability', 'For dine-in, takeaway, delivery and every other order type: sales, recipe cost of what was sold and the margin.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'fnb_cost' => ['Food & beverage cost', 'Sales, recipe cost and cost percentage for food, soft drinks and alcohol, with the cost of sales the books carry for the same dates.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'discount_dependency' => ['Discount dependency', 'Each month: the share of receipts that carried a discount, discounts as a share of sales, and how a discounted receipt compares with a full-price one.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        'revenue_leakage' => ['Revenue leakage detection', 'Places where money may be slipping: closed receipts not fully paid, heavy discounts, voids, refunds, till shifts short of cash and lines sold at nothing.', ['site', 'from', 'to'], 'sales.view', 'analytics'],
        // ledger reports (accounting.view)
        'general_ledger' => ['General ledger report', 'Every account with its opening balance, the debits and credits in the period and its closing balance. Choose dimensions to look at a slice of the books.', ['site', 'from', 'to', 'dims'], 'accounting.view', 'ledger'],
        'account_activity' => ['Account activity report', 'The postings on one account, with a running balance and the dimensions they were booked to.', ['site', 'from', 'to', 'account', 'dims'], 'accounting.view', 'ledger'],
        'journal_register' => ['Journal register', 'Every journal in the period with its state, who prepared, approved and posted it, and its total.', ['site', 'from', 'to', 'state'], 'accounting.view', 'ledger'],
        'journal_audit' => ['Journal audit trail', 'Everything done to journals and periods: created, submitted, approved, posted, reversed, replaced, rejected, with who and why.', ['from', 'to'], 'accounting.view', 'ledger'],
        'balance_summary' => ['Account balance summary', 'Account balances as at a date, grouped by account type with a total for each.', ['site', 'to', 'dims'], 'accounting.view', 'ledger'],
        'suspense' => ['Suspense account report', 'Postings sitting on the suspense accounts (money in or out with no classification yet), oldest first.', ['site', 'to'], 'accounting.view', 'ledger'],
        'unposted_journals' => ['Unposted journal report', 'Journals that are not in the books yet: drafts, submitted and approved, with how long each has waited.', ['site'], 'accounting.view', 'ledger'],
        'period_comparison' => ['Period comparison', 'Income and expense accounts for one period against another, with the change in money and percent.', ['site', 'from', 'to', 'from2', 'to2'], 'accounting.view', 'ledger'],
        'account_reconciliation' => ['Account reconciliation', 'Each bank and cash account: the ledger balance against the account\'s own record, and the difference.', ['to'], 'accounting.view', 'ledger'],
        // ledger analytics
        'expenses_by_branch' => ['Expenses by account and branch', 'Expense accounts down the page and branches across it, for the period.', ['site', 'from', 'to'], 'accounting.view', 'ledger_analytics'],
        'revenue_by_account_department' => ['Revenue by account and department', 'Revenue accounts split by the department dimension, for the period.', ['site', 'from', 'to'], 'accounting.view', 'ledger_analytics'],
        'balance_movement' => ['Account balance movement', 'How each account\'s balance moved between two dates: opening, movement, closing and the change in percent.', ['site', 'from', 'to'], 'accounting.view', 'ledger_analytics'],
        'monthly_trends' => ['Monthly financial trends', 'Revenue, expenses and profit for each of the last twelve months, with the margin and the change on the month before.', ['site', 'to'], 'accounting.view', 'ledger_analytics'],
        'posting_anomalies' => ['Journal posting anomalies', 'Journals that deserve a second look: backdated, posted outside working hours, unusually large, round-sum manual journals, repeated amounts and entries to suspense.', ['site', 'from', 'to'], 'accounting.view', 'ledger_analytics'],
        'unusual_activity' => ['Unusual account activity', 'Accounts whose movement in the period is far from their own monthly norm, and accounts that were quiet and have woken up.', ['site', 'to'], 'accounting.view', 'ledger_analytics'],
    ] + PayablesReportService::TYPES + TaxReportService::TYPES + ArReportService::TYPES + CentreReportService::TYPES + ControlReportService::TYPES + ExpenseReportService::TYPES + GroupReportService::TYPES + StockReconService::TYPES;

    public const DIM_FILTERS = ['company_id' => 'company', 'outlet_id' => 'outlet', 'department_id' => 'department', 'cost_centre_id' => 'cost_centre', 'revenue_centre_id' => 'revenue_centre', 'project_id' => 'project', 'segment_id' => 'segment', 'channel_id' => 'channel'];

    // ------------------------------------------------------------ plumbing

    private function sites(User $u, array $p): ?array
    {
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one) {
            if (! $u->canSeeSite($one)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }

            return [$one];
        }

        return $u->siteIds();
    }

    private function date(array $p, string $key, string $default): string
    {
        $v = (string) ($p[$key] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $default;
    }

    private function range(array $p, string $a = 'from', string $b = 'to'): array
    {
        $from = $this->date($p, $a, now()->subDays(29)->toDateString());
        $to = $this->date($p, $b, now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages([$a => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    private function siteNames(): array
    {
        return Site::pluck('name', 'id')->all();
    }

    private function sales(?array $sites, string $from, string $to)
    {
        return DB::table('sales')->where('sales.status', 'closed')->whereNotNull('sales.business_date')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($sites !== null, fn ($q) => $q->whereIn('sales.site_id', $sites));
    }

    /** The sums every sales report shows, as SQL. */
    private const SUMS = 'count(*) as n, coalesce(sum(sales.guests),0) as guests, coalesce(sum(sales.subtotal_cents),0) as sub, coalesce(sum(sales.discount_cents),0) as disc, coalesce(sum(sales.fee_cents),0) as fee, coalesce(sum(sales.tax_cents),0) as tax, coalesce(sum(sales.total_cents),0) as total, coalesce(sum(sales.refunded_cents),0) as refunded';

    /** @param object $r a row from SUMS */
    private function figures(object $r): array
    {
        $net = (int) $r->total - (int) $r->tax - (int) $r->fee;          // after discount, without tax and service charge
        $n = (int) $r->n;

        return ['receipts' => $n, 'covers' => (int) $r->guests, 'gross' => $net + (int) $r->disc, 'discounts' => (int) $r->disc, 'net' => $net, 'service' => (int) $r->fee, 'tax' => (int) $r->tax, 'total' => (int) $r->total, 'refunds' => (int) $r->refunded,
            'avg' => $n > 0 ? (int) round((int) $r->total / $n) : null, 'disc_pct' => $net + (int) $r->disc > 0 ? round((int) $r->disc / ($net + (int) $r->disc) * 100, 1) : null];
    }

    private function totalRow(array $rows, array $sumKeys, array $label): array
    {
        $t = $label;
        foreach ($sumKeys as $k) {
            $t[$k] = array_sum(array_column($rows, $k));
        }

        return $t;
    }

    public function run(User $u, string $type, array $p = []): array
    {
        if (! isset(self::TYPES[$type])) {
            throw new ApiError('Unknown report.', 'NOT_FOUND', 404);
        }
        if (! $u->allows(self::TYPES[$type][3])) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }

        if (isset(PayablesReportService::TYPES[$type])) {
            return app(PayablesReportService::class)->run($u, $type, $p);
        }

        if (isset(StockReconService::TYPES[$type])) {
            return app(StockReconService::class)->run($u, $type, $p);
        }
        if (isset(GroupReportService::TYPES[$type])) {
            return app(GroupReportService::class)->run($u, $type, $p);
        }
        if (isset(ExpenseReportService::TYPES[$type])) {
            return app(ExpenseReportService::class)->run($u, $type, $p);
        }
        if (isset(ControlReportService::TYPES[$type])) {
            return app(ControlReportService::class)->run($u, $type, $p);
        }
        if (isset(CentreReportService::TYPES[$type])) {
            return app(CentreReportService::class)->run($u, $type, $p);
        }
        if (isset(ArReportService::TYPES[$type])) {
            return app(ArReportService::class)->run($u, $type, $p);
        }
        if (isset(TaxReportService::TYPES[$type])) {
            return app(TaxReportService::class)->run($u, $type, $p);
        }

        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    public function csv(array $res): string
    {
        $f = fopen('php://temp', 'w+');
        fputcsv($f, array_map(fn ($c) => $this->safe($c[0]), array_values($res['columns'])));
        foreach ($res['rows'] as $r) {
            fputcsv($f, array_map(function ($k) use ($r, $res) {
                $v = $r[$k] ?? null;
                $kind = $res['columns'][$k][1];

                return $this->safe($v === null ? '' : ($kind === 'money' ? number_format($v / 100, 2, '.', '') : $v));
            }, array_keys($res['columns'])));
        }
        rewind($f);

        return (string) stream_get_contents($f);
    }

    private function safe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }

    // ------------------------------------------------------------ sales reports

    private function dailySales(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.business_date')->orderBy('sales.business_date')->selectRaw('sales.business_date as d, '.self::SUMS)->get() as $r) {
            $rows[] = ['date' => substr((string) $r->d, 0, 10)] + $this->figures($r);
        }
        $rows && $rows[] = $this->totalRow($rows, ['receipts', 'covers', 'gross', 'discounts', 'net', 'service', 'tax', 'total', 'refunds'], ['date' => 'TOTAL']) + ['avg' => ($n = array_sum(array_column($rows, 'receipts'))) > 0 ? (int) round(array_sum(array_column($rows, 'total')) / $n) : null, 'disc_pct' => null];

        return ['columns' => ['date' => ['Date', 'text'], 'receipts' => ['Receipts', 'qty'], 'covers' => ['Covers', 'qty'], 'gross' => ['Sales before discount', 'money'], 'discounts' => ['Discounts', 'money'], 'net' => ['Net sales', 'money'], 'service' => ['Service charge', 'money'], 'tax' => ['Tax', 'money'],
            'total' => ['Total', 'money'], 'refunds' => ['Refunded', 'money'], 'avg' => ['Average receipt', 'money']], 'rows' => $rows,
            'note' => 'Closed receipts by business date. Net sales are after discount and without tax and service charge; total is what the guest was billed.'];
    }

    private function revenueByBranch(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = $this->siteNames();
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.site_id')->selectRaw('sales.site_id as s, '.self::SUMS)->get() as $r) {
            $rows[] = ['branch' => $names[$r->s] ?? '#'.$r->s] + $this->figures($r);
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);
        $net = array_sum(array_column($rows, 'net'));
        foreach ($rows as &$r) {
            $r['share'] = $net > 0 ? round($r['net'] / $net * 100, 1) : null;
        }
        unset($r);

        return ['columns' => ['branch' => ['Branch', 'text'], 'receipts' => ['Receipts', 'qty'], 'covers' => ['Covers', 'qty'], 'gross' => ['Sales before discount', 'money'], 'discounts' => ['Discounts', 'money'], 'net' => ['Net sales', 'money'], 'tax' => ['Tax', 'money'], 'total' => ['Total', 'money'],
            'avg' => ['Average receipt', 'money'], 'share' => ['Share of net %', 'pct']], 'rows' => $rows, 'note' => 'Closed receipts in the period.'];
    }

    /** Revenue-type accounts on posted journals, grouped by one dimension column. */
    private function revenueBy(User $u, array $p, string $col, string $table, string $none): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = $this->jl($sites)->where('gl_accounts.type', 'revenue')->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->groupBy('journal_lines.'.$col)->selectRaw("journal_lines.$col as k, sum(journal_lines.credit_cents) - sum(journal_lines.debit_cents) as v")->get();
        $names = $table === 'departments' ? DB::table('departments')->pluck('name', 'id') : DB::table('dimensions')->pluck('name', 'id');
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['name' => $r->k ? ($names[$r->k] ?? '#'.$r->k) : $none, 'revenue' => (int) $r->v];
        }
        usort($out, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        $sum = array_sum(array_column($out, 'revenue'));
        foreach ($out as &$o) {
            $o['share'] = $sum != 0 ? round($o['revenue'] / $sum * 100, 1) : null;
        }
        unset($o);
        $out && $out[] = ['name' => 'TOTAL', 'revenue' => $sum, 'share' => 100.0];

        return $out;
    }

    private function revenueByOutlet(User $u, array $p): array
    {
        return ['columns' => ['name' => ['Outlet', 'text'], 'revenue' => ['Revenue', 'money'], 'share' => ['Share %', 'pct']], 'rows' => $this->revenueBy($u, $p, 'outlet_id', 'dimensions', 'No outlet'),
            'note' => 'From revenue accounts on posted journals, by the outlet dimension. Postings made by the system carry the branch\'s outlet; add outlets under Finance → Dimensions.'];
    }

    private function revenueByDepartment(User $u, array $p): array
    {
        return ['columns' => ['name' => ['Department', 'text'], 'revenue' => ['Revenue', 'money'], 'share' => ['Share %', 'pct']], 'rows' => $this->revenueBy($u, $p, 'department_id', 'departments', 'No department'),
            'note' => 'From revenue accounts on posted journals, by the department dimension. Revenue with no department chosen is shown on its own line.'];
    }

    private function revenueByCategory(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $rows = [];
        $q = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($sites !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $sites))->groupBy('sale_lines.category')->selectRaw('sale_lines.category as c, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as v')->get();
        $sum = (int) $q->sum('v');
        foreach ($q as $r) {
            $rows[] = ['category' => $r->c ?: 'Uncategorised', 'units' => round((float) $r->q, 3), 'sales' => (int) $r->v, 'share' => $sum > 0 ? round($r->v / $sum * 100, 1) : null];
        }
        usort($rows, fn ($a, $b) => $b['sales'] <=> $a['sales']);

        return ['columns' => ['category' => ['Category', 'text'], 'units' => ['Units', 'qty'], 'sales' => ['Sales', 'money'], 'share' => ['Share %', 'pct']], 'rows' => $rows, 'note' => 'Line totals as sold (tax included as the till records them) before any receipt-level discount.'];
    }

    private function revenueByPayment(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $q = DB::table('sale_payments')->join('sales', function ($j) {
            $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id');
        })->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)->when($sites !== null, fn ($w) => $w->whereIn('sale_payments.site_id', $sites))
            ->groupBy('sale_payments.method', 'sale_payments.tender_label')->selectRaw('sale_payments.method as m, sale_payments.tender_label as l, count(*) as n, sum(sale_payments.amount_cents) as a, sum(sale_payments.refunded_cents) as r')->get();
        $rows = [];
        foreach ($q as $r) {
            $rows[] = ['method' => ucfirst((string) ($r->m ?: 'other')), 'tender' => (string) $r->l, 'payments' => (int) $r->n, 'taken' => (int) $r->a, 'refunded' => (int) $r->r, 'net' => (int) $r->a - (int) $r->r];
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);
        $sum = array_sum(array_column($rows, 'net'));
        foreach ($rows as &$r) {
            $r['share'] = $sum > 0 ? round($r['net'] / $sum * 100, 1) : null;
        }
        unset($r);
        $rows && $rows[] = ['method' => 'TOTAL', 'tender' => '', 'payments' => array_sum(array_column($rows, 'payments')), 'taken' => array_sum(array_column($rows, 'taken')), 'refunded' => array_sum(array_column($rows, 'refunded')), 'net' => $sum, 'share' => 100.0];

        return ['columns' => ['method' => ['Method', 'text'], 'tender' => ['Tender', 'text'], 'payments' => ['Payments', 'qty'], 'taken' => ['Taken', 'money'], 'refunded' => ['Refunded', 'money'], 'net' => ['Net', 'money'], 'share' => ['Share %', 'pct']], 'rows' => $rows,
            'note' => 'A receipt paid part by card, part by cash and part by mobile money shows on each of those lines.'];
    }

    private function salesByCashier(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $q = $this->sales($sites, $from, $to)->leftJoin('shifts', function ($j) {
            $j->on('shifts.site_id', '=', 'sales.site_id')->on('shifts.pos_shift_id', '=', 'sales.pos_shift_id');
        })->groupBy('shifts.cashier')->selectRaw('shifts.cashier as who, '.self::SUMS)->get();
        $rows = [];
        foreach ($q as $r) {
            $rows[] = ['cashier' => $r->who ?: 'No till shift'] + $this->figures($r);
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);
        $var = DB::table('shifts')->when($sites !== null, fn ($w) => $w->whereIn('site_id', $sites))->whereDate('closed_at', '>=', $from)->whereDate('closed_at', '<=', $to)->whereNotNull('variance_cents')->groupBy('cashier')->selectRaw('cashier, sum(variance_cents) as v')->pluck('v', 'cashier');
        foreach ($rows as &$r) {
            $r['variance'] = isset($var[$r['cashier']]) ? (int) $var[$r['cashier']] : null;
        }
        unset($r);

        return ['columns' => ['cashier' => ['Cashier', 'text'], 'receipts' => ['Receipts', 'qty'], 'net' => ['Net sales', 'money'], 'total' => ['Total', 'money'], 'discounts' => ['Discounts', 'money'], 'refunds' => ['Refunded', 'money'], 'avg' => ['Average receipt', 'money'], 'variance' => ['Cash variance', 'money']], 'rows' => $rows,
            'note' => 'A receipt belongs to the cashier of the till shift it was closed in. Cash variance is counted cash against expected on the shifts that closed in the period.'];
    }

    private function salesByWaiter(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.waiter')->selectRaw('sales.waiter as w, '.self::SUMS)->get() as $r) {
            $rows[] = ['waiter' => $r->w ?: 'Not recorded'] + $this->figures($r);
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);

        return ['columns' => ['waiter' => ['Waiter', 'text'], 'receipts' => ['Receipts', 'qty'], 'covers' => ['Covers', 'qty'], 'net' => ['Net sales', 'money'], 'discounts' => ['Discounts', 'money'], 'disc_pct' => ['Discount %', 'pct'], 'total' => ['Total', 'money'], 'avg' => ['Average receipt', 'money']], 'rows' => $rows, 'note' => 'Closed receipts in the period.'];
    }

    /** Service periods from Settings `service_periods` (name:start-end hours, e.g. "breakfast:5-11,lunch:11-16,dinner:16-23"); anything else is "late". */
    private function periodOf(int $hour): string
    {
        $spec = trim((string) Setting::get('service_periods')) ?: 'breakfast:5-11,lunch:11-16,dinner:16-23';
        foreach (explode(',', $spec) as $part) {
            if (preg_match('/^\s*([A-Za-z ]+):(\d{1,2})-(\d{1,2})\s*$/', $part, $m) && $hour >= (int) $m[2] && $hour < (int) $m[3]) {
                return ucfirst(trim($m[1]));
            }
        }

        return 'Late';
    }

    private function salesByPeriod(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $tz = Site::pluck('timezone', 'id');
        $acc = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->select(['sales.site_id', 'sales.closed_at', 'sales.opened_at', 'sales.total_cents', 'sales.tax_cents', 'sales.fee_cents', 'sales.guests'])->cursor() as $s) {
            $ts = $s->closed_at ?: $s->opened_at;
            $hour = $ts ? (int) \Illuminate\Support\Carbon::parse($ts)->setTimezone($tz[$s->site_id] ?: config('app.timezone'))->format('G') : 0;
            $k = $this->periodOf($hour);
            $a = &$acc[$k];
            $a ??= ['receipts' => 0, 'covers' => 0, 'net' => 0, 'total' => 0];
            $a['receipts']++;
            $a['covers'] += (int) $s->guests;
            $a['net'] += (int) $s->total_cents - (int) $s->tax_cents - (int) $s->fee_cents;
            $a['total'] += (int) $s->total_cents;
            unset($a);
        }
        $sum = array_sum(array_column($acc, 'net'));
        $rows = [];
        foreach ($acc as $k => $a) {
            $rows[] = ['period' => $k] + $a + ['avg' => $a['receipts'] ? (int) round($a['total'] / $a['receipts']) : null, 'share' => $sum > 0 ? round($a['net'] / $sum * 100, 1) : null];
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);

        return ['columns' => ['period' => ['Service period', 'text'], 'receipts' => ['Receipts', 'qty'], 'covers' => ['Covers', 'qty'], 'net' => ['Net sales', 'money'], 'total' => ['Total', 'money'], 'avg' => ['Average receipt', 'money'], 'share' => ['Share of net %', 'pct']], 'rows' => $rows,
            'note' => 'By the hour the receipt closed, in the branch\'s time zone. Hours default to breakfast 05-11, lunch 11-16, dinner 16-23; set Setting "service_periods" (for example brunch:9-12,lunch:12-16) to change them. Other hours count as Late.'];
    }

    private function discounts(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = $this->siteNames();
        $rows = [];
        $q = $this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.site_id', 'sales.waiter')
            ->selectRaw('sales.site_id as s, sales.waiter as w, '.self::SUMS.', sum(case when sales.discount_cents > 0 then 1 else 0 end) as nd, max(sales.discount_cents) as big')->get();
        foreach ($q as $r) {
            if ((int) $r->disc <= 0) {
                continue;
            }
            $f = $this->figures($r);
            $rows[] = ['branch' => $names[$r->s] ?? '#'.$r->s, 'waiter' => $r->w ?: 'Not recorded', 'receipts' => $f['receipts'], 'discounted' => (int) $r->nd, 'disc_share' => $f['receipts'] ? round($r->nd / $f['receipts'] * 100, 1) : null, 'discounts' => $f['discounts'], 'disc_pct' => $f['disc_pct'], 'largest' => (int) $r->big];
        }
        usort($rows, fn ($a, $b) => $b['discounts'] <=> $a['discounts']);

        return ['columns' => ['branch' => ['Branch', 'text'], 'waiter' => ['Waiter', 'text'], 'receipts' => ['Receipts', 'qty'], 'discounted' => ['Receipts discounted', 'qty'], 'disc_share' => ['Receipts discounted %', 'pct'], 'discounts' => ['Discounts', 'money'], 'disc_pct' => ['Discount % of sales', 'pct'], 'largest' => ['Largest discount', 'money']], 'rows' => $rows,
            'note' => 'Receipt-level discounts and promotions as the till recorded them, largest first.'];
    }

    private function voidsRefunds(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = $this->siteNames();
        $rows = [];
        foreach (DB::table('sales')->where('status', 'voided')->whereNotNull('business_date')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))
            ->groupBy('site_id', 'void_reason', 'waiter')->selectRaw('site_id as s, void_reason as r, waiter as w, count(*) as n, sum(total_cents) as t')->get() as $r) {
            $rows[] = ['kind' => 'Void', 'branch' => $names[$r->s] ?? '', 'reason' => $r->r ?: 'No reason', 'waiter' => $r->w ?: 'Not recorded', 'receipts' => (int) $r->n, 'amount' => (int) $r->t];
        }
        foreach ($this->sales($sites, $from, $to)->where('sales.refunded_cents', '>', 0)->groupBy('sales.site_id', 'sales.waiter')->selectRaw('sales.site_id as s, sales.waiter as w, count(*) as n, sum(sales.refunded_cents) as t')->get() as $r) {
            $rows[] = ['kind' => 'Refund', 'branch' => $names[$r->s] ?? '', 'reason' => '', 'waiter' => $r->w ?: 'Not recorded', 'receipts' => (int) $r->n, 'amount' => (int) $r->t];
        }
        usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return ['columns' => ['kind' => ['Kind', 'text'], 'branch' => ['Branch', 'text'], 'reason' => ['Reason', 'text'], 'waiter' => ['Waiter', 'text'], 'receipts' => ['Receipts', 'qty'], 'amount' => ['Amount', 'money']], 'rows' => $rows,
            'note' => 'Voided receipts are those cancelled before payment; refunds are money returned on closed receipts.'];
    }

    private function salesTax(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = $this->siteNames();
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.site_id', 'sales.business_date')->orderBy('sales.business_date')->selectRaw('sales.site_id as s, sales.business_date as d, '.self::SUMS)->get() as $r) {
            $f = $this->figures($r);
            $rows[] = ['branch' => $names[$r->s] ?? '', 'date' => substr((string) $r->d, 0, 10), 'taxable' => $f['net'], 'tax' => $f['tax'], 'rate' => $f['net'] > 0 ? round($f['tax'] / $f['net'] * 100, 2) : null];
        }
        $rows && $rows[] = $this->totalRow($rows, ['taxable', 'tax'], ['branch' => 'TOTAL', 'date' => '']) + ['rate' => ($t = array_sum(array_column($rows, 'taxable'))) > 0 ? round(array_sum(array_column($rows, 'tax')) / $t * 100, 2) : null];

        return ['columns' => ['branch' => ['Branch', 'text'], 'date' => ['Date', 'text'], 'taxable' => ['Sales charged tax', 'money'], 'tax' => ['Tax collected', 'money'], 'rate' => ['Effective rate %', 'pct']], 'rows' => $rows,
            'note' => 'Tax as the till charged it on closed receipts. Taxable sales are net sales (after discount, without service charge). Refunds are not netted off; see the refund report.'];
    }

    private function serviceCharge(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = $this->siteNames();
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.site_id', 'sales.business_date')->orderBy('sales.business_date')->having(DB::raw('sum(sales.fee_cents)'), '>', 0)->selectRaw('sales.site_id as s, sales.business_date as d, '.self::SUMS)->get() as $r) {
            $f = $this->figures($r);
            $rows[] = ['branch' => $names[$r->s] ?? '', 'date' => substr((string) $r->d, 0, 10), 'receipts' => $f['receipts'], 'net' => $f['net'], 'service' => $f['service'], 'pct' => $f['net'] > 0 ? round($f['service'] / $f['net'] * 100, 1) : null];
        }
        $rows && $rows[] = $this->totalRow($rows, ['receipts', 'net', 'service'], ['branch' => 'TOTAL', 'date' => '']) + ['pct' => ($t = array_sum(array_column($rows, 'net'))) > 0 ? round(array_sum(array_column($rows, 'service')) / $t * 100, 1) : null];

        return ['columns' => ['branch' => ['Branch', 'text'], 'date' => ['Date', 'text'], 'receipts' => ['Receipts', 'qty'], 'net' => ['Net sales', 'money'], 'service' => ['Service charge', 'money'], 'pct' => ['% of net sales', 'pct']], 'rows' => $rows, 'note' => 'Days with no service charge are left out.'];
    }

    private function salesReconciliation(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = $this->siteNames();
        $pos = [];
        foreach ($this->sales($sites, $from, $to)->groupBy('sales.site_id', 'sales.business_date')->selectRaw('sales.site_id as s, sales.business_date as d, '.self::SUMS)->get() as $r) {
            $pos[$r->s.'|'.substr((string) $r->d, 0, 10)] = ['total' => (int) $r->total - (int) $r->refunded, 'revenue' => (int) $r->total - (int) $r->refunded - (int) $r->tax - (int) $r->fee + (int) $r->disc];
        }
        $paid = [];
        foreach (DB::table('sale_payments')->join('sales', function ($j) {
            $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id');
        })->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)->when($sites !== null, fn ($w) => $w->whereIn('sales.site_id', $sites))
            ->groupBy('sales.site_id', 'sales.business_date')->selectRaw('sales.site_id as s, sales.business_date as d, sum(sale_payments.amount_cents - sale_payments.refunded_cents) as v')->get() as $r) {
            $paid[$r->s.'|'.substr((string) $r->d, 0, 10)] = (int) $r->v;
        }
        $led = [];
        foreach ($this->jl($sites)->whereIn('journal_entries.source_type', ['sales_day', 'shift_sales'])->where('gl_accounts.type', 'revenue')->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->groupBy('journal_lines.site_id', 'journal_entries.entry_date')->selectRaw('journal_lines.site_id as s, journal_entries.entry_date as d, sum(journal_lines.credit_cents) - sum(journal_lines.debit_cents) as v')->get() as $r) {
            $led[$r->s.'|'.substr((string) $r->d, 0, 10)] = (int) $r->v;
        }
        $rows = [];
        $keys = array_unique(array_merge(array_keys($pos), array_keys($led)));
        sort($keys);
        foreach ($keys as $k) {
            [$s, $d] = explode('|', $k);
            $t = $pos[$k]['total'] ?? 0;
            $pd = $paid[$k] ?? 0;
            $rev = $pos[$k]['revenue'] ?? 0;
            $l = $led[$k] ?? 0;
            $rows[] = ['branch' => $names[(int) $s] ?? '', 'date' => $d, 'billed' => $t, 'paid' => $pd, 'pay_diff' => $t - $pd, 'revenue' => $rev, 'ledger' => $l, 'led_diff' => $rev - $l,
                'status' => $t === $pd && $rev === $l ? 'Agrees' : ($l === 0 ? 'Not posted' : ($t !== $pd ? 'Payments differ' : 'Ledger differs'))];
        }

        return ['columns' => ['branch' => ['Branch', 'text'], 'date' => ['Date', 'text'], 'billed' => ['Billed (after refunds)', 'money'], 'paid' => ['Paid', 'money'], 'pay_diff' => ['Billed less paid', 'money'], 'revenue' => ['Revenue on receipts', 'money'], 'ledger' => ['Revenue in the ledger', 'money'], 'led_diff' => ['Receipts less ledger', 'money'], 'status' => ['Status', 'text']], 'rows' => $rows,
            'note' => 'Revenue is billed less tax and service charge, before discount, which is how the ledger books it (discounts have their own account). Till-shift sales are posted when the shift is accepted, so a day can show "Not posted" until then, or move to the day the shift closed.'];
    }

    // ------------------------------------------------------------ sales analytics

    private function monthly(?array $sites, string $from, string $to): array
    {
        $out = [];
        foreach ($this->sales($sites, $from, $to)->groupByRaw('substr(sales.business_date, 1, 7)')->orderByRaw('substr(sales.business_date, 1, 7)')->selectRaw('substr(sales.business_date, 1, 7) as m, '.self::SUMS)->get() as $r) {
            $out[$r->m] = $this->figures($r);
        }

        return $out;
    }

    private function revenueGrowth(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $from = \Illuminate\Support\Carbon::parse($to)->startOfMonth()->subMonths(23)->toDateString();
        $m = $this->monthly($this->sites($u, $p), $from, $to);
        $rows = [];
        $prev = null;
        foreach ($m as $k => $f) {
            $yoy = $m[\Illuminate\Support\Carbon::createFromFormat('Y-m', $k)->subYear()->format('Y-m')]['net'] ?? null;
            $rows[] = ['month' => $k, 'receipts' => $f['receipts'], 'net' => $f['net'], 'mom' => $prev ? round(($f['net'] - $prev) / $prev * 100, 1) : null, 'yoy' => $yoy ? round(($f['net'] - $yoy) / $yoy * 100, 1) : null];
            $prev = $f['net'] ?: null;
        }

        return ['columns' => ['month' => ['Month', 'text'], 'receipts' => ['Receipts', 'qty'], 'net' => ['Net sales', 'money'], 'mom' => ['Change on previous month %', 'pct'], 'yoy' => ['Change on a year earlier %', 'pct']], 'rows' => $rows, 'note' => 'The last 24 months up to the chosen date. The current month is part-way through.'];
    }

    private function avgTransaction(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = $this->siteNames();
        $rows = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupByRaw('substr(sales.business_date, 1, 7), sales.site_id')->orderByRaw('substr(sales.business_date, 1, 7)')->selectRaw('substr(sales.business_date, 1, 7) as m, sales.site_id as s, '.self::SUMS)->get() as $r) {
            $f = $this->figures($r);
            $rows[] = ['month' => $r->m, 'branch' => $names[$r->s] ?? '', 'receipts' => $f['receipts'], 'covers' => $f['covers'], 'total' => $f['total'], 'avg' => $f['avg'], 'per_cover' => $f['covers'] > 0 ? (int) round($f['total'] / $f['covers']) : null];
        }

        return ['columns' => ['month' => ['Month', 'text'], 'branch' => ['Branch', 'text'], 'receipts' => ['Receipts', 'qty'], 'covers' => ['Covers', 'qty'], 'total' => ['Total billed', 'money'], 'avg' => ['Average receipt', 'money'], 'per_cover' => ['Per cover', 'money']], 'rows' => $rows, 'note' => 'Average receipt = total billed / receipts.'];
    }

    private function revenuePerCustomer(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = $this->siteNames();
        $days = max(1, \Illuminate\Support\Carbon::parse($from)->diffInDays($to) + 1);
        $seats = [];
        if (Schema::hasTable('venue_tables') && Schema::hasTable('venues') && Schema::hasColumn('venues', 'site_id')) {
            $seats = DB::table('venue_tables')->join('venues', 'venues.id', '=', 'venue_tables.venue_id')->where('venue_tables.is_active', true)->groupBy('venues.site_id')->selectRaw('venues.site_id as s, sum(venue_tables.seats) as n')->pluck('n', 's')->all();
        }
        $rows = [];
        foreach ($this->sales($sites, $from, $to)->groupBy('sales.site_id')->selectRaw('sales.site_id as s, '.self::SUMS)->get() as $r) {
            $f = $this->figures($r);
            $n = (int) ($seats[$r->s] ?? 0);
            $rows[] = ['branch' => $names[$r->s] ?? '', 'covers' => $f['covers'], 'net' => $f['net'], 'per_cover' => $f['covers'] > 0 ? (int) round($f['net'] / $f['covers']) : null, 'seats' => $n ?: null, 'per_seat_day' => $n > 0 ? (int) round($f['net'] / $n / $days) : null,
                'covers_per_seat' => $n > 0 ? round($f['covers'] / $n / $days, 2) : null];
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);

        return ['columns' => ['branch' => ['Branch', 'text'], 'covers' => ['Covers', 'qty'], 'net' => ['Net sales', 'money'], 'per_cover' => ['Net sales per cover', 'money'], 'seats' => ['Seats on the floor plan', 'qty'], 'per_seat_day' => ['Net sales per seat per day', 'money'], 'covers_per_seat' => ['Covers per seat per day', 'qty']], 'rows' => $rows,
            'note' => 'Covers are the guests recorded on receipts; receipts with no guest count are not in the per-cover figure\'s denominator, so make sure the till asks for covers. Seats come from the active tables on each branch\'s floor plan and are blank where none are drawn.'];
    }

    private function weekdayWeekend(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $acc = [];
        foreach ($this->sales($this->sites($u, $p), $from, $to)->groupBy('sales.business_date')->selectRaw('sales.business_date as d, '.self::SUMS)->get() as $r) {
            $dt = \Illuminate\Support\Carbon::parse($r->d);
            $f = $this->figures($r);
            foreach ([$dt->format('N').' '.$dt->format('l'), $dt->isWeekend() ? '~ Weekend' : '~ Weekday'] as $k) {
                $a = &$acc[$k];
                $a ??= ['days' => 0, 'receipts' => 0, 'net' => 0, 'total' => 0];
                $a['days']++;
                $a['receipts'] += $f['receipts'];
                $a['net'] += $f['net'];
                $a['total'] += $f['total'];
                unset($a);
            }
        }
        ksort($acc);
        $rows = [];
        foreach ($acc as $k => $a) {
            $rows[] = ['day' => ltrim(preg_replace('/^\d /', '', $k), '~ '), 'days' => $a['days'], 'receipts' => $a['receipts'], 'net' => $a['net'], 'per_day' => $a['days'] ? (int) round($a['net'] / $a['days']) : null, 'avg' => $a['receipts'] ? (int) round($a['total'] / $a['receipts']) : null];
        }

        return ['columns' => ['day' => ['Day', 'text'], 'days' => ['Trading days', 'qty'], 'receipts' => ['Receipts', 'qty'], 'net' => ['Net sales', 'money'], 'per_day' => ['Net sales per day', 'money'], 'avg' => ['Average receipt', 'money']], 'rows' => $rows, 'note' => 'Weekends are Saturday and Sunday. Trading days are days with at least one closed receipt.'];
    }

    private function fnbCost(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $costing = app(RecipeCostingService::class);
        $lines = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($sites !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $sites))->groupBy('sale_lines.category', 'sale_lines.sku', 'sale_lines.size')
            ->selectRaw('sale_lines.category as cat, sale_lines.sku as sku, sale_lines.size as size, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as rev')->get();
        $names = ['food_sales' => 'Food', 'beverage_sales' => 'Beverages (soft)', 'alcohol_sales' => 'Alcohol', 'other_sales' => 'Other'];
        $cache = [];
        $acc = [];
        foreach ($lines as $l) {
            $g = ShiftPostingService::revenueKey($l->cat);
            $a = &$acc[$g];
            $a ??= ['sales' => 0, 'cost' => 0.0, 'uncosted' => 0];
            $a['sales'] += (int) $l->rev;
            $key = mb_strtolower((string) $l->sku).'|'.$l->size;
            $unit = $l->sku ? ($cache[$key] ??= (function () use ($costing, $l) {
                $s = $costing->sheet((string) $l->sku, ($l->size ?? '') === '' ? null : $l->size);

                return $s && $s['total_cents'] !== null ? (float) $s['total_cents'] : false;
            })()) : false;
            $unit === false ? $a['uncosted'] += (int) $l->rev : $a['cost'] += $unit * (float) $l->q;
            unset($a);
        }
        $rows = [];
        $tot = ['sales' => 0, 'cost' => 0, 'uncosted' => 0];
        foreach ($names as $k => $label) {
            if (! isset($acc[$k])) {
                continue;
            }
            $a = $acc[$k];
            $costed = $a['sales'] - $a['uncosted'];
            $rows[] = ['group' => $label, 'sales' => $a['sales'], 'cost' => (int) round($a['cost']), 'cost_pct' => $costed > 0 ? round($a['cost'] / $costed * 100, 1) : null, 'margin' => (int) round($costed - $a['cost']), 'uncosted' => $a['uncosted']];
            $tot['sales'] += $a['sales'];
            $tot['cost'] += (int) round($a['cost']);
            $tot['uncosted'] += $a['uncosted'];
        }
        $costedAll = $tot['sales'] - $tot['uncosted'];
        $rows[] = ['group' => 'All sales', 'sales' => $tot['sales'], 'cost' => $tot['cost'], 'cost_pct' => $costedAll > 0 ? round($tot['cost'] / $costedAll * 100, 1) : null, 'margin' => $costedAll - $tot['cost'], 'uncosted' => $tot['uncosted']];
        // what the books actually carry as cost of sales for the same dates (stock that left, at cost)
        $booked = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('gl_accounts.class', 'cogs')->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites))->selectRaw('coalesce(sum(journal_lines.debit_cents - journal_lines.credit_cents),0) v')->value('v');
        $rows[] = ['group' => 'Cost of sales in the books', 'sales' => null, 'cost' => $booked, 'cost_pct' => $tot['sales'] > 0 ? round($booked / $tot['sales'] * 100, 1) : null, 'margin' => null, 'uncosted' => null];

        return ['columns' => ['group' => ['Group', 'text'], 'sales' => ['Sales', 'money'], 'cost' => ['Cost', 'money'], 'cost_pct' => ['Cost %', 'pct'], 'margin' => ['Margin', 'money'], 'uncosted' => ['Sales with no recipe cost', 'money']], 'rows' => $rows,
            'note' => 'Food and drink are told apart by the menu category, as for revenue in the books. Cost is the recipe cost of what was sold today; the last line is the cost of sales posted to the books from stock that left, so the two show how far recipes and real stock use are apart.'];
    }

    private function channelProfitability(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $costing = app(RecipeCostingService::class);
        $lines = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($sites !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $sites))->groupBy('sales.order_type', 'sale_lines.sku', 'sale_lines.size')
            ->selectRaw('sales.order_type as ch, sale_lines.sku as sku, sale_lines.size as size, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as rev')->get();
        $cache = [];
        $acc = [];
        foreach ($lines as $l) {
            $a = &$acc[$l->ch ?: 'Not recorded'];
            $a ??= ['units' => 0.0, 'sales' => 0, 'cost' => 0.0, 'uncosted' => 0];
            $a['units'] += (float) $l->q;
            $a['sales'] += (int) $l->rev;
            $key = mb_strtolower((string) $l->sku).'|'.$l->size;
            $unit = $l->sku ? ($cache[$key] ??= (function () use ($costing, $l) {
                $s = $costing->sheet((string) $l->sku, ($l->size ?? '') === '' ? null : $l->size);

                return $s && $s['total_cents'] !== null ? (float) $s['total_cents'] : false;
            })()) : false;
            if ($unit === false) {
                $a['uncosted'] += (int) $l->rev;
            } else {
                $a['cost'] += $unit * (float) $l->q;
            }
            unset($a);
        }
        $rows = [];
        foreach ($acc as $ch => $a) {
            $costed = $a['sales'] - $a['uncosted'];
            $margin = $costed - $a['cost'];
            $rows[] = ['channel' => ucwords(str_replace('_', ' ', (string) $ch)), 'units' => round($a['units'], 3), 'sales' => $a['sales'], 'cost' => (int) round($a['cost']), 'margin' => (int) round($margin), 'margin_pct' => $costed > 0 ? round($margin / $costed * 100, 1) : null, 'uncosted' => $a['uncosted']];
        }
        usort($rows, fn ($a, $b) => $b['margin'] <=> $a['margin']);

        return ['columns' => ['channel' => ['Channel', 'text'], 'units' => ['Units', 'qty'], 'sales' => ['Sales', 'money'], 'cost' => ['Recipe cost', 'money'], 'margin' => ['Margin', 'money'], 'margin_pct' => ['Margin %', 'pct'], 'uncosted' => ['Sales with no recipe cost', 'money']], 'rows' => $rows,
            'note' => 'Channel is the order type on the receipt. Cost is today\'s recipe cost (ingredients, packaging and overhead) of what was sold, so margin is before labour, rent and delivery commissions. Sales of items without a complete recipe are shown apart and left out of the margin.'];
    }

    private function discountDependency(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        $q = $this->sales($this->sites($u, $p), $from, $to)->groupByRaw('substr(sales.business_date, 1, 7)')->orderByRaw('substr(sales.business_date, 1, 7)')
            ->selectRaw('substr(sales.business_date, 1, 7) as m, '.self::SUMS.', sum(case when sales.discount_cents > 0 then 1 else 0 end) as nd, sum(case when sales.discount_cents > 0 then sales.total_cents else 0 end) as td')->get();
        foreach ($q as $r) {
            $f = $this->figures($r);
            $nd = (int) $r->nd;
            $full = $f['receipts'] - $nd;
            $avgD = $nd > 0 ? (int) round($r->td / $nd) : null;
            $avgF = $full > 0 ? (int) round(((int) $r->total - (int) $r->td) / $full) : null;
            $rows[] = ['month' => $r->m, 'receipts' => $f['receipts'], 'discounted' => $nd, 'disc_share' => $f['receipts'] ? round($nd / $f['receipts'] * 100, 1) : null, 'discounts' => $f['discounts'], 'disc_pct' => $f['disc_pct'], 'avg_disc' => $avgD, 'avg_full' => $avgF,
                'reading' => ($f['receipts'] && $nd / $f['receipts'] > 0.3) || ($f['disc_pct'] ?? 0) > 10 ? 'High dependency' : (($f['disc_pct'] ?? 0) > 5 ? 'Watch' : 'Low')];
        }

        return ['columns' => ['month' => ['Month', 'text'], 'receipts' => ['Receipts', 'qty'], 'discounted' => ['Discounted', 'qty'], 'disc_share' => ['Receipts discounted %', 'pct'], 'discounts' => ['Discounts', 'money'], 'disc_pct' => ['Discounts % of sales', 'pct'], 'avg_disc' => ['Average discounted receipt', 'money'], 'avg_full' => ['Average full-price receipt', 'money'], 'reading' => ['Reading', 'text']], 'rows' => $rows,
            'note' => 'High dependency: more than 30% of receipts discounted, or discounts above 10% of sales; watch: above 5%. If the discounted receipt is not bigger than a full-price one, the discount is not buying extra spend.'];
    }

    private function revenueLeakage(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = $this->siteNames();
        $rows = [];
        $add = function (string $kind, object $r, int $amount, string $detail) use (&$rows, $names) {
            $rows[] = ['kind' => $kind, 'branch' => $names[$r->site_id] ?? '', 'date' => substr((string) ($r->business_date ?? $r->d ?? ''), 0, 10), 'ref' => (string) ($r->ref ?? ''), 'who' => (string) ($r->waiter ?? $r->who ?? ''), 'amount' => $amount, 'detail' => $detail];
        };
        foreach ($this->sales($sites, $from, $to)->whereRaw('sales.paid_cents < sales.total_cents - sales.refunded_cents')->orderByDesc('sales.total_cents')->limit(200)->get(['sales.site_id', 'sales.business_date', 'sales.pos_order_id as ref', 'sales.waiter', 'sales.total_cents', 'sales.paid_cents', 'sales.refunded_cents']) as $r) {
            $add('Closed but not fully paid', $r, (int) $r->total_cents - (int) $r->refunded_cents - (int) $r->paid_cents, 'Billed '.number_format($r->total_cents / 100, 2).', paid '.number_format($r->paid_cents / 100, 2));
        }
        foreach ($this->sales($sites, $from, $to)->whereRaw('sales.discount_cents > 0 and sales.discount_cents * 100 >= (sales.total_cents + sales.discount_cents) * 30')->orderByDesc('sales.discount_cents')->limit(200)->get(['sales.site_id', 'sales.business_date', 'sales.pos_order_id as ref', 'sales.waiter', 'sales.discount_cents', 'sales.total_cents']) as $r) {
            $add('Discount of 30% or more', $r, (int) $r->discount_cents, round($r->discount_cents / ($r->total_cents + $r->discount_cents) * 100).'% of the receipt');
        }
        foreach (DB::table('sales')->where('status', 'voided')->whereNotNull('business_date')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->orderByDesc('total_cents')->limit(100)->get(['site_id', 'business_date', 'pos_order_id as ref', 'waiter', 'total_cents', 'void_reason']) as $r) {
            $add('Voided receipt', $r, (int) $r->total_cents, (string) ($r->void_reason ?: 'No reason given'));
        }
        foreach ($this->sales($sites, $from, $to)->where('sales.refunded_cents', '>', 0)->orderByDesc('sales.refunded_cents')->limit(100)->get(['sales.site_id', 'sales.business_date', 'sales.pos_order_id as ref', 'sales.waiter', 'sales.refunded_cents', 'sales.total_cents']) as $r) {
            $add('Refund', $r, (int) $r->refunded_cents, round($r->refunded_cents / max(1, $r->total_cents) * 100).'% of the receipt');
        }
        foreach (DB::table('shifts')->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->whereDate('closed_at', '>=', $from)->whereDate('closed_at', '<=', $to)->where('variance_cents', '<', 0)->orderBy('variance_cents')->limit(100)->get(['site_id', 'closed_at as d', 'pos_shift_id as ref', 'cashier as who', 'variance_cents']) as $r) {
            $add('Till short of cash', $r, -(int) $r->variance_cents, 'Shift #'.$r->ref);
        }
        foreach (DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('sale_lines.site_id', $sites))
            ->where('sale_lines.total_cents', '<=', 0)->where('sale_lines.qty', '>', 0)->limit(100)->get(['sales.site_id', 'sales.business_date', 'sales.pos_order_id as ref', 'sales.waiter', 'sale_lines.name', 'sale_lines.qty']) as $r) {
            $add('Item sold at nothing', $r, 0, $r->name.' x'.($r->qty + 0));
        }
        usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return ['columns' => ['kind' => ['What', 'text'], 'branch' => ['Branch', 'text'], 'date' => ['Date', 'text'], 'ref' => ['Receipt / shift', 'text'], 'who' => ['Waiter / cashier', 'text'], 'amount' => ['Amount', 'money'], 'detail' => ['Detail', 'text']], 'rows' => $rows,
            'note' => 'Each line is a lead to check, not proof of loss: complimentary items and approved offers will show here too. Up to 200 receipts per kind, largest first.'];
    }

    // ------------------------------------------------------------ ledger plumbing

    /** Posted journal lines joined to their entry and account, limited to the user's sites. */
    private function jl(?array $sites, array $p = [])
    {
        $q = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.status', 'posted')->when($sites !== null, fn ($w) => $w->whereIn('journal_lines.site_id', $sites));
        foreach (array_keys(self::DIM_FILTERS) as $col) {
            if (isset($p[$col]) && $p[$col] !== '' && ctype_digit((string) $p[$col])) {
                $q->where('journal_lines.'.$col, (int) $p[$col]);
            }
        }

        return $q;
    }

    private function signed(object $a): int
    {
        return (int) $a->d - (int) $a->c;
    }

    private function nat(string $type, int $debitMinusCredit): int
    {
        return in_array($type, ['asset', 'expense'], true) ? $debitMinusCredit : -$debitMinusCredit;
    }

    // ------------------------------------------------------------ ledger reports

    private function generalLedger(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $acc = GlAccount::orderBy('code')->get();
        $q = $this->jl($sites, $p)->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')
            ->selectRaw('journal_lines.gl_account_id as a, sum(case when journal_entries.entry_date < ? then journal_lines.debit_cents - journal_lines.credit_cents else 0 end) as open, sum(case when journal_entries.entry_date >= ? then journal_lines.debit_cents else 0 end) as d, sum(case when journal_entries.entry_date >= ? then journal_lines.credit_cents else 0 end) as c', [$from, $from, $from])->get()->keyBy('a');
        $rows = [];
        foreach ($acc as $a) {
            $r = $q[$a->id] ?? null;
            if (! $r || ((int) $r->open === 0 && (int) $r->d === 0 && (int) $r->c === 0)) {
                continue;
            }
            $rows[] = ['code' => $a->code, 'account' => $a->name, 'type' => ucfirst($a->type), 'open' => (int) $r->open, 'debit' => (int) $r->d, 'credit' => (int) $r->c, 'close' => (int) $r->open + (int) $r->d - (int) $r->c];
        }
        $rows && $rows[] = $this->totalRow($rows, ['open', 'debit', 'credit', 'close'], ['code' => '', 'account' => 'TOTAL', 'type' => '']);

        return ['columns' => ['code' => ['Code', 'text'], 'account' => ['Account', 'text'], 'type' => ['Type', 'text'], 'open' => ['Opening (Dr+ / Cr-)', 'money'], 'debit' => ['Debits', 'money'], 'credit' => ['Credits', 'money'], 'close' => ['Closing (Dr+ / Cr-)', 'money']], 'rows' => $rows,
            'note' => 'Posted journals only. Balances are debit minus credit, so a credit balance is negative. The total of the closing column is zero when the books balance (before any dimension filter).'];
    }

    private function accountActivity(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $a = isset($p['account']) && $p['account'] !== '' ? GlAccount::find((int) $p['account']) : null;
        $cols = ['date' => ['Date', 'text'], 'number' => ['Journal', 'text'], 'description' => ['Description', 'text'], 'dims' => ['Dimensions', 'text'], 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money'], 'balance' => ['Balance', 'money']];
        if (! $a) {
            return ['columns' => $cols, 'rows' => [], 'note' => 'Choose an account.'];
        }
        $open = (int) $this->jl($sites, $p)->where('journal_lines.gl_account_id', $a->id)->whereDate('journal_entries.entry_date', '<', $from)->sum(DB::raw('journal_lines.debit_cents - journal_lines.credit_cents'));
        $names = DB::table('dimensions')->pluck('name', 'id');
        $dept = DB::table('departments')->pluck('name', 'id');
        $run = $this->nat($a->type, $open);
        $rows = [['date' => $from, 'number' => '', 'description' => 'Opening balance', 'dims' => '', 'debit' => null, 'credit' => null, 'balance' => $run]];
        foreach ($this->jl($sites, $p)->where('journal_lines.gl_account_id', $a->id)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->orderBy('journal_entries.entry_date')->orderBy('journal_entries.id')
            ->get(['journal_entries.entry_date as d', 'journal_entries.number as n', 'journal_entries.description as desc', 'journal_lines.*']) as $l) {
            $dims = [];
            foreach (JournalLine::DIMENSIONS as $col => $label) {
                if (! empty($l->$col)) {
                    $dims[] = $label.': '.($col === 'department_id' ? ($dept[$l->$col] ?? $l->$col) : ($col === 'category' || str_ends_with($col, 'supplier_id') || $col === 'employee_id' ? $l->$col : ($names[$l->$col] ?? $l->$col)));
                }
            }
            $run += $this->nat($a->type, (int) $l->debit_cents - (int) $l->credit_cents);
            $rows[] = ['date' => substr((string) $l->d, 0, 10), 'number' => $l->n, 'description' => $l->desc, 'dims' => implode('; ', $dims), 'debit' => (int) $l->debit_cents ?: null, 'credit' => (int) $l->credit_cents ?: null, 'balance' => $run];
        }

        return ['columns' => $cols, 'rows' => $rows, 'note' => $a->code.' '.$a->name.'. The balance is in the account\'s normal direction ('.($a->isDebitNormal() ? 'debit' : 'credit').').'];
    }

    private function journalRegister(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $mine = $u->siteIds();
        $sites = $this->sites($u, $p);
        $names = DB::table('users')->pluck('name', 'id');
        $q = \App\Models\JournalEntry::query()->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)->orderByDesc('entry_date')->orderByDesc('id')->limit(1000);
        if ($sites !== null) {
            $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('journal_lines')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')->whereIn('journal_lines.site_id', $sites))
                ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('journal_lines')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')->where(fn ($w) => $w->whereNull('journal_lines.site_id')->orWhereNotIn('journal_lines.site_id', $mine ?? $sites)));
        }
        $state = (string) ($p['state'] ?? '');
        if (in_array($state, ['draft', 'pending', 'approved', 'posted', 'rejected'], true)) {
            $q->where('status', $state);
        }
        $entries = $q->get();
        $tot = DB::table('journal_lines')->whereIn('journal_entry_id', $entries->pluck('id'))->groupBy('journal_entry_id')->selectRaw('journal_entry_id as i, sum(debit_cents) as d')->pluck('d', 'i');
        $reversed = \App\Models\JournalEntry::whereIn('reverses_id', $entries->pluck('id'))->pluck('number', 'reverses_id');
        $rows = [];
        foreach ($entries as $e) {
            if ($state === 'reversed' && ! isset($reversed[$e->id])) {
                continue;
            }
            $rows[] = ['number' => $e->number, 'date' => $e->entry_date->toDateString(), 'description' => $e->description, 'state' => isset($reversed[$e->id]) && $e->status === 'posted' ? 'Reversed (by '.$reversed[$e->id].')' : ($e->reverses_id ? 'Reversal' : \App\Models\JournalEntry::STATES[$e->status] ?? $e->status),
                'source' => $e->source_type ?: 'Manual', 'prepared' => $names[$e->prepared_by] ?? '', 'approved' => $names[$e->approved_by ?? $e->decided_by] ?? '', 'posted' => $names[$e->posted_by] ?? '', 'amount' => (int) ($tot[$e->id] ?? 0)];
        }

        return ['columns' => ['number' => ['Journal', 'text'], 'date' => ['Date', 'date'], 'description' => ['Description', 'text'], 'state' => ['State', 'text'], 'source' => ['Source', 'text'], 'prepared' => ['Prepared by', 'text'], 'approved' => ['Approved by', 'text'], 'posted' => ['Posted by', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows,
            'note' => 'Up to 1,000 journals, newest first. System postings have no preparer. A reversed journal stays in the books; its reversal cancels it.'];
    }

    private function journalAudit(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $users = DB::table('users')->pluck('name', 'id');
        $rows = [];
        foreach (\App\Models\AuditEntry::where(fn ($q) => $q->where('action', 'like', 'journal.%')->orWhere('action', 'like', 'period.%')->orWhere('action', 'like', 'dimension.%')->orWhere('action', 'like', 'ledger.%'))
            ->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->orderByDesc('id')->limit(1000)->get() as $a) {
            $num = $a->after_json['number'] ?? $a->before_json['number'] ?? ($a->entity_type === 'journal_entry' ? \App\Models\JournalEntry::whereKey($a->entity_id)->value('number') : null);
            $rows[] = ['at' => (string) $a->created_at, 'who' => $users[$a->actor_user_id] ?? 'System', 'action' => $a->action, 'journal' => (string) ($num ?? ''), 'reason' => (string) $a->reason, 'ip' => (string) $a->ip_address];
        }

        return ['columns' => ['at' => ['When', 'text'], 'who' => ['Who', 'text'], 'action' => ['Action', 'text'], 'journal' => ['Journal', 'text'], 'reason' => ['Reason', 'text'], 'ip' => ['From', 'text']], 'rows' => $rows, 'note' => 'From the audit log, newest first (up to 1,000).'];
    }

    private function balanceSummary(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $sites = $this->sites($u, $p);
        $bal = $this->jl($sites, $p)->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')->selectRaw('journal_lines.gl_account_id as a, sum(journal_lines.debit_cents) as d, sum(journal_lines.credit_cents) as c')->get()->keyBy('a');
        $rows = [];
        foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity', 'revenue' => 'Revenue', 'expense' => 'Expenses'] as $type => $label) {
            $sub = 0;
            foreach (GlAccount::where('type', $type)->orderBy('code')->get() as $a) {
                if (! isset($bal[$a->id])) {
                    continue;
                }
                $v = $this->nat($type, $this->signed($bal[$a->id]));
                if ($v === 0) {
                    continue;
                }
                $sub += $v;
                $rows[] = ['type' => $label, 'code' => $a->code, 'account' => $a->name, 'balance' => $v];
            }
            $sub !== 0 && $rows[] = ['type' => $label, 'code' => '', 'account' => 'Total '.strtolower($label), 'balance' => $sub];
        }

        return ['columns' => ['type' => ['Type', 'text'], 'code' => ['Code', 'text'], 'account' => ['Account', 'text'], 'balance' => ['Balance', 'money']], 'rows' => $rows, 'note' => 'As at '.$to.', in each account\'s normal direction. Revenue and expenses are cumulative since the books began (not closed to equity).'];
    }

    private function suspense(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $sites = $this->sites($u, $p);
        $ids = GlAccount::where('system_key', 'suspense')->orWhere('class', 'suspense')->pluck('id');
        $rows = [];
        $bal = 0;
        foreach ($this->jl($sites)->whereIn('journal_lines.gl_account_id', $ids)->whereDate('journal_entries.entry_date', '<=', $to)->orderBy('journal_entries.entry_date')->orderBy('journal_entries.id')
            ->get(['journal_entries.entry_date as d', 'journal_entries.number as n', 'journal_entries.description as desc', 'journal_lines.debit_cents', 'journal_lines.credit_cents', 'gl_accounts.name as acct']) as $l) {
            $bal += (int) $l->debit_cents - (int) $l->credit_cents;
            $rows[] = ['date' => substr((string) $l->d, 0, 10), 'age' => (int) \Illuminate\Support\Carbon::parse($l->d)->diffInDays(now()), 'number' => $l->n, 'account' => $l->acct, 'description' => $l->desc, 'debit' => (int) $l->debit_cents ?: null, 'credit' => (int) $l->credit_cents ?: null, 'balance' => $bal];
        }

        return ['columns' => ['date' => ['Date', 'text'], 'age' => ['Days old', 'qty'], 'number' => ['Journal', 'text'], 'account' => ['Account', 'text'], 'description' => ['Description', 'text'], 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money'], 'balance' => ['Running balance', 'money']], 'rows' => $rows,
            'note' => 'Every posting on the suspense accounts. The balance should be zero once everything has been classified.'];
    }

    private function unpostedJournals(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $names = DB::table('users')->pluck('name', 'id');
        $rows = [];
        foreach (\App\Models\JournalEntry::whereIn('status', ['draft', 'pending', 'approved'])->orderBy('entry_date')->limit(1000)->get() as $e) {
            $s = DB::table('journal_lines')->where('journal_entry_id', $e->id);
            if ($sites !== null && (clone $s)->where(fn ($w) => $w->whereNull('site_id')->orWhereNotIn('site_id', $sites))->exists()) {
                continue;
            }
            $since = $e->submitted_at ?? $e->created_at;
            $rows[] = ['number' => $e->number, 'date' => $e->entry_date->toDateString(), 'description' => $e->description, 'state' => \App\Models\JournalEntry::STATES[$e->status], 'prepared' => $names[$e->prepared_by] ?? '', 'waiting' => (int) \Illuminate\Support\Carbon::parse($since)->diffInDays(now()), 'amount' => (int) (clone $s)->sum('debit_cents')];
        }

        return ['columns' => ['number' => ['Journal', 'text'], 'date' => ['Date', 'date'], 'description' => ['Description', 'text'], 'state' => ['State', 'text'], 'prepared' => ['Prepared by', 'text'], 'waiting' => ['Days waiting', 'qty'], 'amount' => ['Amount', 'money']], 'rows' => $rows,
            'note' => 'None of these count in the books yet, and they stop the month from being closed.'];
    }

    /** Income and expense account movements for a period. @return array<int, int> account id => debit - credit */
    private function movement(?array $sites, string $from, string $to, array $types = ['revenue', 'expense']): array
    {
        return $this->jl($sites)->whereIn('gl_accounts.type', $types)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')
            ->selectRaw('journal_lines.gl_account_id as a, sum(journal_lines.debit_cents - journal_lines.credit_cents) as v')->pluck('v', 'a')->map(fn ($v) => (int) $v)->all();
    }

    private function periodComparison(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $len = \Illuminate\Support\Carbon::parse($from)->diffInDays($to);
        $defTo = \Illuminate\Support\Carbon::parse($from)->subDay()->toDateString();
        $defFrom = \Illuminate\Support\Carbon::parse($defTo)->subDays($len)->toDateString();
        $from2 = $this->date($p, 'from2', $defFrom);
        $to2 = $this->date($p, 'to2', $defTo);
        if ($from2 > $to2) {
            throw ValidationException::withMessages(['from2' => 'The start date of the comparison period is after its end date.']);
        }
        $sites = $this->sites($u, $p);
        $a = $this->movement($sites, $from, $to);
        $b = $this->movement($sites, $from2, $to2);
        $rows = [];
        foreach (GlAccount::whereIn('type', ['revenue', 'expense'])->orderBy('type', 'desc')->orderBy('code')->get() as $acc) {
            $x = $this->nat($acc->type, $a[$acc->id] ?? 0);
            $y = $this->nat($acc->type, $b[$acc->id] ?? 0);
            if ($x === 0 && $y === 0) {
                continue;
            }
            $rows[] = ['type' => ucfirst($acc->type), 'code' => $acc->code, 'account' => $acc->name, 'now' => $x, 'before' => $y, 'change' => $x - $y, 'pct' => $y != 0 ? round(($x - $y) / abs($y) * 100, 1) : null];
        }

        return ['columns' => ['type' => ['Type', 'text'], 'code' => ['Code', 'text'], 'account' => ['Account', 'text'], 'now' => ['This period', 'money'], 'before' => ['Comparison period', 'money'], 'change' => ['Change', 'money'], 'pct' => ['Change %', 'pct']], 'rows' => $rows,
            'note' => 'This period is '.$from.' to '.$to.'; the comparison period is '.$from2.' to '.$to2.' (the same length just before, unless you choose another).'];
    }

    private function accountReconciliation(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $sites = $u->siteIds();
        $rows = [];
        foreach (\App\Models\FinancialAccount::when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->orderBy('name')->get() as $fa) {
            if (! $fa->gl_account_id) {
                $rows[] = ['account' => $fa->name, 'gl' => null, 'own' => $fa->balanceCents(), 'diff' => null, 'status' => 'Not linked to a ledger account'];

                continue;
            }
            $gl = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')->where('journal_lines.gl_account_id', $fa->gl_account_id)
                ->whereDate('journal_entries.entry_date', '<=', $to)->sum(DB::raw('journal_lines.debit_cents - journal_lines.credit_cents'));
            $own = (int) \App\Models\AccountEntry::where('financial_account_id', $fa->id)->whereDate('created_at', '<=', $to)->sum('amount_cents');
            $rows[] = ['account' => $fa->name, 'gl' => $gl, 'own' => $own, 'diff' => $gl - $own, 'status' => $gl === $own ? 'Agrees' : 'Differs'];
        }

        return ['columns' => ['account' => ['Bank / cash account', 'text'], 'gl' => ['Ledger balance', 'money'], 'own' => ['Account record', 'money'], 'diff' => ['Difference', 'money'], 'status' => ['Status', 'text']], 'rows' => $rows,
            'note' => 'A difference usually means movements not yet posted to the ledger (Accounting → Post to ledger) or a posting in a different month. Matching the account to the bank statement is done under Finance → Bank.'];
    }

    // ------------------------------------------------------------ ledger analytics

    private function expensesByBranch(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = $this->siteNames();
        $q = $this->jl($sites)->whereIn('gl_accounts.type', ['expense'])->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->groupBy('journal_lines.gl_account_id', 'journal_lines.site_id')->selectRaw('journal_lines.gl_account_id as a, journal_lines.site_id as s, sum(journal_lines.debit_cents - journal_lines.credit_cents) as v')->get();
        $acc = GlAccount::whereIn('id', $q->pluck('a'))->get()->keyBy('id');
        $rows = [];
        foreach ($q as $r) {
            if ((int) $r->v === 0) {
                continue;
            }
            $rows[] = ['code' => $acc[$r->a]->code, 'account' => $acc[$r->a]->name, 'branch' => $r->s ? ($names[$r->s] ?? '#'.$r->s) : 'Head office', 'amount' => (int) $r->v];
        }
        usort($rows, fn ($a, $b) => [$a['code'], $a['branch']] <=> [$b['code'], $b['branch']]);
        $rows && $rows[] = ['code' => '', 'account' => 'TOTAL', 'branch' => '', 'amount' => array_sum(array_column($rows, 'amount'))];

        return ['columns' => ['code' => ['Code', 'text'], 'account' => ['Expense account', 'text'], 'branch' => ['Branch', 'text'], 'amount' => ['Amount', 'money']], 'rows' => $rows, 'note' => 'Expense accounts on posted journals; head-office postings have no branch.'];
    }

    private function revenueByAccountDepartment(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $dept = DB::table('departments')->pluck('name', 'id');
        $q = $this->jl($sites)->where('gl_accounts.type', 'revenue')->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->groupBy('journal_lines.gl_account_id', 'journal_lines.department_id')->selectRaw('journal_lines.gl_account_id as a, journal_lines.department_id as d, sum(journal_lines.credit_cents - journal_lines.debit_cents) as v')->get();
        $acc = GlAccount::whereIn('id', $q->pluck('a'))->get()->keyBy('id');
        $rows = [];
        foreach ($q as $r) {
            $rows[] = ['code' => $acc[$r->a]->code, 'account' => $acc[$r->a]->name, 'department' => $r->d ? ($dept[$r->d] ?? '#'.$r->d) : 'No department', 'amount' => (int) $r->v];
        }
        usort($rows, fn ($a, $b) => [$a['code'], $a['department']] <=> [$b['code'], $b['department']]);
        $rows && $rows[] = ['code' => '', 'account' => 'TOTAL', 'department' => '', 'amount' => array_sum(array_column($rows, 'amount'))];

        return ['columns' => ['code' => ['Code', 'text'], 'account' => ['Revenue account', 'text'], 'department' => ['Department', 'text'], 'amount' => ['Revenue', 'money']], 'rows' => $rows, 'note' => 'Posted revenue by the department dimension. System sales postings carry no department unless you assign one with a posting rule or a manual journal.'];
    }

    private function balanceMovement(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $q = $this->jl($sites)->whereDate('journal_entries.entry_date', '<=', $to)->groupBy('journal_lines.gl_account_id')
            ->selectRaw('journal_lines.gl_account_id as a, sum(case when journal_entries.entry_date < ? then journal_lines.debit_cents - journal_lines.credit_cents else 0 end) as o, sum(journal_lines.debit_cents - journal_lines.credit_cents) as c', [$from])->get()->keyBy('a');
        $rows = [];
        foreach (GlAccount::orderBy('code')->get() as $a) {
            $r = $q[$a->id] ?? null;
            if (! $r) {
                continue;
            }
            $o = $this->nat($a->type, (int) $r->o);
            $c = $this->nat($a->type, (int) $r->c);
            if ($o === 0 && $c === 0) {
                continue;
            }
            $rows[] = ['code' => $a->code, 'account' => $a->name, 'open' => $o, 'move' => $c - $o, 'close' => $c, 'pct' => $o != 0 ? round(($c - $o) / abs($o) * 100, 1) : null];
        }
        usort($rows, fn ($a, $b) => abs($b['move']) <=> abs($a['move']));

        return ['columns' => ['code' => ['Code', 'text'], 'account' => ['Account', 'text'], 'open' => ['Opening', 'money'], 'move' => ['Movement', 'money'], 'close' => ['Closing', 'money'], 'pct' => ['Change %', 'pct']], 'rows' => $rows, 'note' => 'In each account\'s normal direction, biggest movement first.'];
    }

    private function monthlyTrends(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $from = \Illuminate\Support\Carbon::parse($to)->startOfMonth()->subMonths(11)->toDateString();
        $sites = $this->sites($u, $p);
        $q = $this->jl($sites)->whereIn('gl_accounts.type', ['revenue', 'expense'])->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->groupByRaw('substr(journal_entries.entry_date, 1, 7), gl_accounts.type')
            ->selectRaw('substr(journal_entries.entry_date, 1, 7) as m, gl_accounts.type as t, sum(journal_lines.debit_cents - journal_lines.credit_cents) as v')->get();
        $by = [];
        foreach ($q as $r) {
            $by[$r->m][$r->t] = (int) $r->v;
        }
        ksort($by);
        $rows = [];
        $prev = null;
        foreach ($by as $m => $x) {
            $rev = -($x['revenue'] ?? 0);
            $exp = $x['expense'] ?? 0;
            $profit = $rev - $exp;
            $rows[] = ['month' => $m, 'revenue' => $rev, 'expenses' => $exp, 'profit' => $profit, 'margin' => $rev != 0 ? round($profit / $rev * 100, 1) : null, 'rev_change' => $prev ? round(($rev - $prev) / abs($prev) * 100, 1) : null];
            $prev = $rev ?: null;
        }

        return ['columns' => ['month' => ['Month', 'text'], 'revenue' => ['Revenue', 'money'], 'expenses' => ['Expenses (incl. cost of sales)', 'money'], 'profit' => ['Profit', 'money'], 'margin' => ['Margin %', 'pct'], 'rev_change' => ['Revenue change %', 'pct']], 'rows' => $rows, 'note' => 'Posted journals for the twelve months up to the chosen date.'];
    }

    private function postingAnomalies(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $names = DB::table('users')->pluck('name', 'id');
        $ents = \App\Models\JournalEntry::where('status', 'posted')->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)->orderBy('id')->limit(5000)->get();
        $tot = DB::table('journal_lines')->whereIn('journal_entry_id', $ents->pluck('id'))->groupBy('journal_entry_id')->selectRaw('journal_entry_id as i, sum(debit_cents) as d')->pluck('d', 'i');
        $susp = DB::table('journal_lines')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')->whereIn('journal_lines.journal_entry_id', $ents->pluck('id'))->where(fn ($w) => $w->where('gl_accounts.system_key', 'suspense')->orWhere('gl_accounts.class', 'suspense'))->pluck('journal_lines.journal_entry_id')->flip();
        $scope = $sites === null ? null : DB::table('journal_lines')->whereIn('journal_entry_id', $ents->pluck('id'))->whereIn('site_id', $sites)->pluck('journal_entry_id')->flip();
        $vals = collect($tot->all())->filter(fn ($v) => $v > 0)->values();
        $mean = $vals->avg() ?: 0;
        $sd = $vals->count() > 1 ? sqrt($vals->map(fn ($v) => ($v - $mean) ** 2)->sum() / ($vals->count() - 1)) : 0;
        $seen = [];
        $rows = [];
        $flag = function ($e, string $why, string $sev) use (&$rows, $tot, $names) {
            $rows[] = ['number' => $e->number, 'date' => $e->entry_date->toDateString(), 'description' => $e->description, 'who' => $names[$e->prepared_by] ?? 'System', 'amount' => (int) ($tot[$e->id] ?? 0), 'flag' => $why, 'severity' => $sev];
        };
        foreach ($ents as $e) {
            if ($scope !== null && ! isset($scope[$e->id])) {
                continue;
            }
            $amt = (int) ($tot[$e->id] ?? 0);
            $manual = $e->source_type === null;
            $created = \Illuminate\Support\Carbon::parse($e->created_at);
            if ($created->toDateString() > $e->entry_date->toDateString() && $e->entry_date->diffInDays($created) > 7 && $manual) {
                $flag($e, 'Backdated '.$e->entry_date->diffInDays($created).' days', 'Medium');
            }
            if ($manual && ($created->hour < 5 || $created->hour >= 23 || $created->isWeekend())) {
                $flag($e, 'Manual journal entered outside working hours ('.$created->format('D H:i').')', 'Low');
            }
            if ($sd > 0 && $amt > $mean + 3 * $sd) {
                $flag($e, 'Unusually large: more than 3 standard deviations above the average journal', 'High');
            }
            if ($manual && $amt >= 100000 && $amt % 100000 === 0) {
                $flag($e, 'Round-sum manual journal', 'Low');
            }
            if ($manual) {
                $k = $amt.'|'.$e->entry_date->toDateString();
                if (isset($seen[$k]) && $amt > 0) {
                    $flag($e, 'Same amount and day as '.$seen[$k], 'Medium');
                } else {
                    $seen[$k] = $e->number;
                }
            }
            if (isset($susp[$e->id])) {
                $flag($e, 'Posted to a suspense account', 'Medium');
            }
            if ($e->reverses_id && $e->created_at && \App\Models\JournalEntry::whereKey($e->reverses_id)->whereDate('created_at', $created->toDateString())->exists() && $manual) {
                $flag($e, 'Reversed the same day it was posted', 'Low');
            }
        }
        $order = ['High' => 0, 'Medium' => 1, 'Low' => 2];
        usort($rows, fn ($a, $b) => [$order[$a['severity']], $b['amount']] <=> [$order[$b['severity']], $a['amount']]);

        return ['columns' => ['severity' => ['Severity', 'text'], 'number' => ['Journal', 'text'], 'date' => ['Date', 'date'], 'description' => ['Description', 'text'], 'who' => ['Prepared by', 'text'], 'amount' => ['Amount', 'money'], 'flag' => ['Why it was flagged', 'text']], 'rows' => $rows,
            'note' => 'Flags are leads, not findings: month-end accruals and year-end adjustments are often large or round on purpose. Up to 5,000 posted journals are looked at.'];
    }

    private function unusualActivity(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $month = \Illuminate\Support\Carbon::parse($to)->format('Y-m');
        $from = \Illuminate\Support\Carbon::parse($to)->startOfMonth()->subMonths(6)->toDateString();
        $sites = $this->sites($u, $p);
        $q = $this->jl($sites)->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)->groupByRaw('journal_lines.gl_account_id, substr(journal_entries.entry_date, 1, 7)')
            ->selectRaw('journal_lines.gl_account_id as a, substr(journal_entries.entry_date, 1, 7) as m, sum(journal_lines.debit_cents + journal_lines.credit_cents) as v')->get()->groupBy('a');
        $acc = GlAccount::whereIn('id', $q->keys())->get()->keyBy('id');
        $rows = [];
        foreach ($q as $id => $g) {
            $cur = (int) ($g->firstWhere('m', $month)->v ?? 0);
            $hist = $g->where('m', '<', $month)->pluck('v')->map(fn ($v) => (int) $v)->all();
            $n = count($hist);
            $mean = $n ? array_sum($hist) / $n : 0;
            $sd = $n > 1 ? sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $hist)) / ($n - 1)) : 0;
            $a = $acc[$id];
            if ($n === 0 && $cur > 0) {
                $rows[] = ['code' => $a->code, 'account' => $a->name, 'current' => $cur, 'normal' => null, 'dev' => null, 'flag' => 'No activity in the previous months'];
            } elseif ($n >= 2 && $sd > 0 && abs($cur - $mean) > 2 * $sd) {
                $rows[] = ['code' => $a->code, 'account' => $a->name, 'current' => $cur, 'normal' => (int) round($mean), 'dev' => round(($cur - $mean) / $sd, 1), 'flag' => $cur > $mean ? 'Well above its norm' : 'Well below its norm'];
            }
        }
        usort($rows, fn ($a, $b) => abs($b['dev'] ?? 99) <=> abs($a['dev'] ?? 99));

        return ['columns' => ['code' => ['Code', 'text'], 'account' => ['Account', 'text'], 'current' => ['This month\'s activity', 'money'], 'normal' => ['Monthly average before', 'money'], 'dev' => ['Standard deviations away', 'qty'], 'flag' => ['Flag', 'text']], 'rows' => $rows,
            'note' => 'Activity is debits plus credits in the month of the chosen date against the six months before it. A part-way month will often look low.'];
    }
}
