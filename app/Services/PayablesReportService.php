<?php

namespace App\Services;

use App\Models\CorporateAccount;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounts payable (supplier invoices) and accounts receivable (corporate credit accounts) reports and analytics. Delegated to by FinanceReportService, so they
 * share its screen and CSV. A supplier invoice counts as owed once it is approved, and stops when a payment batch marks it paid. Money is in cents.
 */
class PayablesReportService
{
    public const TYPES = [
        'ap_ageing' => ['Accounts payable ageing', 'What is owed to suppliers, by how late it is against the due date: not yet due, 1-30, 31-60, 61-90 and over 90 days.', ['site', 'to'], 'finance.view', 'payables'],
        'supplier_balances' => ['Supplier balances', 'For each supplier: invoices waiting for approval, approved and unpaid, disputed, and what has been paid.', ['site'], 'finance.view', 'payables'],
        'outstanding_invoices' => ['Outstanding invoices', 'Every supplier invoice not yet paid, with its due date, days late, status and the number of matching exceptions.', ['site'], 'finance.view', 'payables'],
        'upcoming_payments' => ['Upcoming payments', 'Approved invoices that fall due in the next days (and anything already late), soonest first, with the running total to find.', ['site', 'days'], 'finance.view', 'payables'],
        'supplier_payment_history' => ['Supplier payment history', 'Invoices paid in the period: when they were due, when they were paid, how many days early or late, and the payment batch.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'purchase_price_variance' => ['Purchase price variance', 'Invoice line prices against the price agreed on the order, per item: the variance per unit and in money on the quantity invoiced.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'invoice_discrepancy' => ['Invoice discrepancy report', 'Invoices whose matching found a problem against the order or the goods received (quantity invoiced above what arrived, price, total), with the finding in words.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'duplicate_invoices' => ['Duplicate invoice report', 'Invoices that look like the same bill entered twice: the same number written differently, or the same supplier and amount close together in time.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'supplier_spend' => ['Supplier spend analysis', 'What was invoiced by each supplier, its share of the total, the average invoice and how often it was paid on time.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'supplier_performance' => ['Supplier performance report', 'Per supplier: how much of what was ordered arrived, how often invoices matched cleanly, price accuracy and disputes.', ['site', 'from', 'to'], 'finance.view', 'payables'],
        'spend_by_category' => ['Spend by category', 'Purchases by stock group, from what was received in the period.', ['site', 'from', 'to'], 'finance.view', 'payables_analytics'],
        'price_inflation' => ['Supplier price inflation', 'Average price paid per item this period against the period before it, with the change in percent and what it cost on the quantity bought.', ['site', 'from', 'to'], 'finance.view', 'payables_analytics'],
        'payment_trends' => ['Payment trends', 'Month by month: invoices received, paid, the average days from invoice to payment and the share paid on or before the due date.', ['site', 'to'], 'finance.view', 'payables_analytics'],
        'supplier_concentration' => ['Supplier concentration risk', 'Each supplier\'s share of spend with the running total, and a concentration index; suppliers above the threshold are flagged.', ['site', 'from', 'to'], 'finance.view', 'payables_analytics'],
        'early_discount' => ['Early payment discount opportunities', 'For unpaid approved invoices, what an early-payment discount would save and the annual return of paying early, on the discount terms in Settings.', ['site'], 'finance.view', 'payables_analytics'],
        'procurement_savings' => ['Procurement savings', 'Where prices paid in the period fell below the price before it (savings) and where they rose (cost increases), per item, with the net.', ['site', 'from', 'to'], 'finance.view', 'payables_analytics'],
        'ar_ageing' => ['Accounts receivable ageing', 'What customer credit accounts owe, by how late it is against their terms. Payments and credits settle the oldest charges first.', ['to'], 'finance.view', 'receivables'],
        'customer_balances' => ['Customer account balances', 'Each credit account: balance, limit, holds, available credit, how much of the limit is used and when it last paid.', ['to'], 'finance.view', 'receivables'],
        'credit_limit_review' => ['Credit limit review', 'Accounts at 80% of their limit or over it, on hold, or owing money more than 90 days late.', ['to'], 'finance.view', 'receivables'],
        'ar_collections' => ['Collections report', 'Per account in the period: charged, paid, credited, and the share of charges collected.', ['from', 'to'], 'finance.view', 'receivables'],
        'bad_debt_provision' => ['Bad debt provision', 'The provision to hold against receivables: each ageing bucket multiplied by its provision rate, per account and in total.', ['to'], 'finance.view', 'receivables'],
    ];

    public const GROUPS = ['payables' => 'Accounts payable reports', 'payables_analytics' => 'Procurement analytics', 'receivables' => 'Accounts receivable and customer credit'];

    private const BUCKETS = ['current' => 'Not yet due', 'd1_30' => '1-30 days', 'd31_60' => '31-60 days', 'd61_90' => '61-90 days', 'd90_plus' => 'Over 90 days'];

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

    private function range(array $p): array
    {
        $from = $this->date($p, 'from', now()->subDays(89)->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    public function run(User $u, string $type, array $p): array
    {
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    /** Supplier invoices the user may see. */
    private function inv(?array $sites)
    {
        return DB::table('supplier_invoices as i')->join('suppliers as s', 's.id', '=', 'i.supplier_id')->when($sites !== null, fn ($q) => $q->whereIn('i.site_id', $sites));
    }

    private function bucket(int $lateDays): string
    {
        return $lateDays <= 0 ? 'current' : ($lateDays <= 30 ? 'd1_30' : ($lateDays <= 60 ? 'd31_60' : ($lateDays <= 90 ? 'd61_90' : 'd90_plus')));
    }

    private function late(string $due, string $asOf): int
    {
        return (int) Carbon::parse($due)->diffInDays(Carbon::parse($asOf), false);
    }

    private function pct(float|int $part, float|int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    // ------------------------------------------------------------ payables

    private function apAgeing(User $u, array $p): array
    {
        $asOf = $this->date($p, 'to', now()->toDateString());
        $by = [];
        foreach ($this->inv($this->sites($u, $p))->where('i.status', 'approved')->whereDate('i.invoice_date', '<=', $asOf)->get(['s.name as sup', 'i.due_date', 'i.stated_total_cents as amt']) as $i) {
            $b = &$by[$i->sup];
            $b ??= array_fill_keys(array_keys(self::BUCKETS), 0);
            $b[$this->bucket($this->late(substr((string) $i->due_date, 0, 10), $asOf))] += (int) $i->amt;
            unset($b);
        }
        ksort($by);
        $rows = [];
        foreach ($by as $sup => $b) {
            $rows[] = ['supplier' => $sup] + $b + ['total' => array_sum($b)];
        }
        if ($rows) {
            $t = ['supplier' => 'TOTAL'];
            foreach (array_merge(array_keys(self::BUCKETS), ['total']) as $k) {
                $t[$k] = array_sum(array_column($rows, $k));
            }
            $t['over_pct'] = null;
            $rows[] = $t;
        }
        foreach ($rows as &$r) {
            $r['late_pct'] = $this->pct($r['total'] - $r['current'], $r['total']);
        }
        unset($r);

        return ['columns' => ['supplier' => ['Supplier', 'text']] + array_map(fn ($l) => [$l, 'money'], self::BUCKETS) + ['total' => ['Total owed', 'money'], 'late_pct' => ['Overdue %', 'pct']], 'rows' => $rows,
            'note' => 'Approved invoices not yet paid, as at '.$asOf.', aged from the due date. Invoices still waiting for approval are not yet a liability and are on the Supplier balances report.'];
    }

    private function supplierBalances(User $u, array $p): array
    {
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->groupBy('s.id', 's.name', 's.payment_terms_days')->orderBy('s.name')
            ->selectRaw("s.name as sup, s.payment_terms_days as terms, sum(case when i.status = 'entered' then i.stated_total_cents else 0 end) as entered, sum(case when i.status = 'approved' then i.stated_total_cents else 0 end) as approved,
                sum(case when i.status = 'disputed' then i.stated_total_cents else 0 end) as disputed, sum(case when i.status = 'paid' then i.stated_total_cents else 0 end) as paid, sum(case when i.status = 'approved' and i.due_date < ? then i.stated_total_cents else 0 end) as overdue", [now()->toDateString()])->get() as $r) {
            if ((int) $r->entered + (int) $r->approved + (int) $r->disputed + (int) $r->paid === 0) {
                continue;
            }
            $rows[] = ['supplier' => $r->sup, 'terms' => (int) $r->terms, 'entered' => (int) $r->entered, 'approved' => (int) $r->approved, 'overdue' => (int) $r->overdue, 'disputed' => (int) $r->disputed, 'owed' => (int) $r->approved + (int) $r->disputed, 'paid' => (int) $r->paid];
        }
        usort($rows, fn ($a, $b) => $b['owed'] <=> $a['owed']);
        $rows && $rows[] = ['supplier' => 'TOTAL', 'terms' => null] + array_combine($k = ['entered', 'approved', 'overdue', 'disputed', 'owed', 'paid'], array_map(fn ($c) => array_sum(array_column($rows, $c)), $k));

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'terms' => ['Terms (days)', 'qty'], 'entered' => ['Awaiting approval', 'money'], 'approved' => ['Approved, unpaid', 'money'], 'overdue' => ['Of which overdue', 'money'], 'disputed' => ['Disputed', 'money'], 'owed' => ['Owed (approved + disputed)', 'money'], 'paid' => ['Paid to date', 'money']], 'rows' => $rows,
            'note' => 'From supplier invoices. Disputed invoices are held back from payment but are shown as owed until they are settled or voided.'];
    }

    private function outstandingInvoices(User $u, array $p): array
    {
        $today = now()->toDateString();
        $names = Site::pluck('name', 'id');
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->whereIn('i.status', ['entered', 'approved', 'disputed'])->orderBy('i.due_date')->limit(1000)->get(['s.name as sup', 'i.site_id', 'i.invoice_no', 'i.invoice_date', 'i.due_date', 'i.stated_total_cents as amt', 'i.status', 'i.exceptions']) as $i) {
            $due = substr((string) $i->due_date, 0, 10);
            $rows[] = ['supplier' => $i->sup, 'branch' => $names[$i->site_id] ?? '', 'invoice' => $i->invoice_no, 'date' => substr((string) $i->invoice_date, 0, 10), 'due' => $due, 'late' => max(0, $this->late($due, $today)), 'amount' => (int) $i->amt, 'status' => ucfirst($i->status), 'exceptions' => count(json_decode((string) $i->exceptions, true) ?: [])];
        }

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'branch' => ['Branch', 'text'], 'invoice' => ['Invoice', 'text'], 'date' => ['Invoice date', 'date'], 'due' => ['Due', 'date'], 'late' => ['Days late', 'qty'], 'amount' => ['Amount', 'money'], 'status' => ['Status', 'text'], 'exceptions' => ['Matching exceptions', 'qty']], 'rows' => $rows, 'note' => 'Oldest due first; up to 1,000 invoices.'];
    }

    private function upcomingPayments(User $u, array $p): array
    {
        $days = max(1, min(180, (int) ($p['days'] ?? 14)));
        $today = now()->toDateString();
        $limit = now()->addDays($days)->toDateString();
        $rows = [];
        $run = 0;
        foreach ($this->inv($this->sites($u, $p))->where('i.status', 'approved')->whereDate('i.due_date', '<=', $limit)->orderBy('i.due_date')->get(['s.name as sup', 'i.invoice_no', 'i.due_date', 'i.stated_total_cents as amt', 'i.payment_batch_id']) as $i) {
            $due = substr((string) $i->due_date, 0, 10);
            $run += (int) $i->amt;
            $rows[] = ['due' => $due, 'when' => $due < $today ? 'Overdue' : ($due === $today ? 'Today' : 'In '.$this->late($today, $due).' days'), 'supplier' => $i->sup, 'invoice' => $i->invoice_no, 'amount' => (int) $i->amt, 'running' => $run, 'batch' => $i->payment_batch_id ? 'In a payment batch' : 'Not scheduled'];
        }

        return ['columns' => ['due' => ['Due', 'date'], 'when' => ['When', 'text'], 'supplier' => ['Supplier', 'text'], 'invoice' => ['Invoice', 'text'], 'amount' => ['Amount', 'money'], 'running' => ['Running total', 'money'], 'batch' => ['Scheduled', 'text']], 'rows' => $rows,
            'note' => 'Approved invoices due within '.$days.' days, and anything already overdue. Change the window with the "Days ahead" filter.'];
    }

    private function supplierPaymentHistory(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->join('payment_batches as b', 'b.id', '=', 'i.payment_batch_id')->where('i.status', 'paid')->whereDate('b.paid_at', '>=', $from)->whereDate('b.paid_at', '<=', $to)->orderBy('b.paid_at')
            ->get(['s.name as sup', 'i.invoice_no', 'i.due_date', 'i.stated_total_cents as amt', 'b.paid_at', 'b.number', 'b.payment_reference as ref']) as $i) {
            $due = substr((string) $i->due_date, 0, 10);
            $paid = substr((string) $i->paid_at, 0, 10);
            $rows[] = ['paid' => $paid, 'supplier' => $i->sup, 'invoice' => $i->invoice_no, 'due' => $due, 'days' => $this->late($due, $paid), 'amount' => (int) $i->amt, 'batch' => (string) $i->number, 'ref' => (string) $i->ref];
        }
        $rows && $rows[] = ['paid' => '', 'supplier' => 'TOTAL', 'invoice' => '', 'due' => '', 'days' => null, 'amount' => array_sum(array_column($rows, 'amount')), 'batch' => '', 'ref' => ''];

        return ['columns' => ['paid' => ['Paid on', 'text'], 'supplier' => ['Supplier', 'text'], 'invoice' => ['Invoice', 'text'], 'due' => ['Was due', 'text'], 'days' => ['Days late (negative = early)', 'qty'], 'amount' => ['Amount', 'money'], 'batch' => ['Batch', 'text'], 'ref' => ['Reference', 'text']], 'rows' => $rows,
            'note' => 'Invoices in a payment batch that was marked paid in the period.'];
    }

    private function purchasePriceVariance(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->join('supplier_invoice_lines as l', 'l.supplier_invoice_id', '=', 'i.id')->join('purchase_order_lines as pl', 'pl.id', '=', 'l.purchase_order_line_id')->join('stock_items as it', 'it.id', '=', 'pl.stock_item_id')
            ->whereIn('i.status', ['entered', 'approved', 'paid', 'disputed'])->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->groupBy('s.name', 'it.code', 'it.name', 'it.unit')
            ->selectRaw('s.name as sup, it.code as code, it.name as item, it.unit as unit, sum(l.qty) as q, sum(l.qty * l.unit_cost_cents) as paid, sum(l.qty * pl.unit_cost_cents) as agreed')->get() as $r) {
            $q = (float) $r->q;
            $var = (float) $r->paid - (float) $r->agreed;
            $rows[] = ['supplier' => $r->sup, 'code' => $r->code, 'item' => $r->item, 'unit' => $r->unit, 'qty' => round($q, 3), 'agreed' => $q > 0 ? round($r->agreed / $q, 2) : null, 'invoiced' => $q > 0 ? round($r->paid / $q, 2) : null, 'var_unit' => $q > 0 ? round($var / $q, 2) : null, 'var_pct' => $this->pct($var, (float) $r->agreed), 'var_value' => (int) round($var)];
        }
        usort($rows, fn ($a, $b) => abs($b['var_value']) <=> abs($a['var_value']));
        $rows && $rows[] = ['supplier' => 'TOTAL', 'code' => '', 'item' => '', 'unit' => '', 'qty' => null, 'agreed' => null, 'invoiced' => null, 'var_unit' => null, 'var_pct' => null, 'var_value' => array_sum(array_column($rows, 'var_value'))];

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['Qty invoiced', 'qty'], 'agreed' => ['Agreed price', 'money'], 'invoiced' => ['Invoiced price', 'money'], 'var_unit' => ['Variance per unit', 'money'], 'var_pct' => ['Variance %', 'pct'], 'var_value' => ['Variance value', 'money']], 'rows' => $rows,
            'note' => 'A positive variance means the supplier charged more than the order said. Prices are per unit, as on the order.'];
    }

    private function invoiceDiscrepancy(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->whereNotNull('i.exceptions')->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->orderByDesc('i.invoice_date')->limit(500)
            ->get(['s.name as sup', 'i.invoice_no', 'i.invoice_date', 'i.stated_total_cents as amt', 'i.status', 'i.status_reason', 'i.exceptions']) as $i) {
            foreach (json_decode((string) $i->exceptions, true) ?: [] as $ex) {
                $rows[] = ['date' => substr((string) $i->invoice_date, 0, 10), 'supplier' => $i->sup, 'invoice' => $i->invoice_no, 'amount' => (int) $i->amt, 'status' => ucfirst($i->status), 'finding' => (string) $ex, 'resolution' => (string) $i->status_reason];
            }
        }

        return ['columns' => ['date' => ['Invoice date', 'date'], 'supplier' => ['Supplier', 'text'], 'invoice' => ['Invoice', 'text'], 'amount' => ['Amount', 'money'], 'status' => ['Status', 'text'], 'finding' => ['Finding', 'text'], 'resolution' => ['Reason given', 'text']], 'rows' => $rows,
            'note' => 'Findings come from matching each invoice against the order and the goods received when it was entered: for example 100 kg invoiced where 90 kg arrived is flagged before approval, and approval then needs a reason.'];
    }

    private function duplicateInvoices(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $inv = $this->inv($this->sites($u, $p))->where('i.status', '!=', 'void')->whereDate('i.invoice_date', '>=', Carbon::parse($from)->subDays(14)->toDateString())->whereDate('i.invoice_date', '<=', $to)->orderBy('i.supplier_id')->orderBy('i.invoice_date')
            ->get(['i.id', 'i.supplier_id', 's.name as sup', 'i.invoice_no', 'i.invoice_date', 'i.stated_total_cents as amt', 'i.status']);
        $rows = [];
        $norm = fn ($n) => ltrim(preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $n)), '0');
        foreach ($inv->groupBy('supplier_id') as $g) {
            $g = $g->values();
            for ($a = 0; $a < $g->count(); $a++) {
                for ($b = $a + 1; $b < $g->count(); $b++) {
                    $x = $g[$a];
                    $y = $g[$b];
                    $sameNo = $norm($x->invoice_no) !== '' && $norm($x->invoice_no) === $norm($y->invoice_no);
                    $sameAmt = (int) $x->amt === (int) $y->amt && Carbon::parse($x->invoice_date)->diffInDays($y->invoice_date) <= 14;
                    if (! $sameNo && ! $sameAmt) {
                        continue;
                    }
                    if (substr((string) $y->invoice_date, 0, 10) < $from && substr((string) $x->invoice_date, 0, 10) < $from) {
                        continue;
                    }
                    $rows[] = ['supplier' => $x->sup, 'first' => $x->invoice_no, 'first_date' => substr((string) $x->invoice_date, 0, 10), 'second' => $y->invoice_no, 'second_date' => substr((string) $y->invoice_date, 0, 10), 'amount' => (int) $y->amt,
                        'why' => $sameNo ? 'Same invoice number written differently' : 'Same amount within 14 days', 'status' => ucfirst($x->status).' / '.ucfirst($y->status)];
                }
            }
        }
        usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'first' => ['Invoice', 'text'], 'first_date' => ['Date', 'text'], 'second' => ['Looks like', 'text'], 'second_date' => ['Date', 'text'], 'amount' => ['Amount', 'money'], 'why' => ['Why', 'text'], 'status' => ['Status', 'text']], 'rows' => $rows,
            'note' => 'An exact repeat of a supplier\'s invoice number is refused at entry; this finds the ones that slip through (PO-0123 against po 123, or a re-sent bill with a new number). Check each before paying.'];
    }

    private function supplierSpend(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->leftJoin('payment_batches as b', 'b.id', '=', 'i.payment_batch_id')->whereIn('i.status', ['approved', 'paid', 'entered', 'disputed'])->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->groupBy('s.id', 's.name')
            ->selectRaw("s.name as sup, count(*) as n, sum(i.stated_total_cents) as amt, sum(case when i.status = 'paid' then 1 else 0 end) as paid_n, sum(case when i.status = 'paid' and date(b.paid_at) <= i.due_date then 1 else 0 end) as on_time")->get() as $r) {
            $rows[] = ['supplier' => $r->sup, 'invoices' => (int) $r->n, 'spend' => (int) $r->amt, 'avg' => (int) round($r->amt / max(1, $r->n)), 'on_time' => $this->pct((int) $r->on_time, (int) $r->paid_n)];
        }
        usort($rows, fn ($a, $b) => $b['spend'] <=> $a['spend']);
        $sum = array_sum(array_column($rows, 'spend'));
        foreach ($rows as &$r) {
            $r['share'] = $this->pct($r['spend'], $sum);
        }
        unset($r);

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'invoices' => ['Invoices', 'qty'], 'spend' => ['Spend', 'money'], 'share' => ['Share %', 'pct'], 'avg' => ['Average invoice', 'money'], 'on_time' => ['Paid on time %', 'pct']], 'rows' => $rows, 'note' => 'Invoices dated in the period, excluding voided ones.'];
    }

    private function supplierPerformance(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sites = $this->sites($u, $p);
        $fill = DB::table('purchase_orders as po')->join('purchase_order_lines as l', 'l.purchase_order_id', '=', 'po.id')->whereDate('po.created_at', '>=', $from)->whereDate('po.created_at', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('po.site_id', $sites))
            ->whereNotIn('po.status', ['draft', 'cancelled'])->groupBy('po.supplier_id')->selectRaw('po.supplier_id as s, sum(l.qty) as ordered, sum(l.received_qty) as received, count(distinct po.id) as pos')->get()->keyBy('s');
        $ppv = $this->inv($sites)->join('supplier_invoice_lines as l', 'l.supplier_invoice_id', '=', 'i.id')->join('purchase_order_lines as pl', 'pl.id', '=', 'l.purchase_order_line_id')->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->where('i.status', '!=', 'void')
            ->groupBy('i.supplier_id')->selectRaw('i.supplier_id as s, sum(l.qty * l.unit_cost_cents) as paid, sum(l.qty * pl.unit_cost_cents) as agreed, sum(case when l.unit_cost_cents > pl.unit_cost_cents then 1 else 0 end) as over_n, count(*) as lines')->get()->keyBy('s');
        $rows = [];
        foreach ($this->inv($sites)->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->where('i.status', '!=', 'void')->groupBy('s.id', 's.name')
            ->selectRaw("s.id as id, s.name as sup, count(*) as n, sum(case when i.exceptions is not null then 1 else 0 end) as ex, sum(case when i.status = 'disputed' then 1 else 0 end) as disp")->get() as $r) {
            $f = $fill[$r->id] ?? null;
            $v = $ppv[$r->id] ?? null;
            $rows[] = ['supplier' => $r->sup, 'orders' => (int) ($f->pos ?? 0), 'fill' => $f ? $this->pct((float) $f->received, (float) $f->ordered) : null, 'invoices' => (int) $r->n, 'clean' => $this->pct((int) $r->n - (int) $r->ex, (int) $r->n), 'disputed' => (int) $r->disp,
                'price_ok' => $v ? $this->pct((int) $v->lines - (int) $v->over_n, (int) $v->lines) : null, 'ppv' => $v ? (int) round($v->paid - $v->agreed) : null];
        }
        usort($rows, fn ($a, $b) => ($a['fill'] ?? 101) <=> ($b['fill'] ?? 101));

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'orders' => ['Orders', 'qty'], 'fill' => ['Quantity received of ordered %', 'pct'], 'invoices' => ['Invoices', 'qty'], 'clean' => ['Invoices matching cleanly %', 'pct'], 'disputed' => ['Disputed', 'qty'], 'price_ok' => ['Invoice lines at or under agreed price %', 'pct'], 'ppv' => ['Price variance', 'money']], 'rows' => $rows,
            'note' => 'Quantity received counts what the order says arrived so far, including orders still open, so recent orders pull it down. Weakest supplier first.'];
    }

    // ------------------------------------------------------------ procurement analytics

    private function receipts(?array $sites, string $from, string $to)
    {
        return DB::table('stock_ledger as sl')->join('stock_items as it', 'it.id', '=', 'sl.stock_item_id')->where('sl.type', 'receipt')->where('sl.qty', '>', 0)->whereNotNull('sl.unit_cost_cents')
            ->whereDate('sl.created_at', '>=', $from)->whereDate('sl.created_at', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('sl.site_id', $sites));
    }

    private function spendByCategory(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $rows = [];
        foreach ($this->receipts($this->sites($u, $p), $from, $to)->leftJoin('stock_groups as g', 'g.id', '=', 'it.stock_group_id')->groupBy('g.name')->selectRaw('g.name as c, sum(sl.qty * sl.unit_cost_cents) as v, count(distinct sl.stock_item_id) as n')->get() as $r) {
            $rows[] = ['category' => $r->c ?: 'No stock group', 'items' => (int) $r->n, 'spend' => (int) round($r->v)];
        }
        usort($rows, fn ($a, $b) => $b['spend'] <=> $a['spend']);
        $sum = array_sum(array_column($rows, 'spend'));
        foreach ($rows as &$r) {
            $r['share'] = $this->pct($r['spend'], $sum);
        }
        unset($r);
        $rows && $rows[] = ['category' => 'TOTAL', 'items' => null, 'spend' => $sum, 'share' => 100.0];

        return ['columns' => ['category' => ['Stock group', 'text'], 'items' => ['Items bought', 'qty'], 'spend' => ['Spend', 'money'], 'share' => ['Share %', 'pct']], 'rows' => $rows, 'note' => 'Goods received in the period at the price paid, by the stock group of the item.'];
    }

    /** Average paid per item in a window. @return array<int, array{q: float, v: float, code: string, name: string, unit: string}> */
    private function avgPaid(?array $sites, string $from, string $to): array
    {
        $out = [];
        foreach ($this->receipts($sites, $from, $to)->groupBy('sl.stock_item_id', 'it.code', 'it.name', 'it.unit')->selectRaw('sl.stock_item_id as id, it.code as code, it.name as name, it.unit as unit, sum(sl.qty) as q, sum(sl.qty * sl.unit_cost_cents) as v')->get() as $r) {
            $out[(int) $r->id] = ['q' => (float) $r->q, 'v' => (float) $r->v, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->unit];
        }

        return $out;
    }

    private function priceInflation(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $len = Carbon::parse($from)->diffInDays($to) + 1;
        $pFrom = Carbon::parse($from)->subDays($len)->toDateString();
        $pTo = Carbon::parse($from)->subDay()->toDateString();
        $sites = $this->sites($u, $p);
        $now = $this->avgPaid($sites, $from, $to);
        $then = $this->avgPaid($sites, $pFrom, $pTo);
        $rows = [];
        foreach ($now as $id => $n) {
            if (! isset($then[$id]) || $n['q'] <= 0 || $then[$id]['q'] <= 0) {
                continue;
            }
            $a = $n['v'] / $n['q'];
            $b = $then[$id]['v'] / $then[$id]['q'];
            $rows[] = ['code' => $n['code'], 'item' => $n['name'], 'unit' => $n['unit'], 'before' => round($b, 2), 'now' => round($a, 2), 'change_pct' => $b > 0 ? round(($a - $b) / $b * 100, 1) : null, 'qty' => round($n['q'], 3), 'impact' => (int) round(($a - $b) * $n['q'])];
        }
        usort($rows, fn ($a, $b) => abs($b['impact']) <=> abs($a['impact']));
        $rows && $rows[] = ['code' => '', 'item' => 'TOTAL', 'unit' => '', 'before' => null, 'now' => null, 'change_pct' => null, 'qty' => null, 'impact' => array_sum(array_column($rows, 'impact'))];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'before' => ['Average price before', 'money'], 'now' => ['Average price now', 'money'], 'change_pct' => ['Change %', 'pct'], 'qty' => ['Qty bought now', 'qty'], 'impact' => ['Cost impact', 'money']], 'rows' => $rows,
            'note' => 'This period ('.$from.' to '.$to.') against the same number of days before it ('.$pFrom.' to '.$pTo.'). Only items bought in both. Impact is the price change times what was bought now.'];
    }

    private function paymentTrends(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $from = Carbon::parse($to)->startOfMonth()->subMonths(11)->toDateString();
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->leftJoin('payment_batches as b', 'b.id', '=', 'i.payment_batch_id')->where('i.status', '!=', 'void')->whereDate('i.invoice_date', '>=', $from)->whereDate('i.invoice_date', '<=', $to)->get(['i.invoice_date', 'i.due_date', 'i.stated_total_cents as amt', 'i.status', 'b.paid_at']) as $i) {
            $m = substr((string) $i->invoice_date, 0, 7);
            $r = &$rows[$m];
            $r ??= ['month' => $m, 'received' => 0, 'invoiced' => 0, 'paid_n' => 0, 'paid' => 0, 'days' => 0, 'on_time' => 0];
            $r['received']++;
            $r['invoiced'] += (int) $i->amt;
            if ($i->status === 'paid' && $i->paid_at) {
                $r['paid_n']++;
                $r['paid'] += (int) $i->amt;
                $r['days'] += (int) Carbon::parse(substr((string) $i->invoice_date, 0, 10))->diffInDays(Carbon::parse($i->paid_at), false);
                $r['on_time'] += substr((string) $i->paid_at, 0, 10) <= substr((string) $i->due_date, 0, 10) ? 1 : 0;
            }
            unset($r);
        }
        ksort($rows);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['month' => $r['month'], 'received' => $r['received'], 'invoiced' => $r['invoiced'], 'paid' => $r['paid'], 'avg_days' => $r['paid_n'] ? round($r['days'] / $r['paid_n'], 1) : null, 'on_time' => $this->pct($r['on_time'], $r['paid_n'])];
        }

        return ['columns' => ['month' => ['Month invoiced', 'text'], 'received' => ['Invoices', 'qty'], 'invoiced' => ['Invoiced', 'money'], 'paid' => ['Of which paid', 'money'], 'avg_days' => ['Average days to pay', 'qty'], 'on_time' => ['Paid on or before due date %', 'pct']], 'rows' => $out, 'note' => 'Invoices grouped by the month they are dated, over the last twelve months.'];
    }

    private function supplierConcentration(User $u, array $p): array
    {
        $r = $this->supplierSpend($u, $p);
        $thr = (float) (Setting::get('supplier_concentration_pct') ?: 30);
        $rows = [];
        $cum = 0.0;
        $hhi = 0.0;
        foreach ($r['rows'] as $x) {
            $cum += (float) ($x['share'] ?? 0);
            $hhi += (($x['share'] ?? 0)) ** 2;
            $rows[] = ['supplier' => $x['supplier'], 'spend' => $x['spend'], 'share' => $x['share'], 'cumulative' => round($cum, 1), 'flag' => ($x['share'] ?? 0) >= $thr ? 'Above '.$thr.'%: depends on one supplier' : ''];
        }
        $rows && $rows[] = ['supplier' => 'Concentration index (HHI)', 'spend' => null, 'share' => null, 'cumulative' => null, 'flag' => number_format($hhi, 0).($hhi > 2500 ? ' — highly concentrated' : ($hhi > 1500 ? ' — moderately concentrated' : ' — spread across suppliers'))];

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'spend' => ['Spend', 'money'], 'share' => ['Share %', 'pct'], 'cumulative' => ['Running share %', 'pct'], 'flag' => ['Reading', 'text']], 'rows' => $rows,
            'note' => 'The index is the sum of squared shares (0-10,000); below 1,500 is spread out, above 2,500 highly concentrated. The flag threshold is Setting "supplier_concentration_pct" (default 30).'];
    }

    private function earlyDiscount(User $u, array $p): array
    {
        $pct = (float) (Setting::get('early_discount_pct') ?: 2);
        $within = (int) (Setting::get('early_discount_days') ?: 10);
        $today = now()->toDateString();
        $rows = [];
        foreach ($this->inv($this->sites($u, $p))->where('i.status', 'approved')->orderBy('i.due_date')->get(['s.name as sup', 'i.invoice_no', 'i.invoice_date', 'i.due_date', 'i.stated_total_cents as amt']) as $i) {
            $due = substr((string) $i->due_date, 0, 10);
            $daysToDue = $this->late($today, $due);
            $earlyBy = $daysToDue - 0;
            $terms = (int) Carbon::parse(substr((string) $i->invoice_date, 0, 10))->diffInDays($due);
            if ($terms <= $within) {
                continue;                                              // nothing to gain: the invoice is already due within the discount window
            }
            $saving = (int) round($i->amt * $pct / 100);
            $gain = max(1, $terms - $within);
            $annual = $pct < 100 ? round($pct / (100 - $pct) * 365 / $gain * 100, 1) : null;
            $rows[] = ['supplier' => $i->sup, 'invoice' => $i->invoice_no, 'due' => $due, 'in_days' => $earlyBy, 'amount' => (int) $i->amt, 'saving' => $saving, 'annual' => $annual];
        }
        usort($rows, fn ($a, $b) => $b['saving'] <=> $a['saving']);
        $rows && $rows[] = ['supplier' => 'TOTAL', 'invoice' => '', 'due' => '', 'in_days' => null, 'amount' => array_sum(array_column($rows, 'amount')), 'saving' => array_sum(array_column($rows, 'saving')), 'annual' => null];

        return ['columns' => ['supplier' => ['Supplier', 'text'], 'invoice' => ['Invoice', 'text'], 'due' => ['Due', 'date'], 'in_days' => ['Days until due', 'qty'], 'amount' => ['Amount', 'money'], 'saving' => ['Saving if discounted', 'money'], 'annual' => ['Annualised return of paying early %', 'pct']], 'rows' => $rows,
            'note' => 'Assumes a '.$pct.'% discount for paying within '.$within.' days (Settings "early_discount_pct" and "early_discount_days"); it shows where such a discount would be worth asking for. The annual return compares the discount with the days of credit given up, so anything above your cost of borrowing is worth taking.'];
    }

    private function procurementSavings(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $len = Carbon::parse($from)->diffInDays($to) + 1;
        $sites = $this->sites($u, $p);
        $now = $this->avgPaid($sites, $from, $to);
        $then = $this->avgPaid($sites, Carbon::parse($from)->subDays($len)->toDateString(), Carbon::parse($from)->subDay()->toDateString());
        $rows = [];
        foreach ($now as $id => $n) {
            if (! isset($then[$id]) || $n['q'] <= 0 || $then[$id]['q'] <= 0) {
                continue;
            }
            $d = ($n['v'] / $n['q'] - $then[$id]['v'] / $then[$id]['q']) * $n['q'];
            $rows[] = ['code' => $n['code'], 'item' => $n['name'], 'kind' => $d < 0 ? 'Saving' : 'Increase', 'saving' => $d < 0 ? (int) round(-$d) : 0, 'increase' => $d > 0 ? (int) round($d) : 0, 'net' => (int) round(-$d)];
        }
        usort($rows, fn ($a, $b) => abs($b['net']) <=> abs($a['net']));
        $rows && $rows[] = ['code' => '', 'item' => 'TOTAL', 'kind' => '', 'saving' => array_sum(array_column($rows, 'saving')), 'increase' => array_sum(array_column($rows, 'increase')), 'net' => array_sum(array_column($rows, 'net'))];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'kind' => ['What', 'text'], 'saving' => ['Saved', 'money'], 'increase' => ['Cost increase', 'money'], 'net' => ['Net saving (negative = net increase)', 'money']], 'rows' => $rows,
            'note' => 'Average price paid this period against the same length before it, on the quantity bought this period. These are price effects only: they do not count lower volumes or switching suppliers.'];
    }

    // ------------------------------------------------------------ receivables

    private function accounts(): \Illuminate\Support\Collection
    {
        return CorporateAccount::with('customer')->orderBy('id')->get();
    }

    private function name(CorporateAccount $a): string
    {
        return (string) ($a->customer->display_name ?? $a->number ?? '#'.$a->id);
    }

    private function arAgeing(User $u, array $p): array
    {
        $asOf = $this->date($p, 'to', now()->toDateString());
        $svc = app(CorporateAccountService::class);
        $rows = [];
        foreach ($this->accounts() as $a) {
            $b = $svc->ageing($a, $asOf);
            if ($b['total'] === 0 && $b['unapplied_credit'] === 0) {
                continue;
            }
            $rows[] = ['account' => $this->name($a), 'terms' => (int) $a->terms_days] + array_intersect_key($b, self::BUCKETS) + ['credit' => $b['unapplied_credit'], 'total' => $b['total']];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total']);
        if ($rows) {
            $t = ['account' => 'TOTAL', 'terms' => null];
            foreach (array_merge(array_keys(self::BUCKETS), ['credit', 'total']) as $k) {
                $t[$k] = array_sum(array_column($rows, $k));
            }
            $rows[] = $t;
        }

        return ['columns' => ['account' => ['Customer account', 'text'], 'terms' => ['Terms (days)', 'qty']] + array_map(fn ($l) => [$l, 'money'], self::BUCKETS) + ['credit' => ['Unapplied credit', 'money'], 'total' => ['Net owed', 'money']], 'rows' => $rows,
            'note' => 'As at '.$asOf.'. Each charge falls due its account\'s terms after the charge date; payments and credits are applied to the oldest charges first.'];
    }

    private function customerBalances(User $u, array $p): array
    {
        $svc = app(CorporateAccountService::class);
        $last = DB::table('customer_ledger')->where('type', 'payment')->groupBy('corporate_account_id')->selectRaw('corporate_account_id as a, max(business_date) as d')->pluck('d', 'a');
        $rows = [];
        foreach ($this->accounts() as $a) {
            $bal = $svc->balance($a);
            $hold = $svc->holds($a);
            $limit = (int) $a->credit_limit_cents;
            $rows[] = ['account' => $this->name($a), 'status' => CorporateAccountService::STATUSES[$a->status] ?? $a->status, 'balance' => $bal, 'holds' => $hold, 'limit' => $limit, 'available' => $svc->available($a), 'used' => $this->pct($bal + $hold, $limit), 'last_paid' => isset($last[$a->id]) ? substr((string) $last[$a->id], 0, 10) : ''];
        }
        usort($rows, fn ($a, $b) => $b['balance'] <=> $a['balance']);

        return ['columns' => ['account' => ['Customer account', 'text'], 'status' => ['Status', 'text'], 'balance' => ['Balance owed', 'money'], 'holds' => ['Held for open orders', 'money'], 'limit' => ['Credit limit', 'money'], 'available' => ['Available credit', 'money'], 'used' => ['Limit used %', 'pct'], 'last_paid' => ['Last payment', 'text']], 'rows' => $rows,
            'note' => 'Balance is charges less payments and credits, to date. Limit used includes holds placed when an order was authorised at the till.'];
    }

    private function creditLimitReview(User $u, array $p): array
    {
        $asOf = $this->date($p, 'to', now()->toDateString());
        $svc = app(CorporateAccountService::class);
        $rows = [];
        foreach ($this->accounts() as $a) {
            $bal = $svc->balance($a);
            $limit = (int) $a->credit_limit_cents;
            $b = $svc->ageing($a, $asOf);
            $used = $this->pct($bal, $limit);
            $why = [];
            if ($limit > 0 && $bal > $limit) {
                $why[] = 'Over its limit';
            } elseif ($used !== null && $used >= 80) {
                $why[] = 'At '.$used.'% of its limit';
            }
            if ($a->status === 'on_hold') {
                $why[] = 'On hold';
            }
            if ($b['d90_plus'] > 0) {
                $why[] = 'Owes '.number_format($b['d90_plus'] / 100, 2).' more than 90 days late';
            }
            if ($limit === 0 && $bal > 0) {
                $why[] = 'Owes money with no limit set';
            }
            if ($why) {
                $rows[] = ['account' => $this->name($a), 'balance' => $bal, 'limit' => $limit, 'used' => $used, 'over90' => $b['d90_plus'], 'status' => CorporateAccountService::STATUSES[$a->status] ?? $a->status, 'why' => implode('; ', $why)];
            }
        }
        usort($rows, fn ($a, $b) => $b['balance'] <=> $a['balance']);

        return ['columns' => ['account' => ['Customer account', 'text'], 'balance' => ['Balance', 'money'], 'limit' => ['Limit', 'money'], 'used' => ['Limit used %', 'pct'], 'over90' => ['Over 90 days late', 'money'], 'status' => ['Status', 'text'], 'why' => ['Why it is listed', 'text']], 'rows' => $rows,
            'note' => 'Raising a limit, putting an account on hold or taking it off hold is done on the account itself (Customers → Credit accounts), where it is recorded.'];
    }

    private function arCollections(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $by = DB::table('customer_ledger')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->groupBy('corporate_account_id')
            ->selectRaw("corporate_account_id as a, sum(case when type = 'charge' then amount_cents else 0 end) as ch, sum(case when type = 'payment' then -amount_cents else 0 end) as pay, sum(case when type not in ('charge', 'payment') then -amount_cents else 0 end) as other")->get()->keyBy('a');
        $rows = [];
        foreach ($this->accounts() as $a) {
            $r = $by[$a->id] ?? null;
            if (! $r) {
                continue;
            }
            $rows[] = ['account' => $this->name($a), 'charged' => (int) $r->ch, 'paid' => (int) $r->pay, 'other' => (int) $r->other, 'net' => (int) $r->ch - (int) $r->pay - (int) $r->other, 'rate' => $this->pct((int) $r->pay, (int) $r->ch)];
        }
        usort($rows, fn ($a, $b) => $b['charged'] <=> $a['charged']);
        if ($rows) {
            $c = array_sum(array_column($rows, 'charged'));
            $pd = array_sum(array_column($rows, 'paid'));
            $rows[] = ['account' => 'TOTAL', 'charged' => $c, 'paid' => $pd, 'other' => array_sum(array_column($rows, 'other')), 'net' => array_sum(array_column($rows, 'net')), 'rate' => $this->pct($pd, $c)];
        }

        return ['columns' => ['account' => ['Customer account', 'text'], 'charged' => ['Charged', 'money'], 'paid' => ['Paid', 'money'], 'other' => ['Credits and adjustments', 'money'], 'net' => ['Net movement', 'money'], 'rate' => ['Collected of charged %', 'pct']], 'rows' => $rows, 'note' => 'Ledger movements dated in the period. Payments may relate to charges from earlier months.'];
    }

    /** Provision rates per bucket from Setting `bad_debt_rates` (percent, current to over 90), default 0,1,5,20,50. @return array<string, float> */
    private function rates(): array
    {
        $raw = array_map('trim', explode(',', (string) (Setting::get('bad_debt_rates') ?: '0,1,5,20,50')));
        $out = [];
        foreach (array_keys(self::BUCKETS) as $i => $k) {
            $v = $raw[$i] ?? '0';
            $out[$k] = is_numeric($v) ? max(0.0, min(100.0, (float) $v)) : 0.0;
        }

        return $out;
    }

    private function badDebtProvision(User $u, array $p): array
    {
        $asOf = $this->date($p, 'to', now()->toDateString());
        $rates = $this->rates();
        $svc = app(CorporateAccountService::class);
        $rows = [];
        foreach ($this->accounts() as $a) {
            $b = $svc->ageing($a, $asOf);
            if ($b['total'] <= 0) {
                continue;
            }
            $prov = 0;
            foreach ($rates as $k => $rate) {
                $prov += (int) round($b[$k] * $rate / 100);
            }
            $rows[] = ['account' => $this->name($a)] + array_intersect_key($b, self::BUCKETS) + ['owed' => $b['total'], 'provision' => $prov, 'pct' => $this->pct($prov, $b['total'])];
        }
        usort($rows, fn ($a, $b) => $b['provision'] <=> $a['provision']);
        if ($rows) {
            $t = ['account' => 'TOTAL'];
            foreach (array_merge(array_keys(self::BUCKETS), ['owed', 'provision']) as $k) {
                $t[$k] = array_sum(array_column($rows, $k));
            }
            $t['pct'] = $this->pct($t['provision'], $t['owed']);
            $rows[] = $t;
        }
        $label = implode(' / ', array_map(fn ($r) => rtrim(rtrim(number_format($r, 1), '0'), '.').'%', $rates));

        return ['columns' => ['account' => ['Customer account', 'text']] + array_map(fn ($l) => [$l, 'money'], self::BUCKETS) + ['owed' => ['Owed', 'money'], 'provision' => ['Provision', 'money'], 'pct' => ['Provision of owed %', 'pct']], 'rows' => $rows,
            'note' => 'Rates by bucket (not yet due / 1-30 / 31-60 / 61-90 / over 90): '.$label.'. Change them with Setting "bad_debt_rates" (five comma-separated percentages). The report shows what the provision should be; booking it is a manual journal to bad debt expense and an allowance account.'];
    }
}
