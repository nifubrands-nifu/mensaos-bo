<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\FinancialAccount;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The business overview beyond sales: stock, purchasing and finance figures and chart data, each section only for people who may see it and
 * only for the sites they may see. Money is shown in one currency, the most common among the visible active sites, because adding
 * currencies together would be wrong; anything in another currency is left out and said so.
 */
class OverviewService
{
    /** @param \Illuminate\Support\Collection<int, Site> $sites */
    public function currency($sites): ?string
    {
        return $sites->pluck('currency')->filter()->map(fn ($c) => strtoupper($c))->countBy()->sortDesc()->keys()->first();
    }

    /** @return list<string> the last $n week starts (Mondays), oldest first */
    private function weeks(int $n): array
    {
        $out = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $out[] = Carbon::today()->startOfWeek()->subWeeks($i)->toDateString();
        }

        return $out;
    }

    private function weekKey(string|Carbon $d): string
    {
        return Carbon::parse($d)->startOfWeek()->toDateString();
    }

    /** @return array<string, mixed>|null */
    public function stock(User $u, $sites): ?array
    {
        if (! $u->allows('purchasing.view')) {
            return null;
        }
        $ids = $sites->pluck('id')->all();
        $items = StockItem::where('is_active', true)->get();
        $onHand = StockLedger::whereIn('site_id', $ids)->selectRaw('stock_item_id, sum(qty) q')->groupBy('stock_item_id')->pluck('q', 'stock_item_id');
        $low = $items->filter(fn ($i) => $i->reorder_level > 0 && (float) ($onHand[$i->id] ?? 0) <= $i->reorder_level)
            ->map(fn ($i) => ['name' => $i->name, 'unit' => $i->unit, 'on_hand' => round((float) ($onHand[$i->id] ?? 0), 3), 'level' => (float) $i->reorder_level, 'pct' => round(((float) ($onHand[$i->id] ?? 0)) / $i->reorder_level * 100)])
            ->sortBy('pct')->values();

        $from = now()->subDays(13)->startOfDay();
        $rows = StockLedger::whereIn('site_id', $ids)->where('created_at', '>=', $from)->get(['type', 'created_at']);
        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $days[] = Carbon::today()->subDays($i);
        }
        $series = fn (array $types) => array_map(fn ($d) => $rows->filter(fn ($r) => in_array($r->type, $types, true) && $r->created_at->toDateString() === $d->toDateString())->count(), $days);

        return [
            'items' => $items->count(), 'low' => $low->count(), 'low_list' => $low->take(6)->all(),
            'waste30' => StockLedger::whereIn('site_id', $ids)->where('type', 'waste')->where('created_at', '>=', now()->subDays(30))->count(),
            'open_counts' => DB::table('stock_counts')->whereIn('site_id', $ids)->whereIn('status', ['open', 'submitted'])->count(),
            'transfers_in_transit' => DB::table('stock_transfers')->where('status', 'sent')->where(fn ($q) => $q->whereIn('from_site_id', $ids)->orWhereIn('to_site_id', $ids))->count(),
            'charts' => [
                ['id' => 'cStockLow', 'title' => 'Lowest stock, % of reorder level', 'type' => 'hbar', 'fmt' => 'pct', 'labels' => $low->take(8)->pluck('name')->all(), 'values' => $low->take(8)->pluck('pct')->all(), 'color' => '#B04A64'],
                ['id' => 'cStockAct', 'title' => 'Stock activity, last 14 days (entries)', 'type' => 'multiline', 'fmt' => 'num', 'labels' => array_map(fn ($d) => $d->format('d M'), $days),
                    'sets' => [['name' => 'Received', 'values' => $series(['receipt']), 'color' => '#17634a'], ['name' => 'Waste', 'values' => $series(['waste']), 'color' => '#B04A64'], ['name' => 'Counts and corrections', 'values' => $series(['count', 'adjustment']), 'color' => '#2A8FC4'], ['name' => 'Transfers', 'values' => $series(['transfer_in', 'transfer_out']), 'color' => '#072D59']]],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public function purchasing(User $u, $sites, ?string $cur): ?array
    {
        if (! $u->allows('purchasing.view')) {
            return null;
        }
        $siteIds = $sites->where('currency', $cur)->pluck('id')->all();   // only sites in the money we are showing
        $all = $sites->pluck('id')->all();
        $orders = PurchaseOrder::whereIn('site_id', $all)->with('lines')->get();
        $open = $orders->whereIn('status', ['draft', 'submitted', 'approved', 'partially_received']);
        $val = fn ($os) => (int) $os->filter(fn ($o) => in_array($o->site_id, $siteIds))->sum(fn ($o) => $o->totalCents());
        $byStatus = $orders->countBy('status');
        $order = ['draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'partially_received' => 'Part received', 'received' => 'Received', 'closed' => 'Closed', 'cancelled' => 'Cancelled'];

        $weeks = $this->weeks(8);
        $rc = DB::table('goods_receipt_lines')->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_lines.goods_receipt_id')->join('purchase_orders', 'purchase_orders.id', '=', 'goods_receipts.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')->whereIn('goods_receipts.site_id', $siteIds)->where('goods_receipts.created_at', '>=', Carbon::parse($weeks[0]))
            ->get(['goods_receipts.created_at as at', 'suppliers.name as supplier', 'goods_receipt_lines.qty', 'goods_receipt_lines.unit_cost_cents as c']);
        $perWeek = array_fill_keys($weeks, 0.0);
        $perSup = [];
        $monthAgo = now()->subDays(30);
        foreach ($rc as $r) {
            $v = (float) $r->qty * $r->c / 100;
            $perWeek[$this->weekKey($r->at)] = ($perWeek[$this->weekKey($r->at)] ?? 0) + $v;
            if (Carbon::parse($r->at) >= $monthAgo) {
                $perSup[$r->supplier] = ($perSup[$r->supplier] ?? 0) + $v;
            }
        }
        arsort($perSup);
        $inv = SupplierInvoice::whereIn('site_id', $all)->get();

        return [
            'open_orders' => $open->count(), 'open_value' => round($val($open) / 100, 2), 'awaiting_approval' => $byStatus['submitted'] ?? 0,
            'invoices_to_approve' => $inv->where('status', 'entered')->count(), 'invoices_with_differences' => $inv->whereIn('status', ['entered', 'disputed'])->filter(fn ($i) => ! empty($i->exceptions))->count(),
            'received30' => round(array_sum($perSup), 2),
            'charts' => [
                ['id' => 'cPoStatus', 'title' => 'Purchase orders by status', 'type' => 'doughnut', 'fmt' => 'num', 'labels' => array_values(array_intersect_key($order, $byStatus->all())), 'values' => collect($order)->keys()->filter(fn ($k) => isset($byStatus[$k]))->map(fn ($k) => $byStatus[$k])->values()->all()],
                ['id' => 'cReceivedWeek', 'title' => 'Goods received per week (value)', 'type' => 'line', 'fmt' => 'money', 'labels' => array_map(fn ($w) => Carbon::parse($w)->format('d M'), $weeks), 'values' => array_map(fn ($v) => round($v, 2), array_values($perWeek)), 'color' => '#072D59'],
                ['id' => 'cSpendSupplier', 'title' => 'Received by supplier, 30 days', 'type' => 'hbar', 'fmt' => 'money', 'labels' => array_slice(array_keys($perSup), 0, 8), 'values' => array_map(fn ($v) => round($v, 2), array_slice(array_values($perSup), 0, 8)), 'color' => '#FD6E88'],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public function finance(User $u, $sites, ?string $cur): ?array
    {
        if (! $u->allows('finance.view')) {
            return null;
        }
        $fin = app(FinanceService::class);
        $accts = FinancialAccount::where('is_active', true)->where('currency', $cur)->orderBy('name')->get()->filter(fn ($a) => $fin->canSee($u, $a))->values();
        $bal = AccountEntry::whereIn('financial_account_id', $accts->pluck('id'))->selectRaw('financial_account_id id, sum(amount_cents) t')->groupBy('financial_account_id')->pluck('t', 'id');
        $siteIds = $sites->where('currency', $cur)->pluck('id')->all();
        $inv = SupplierInvoice::with('supplier')->whereIn('site_id', $siteIds)->whereIn('status', ['approved', 'paid'])->get();
        $open = $inv->where('status', 'approved');
        $today = now()->toDateString();
        $owedBy = $open->groupBy(fn ($i) => $i->supplier->name)->map(fn ($g) => $g->sum('stated_total_cents') / 100)->sortDesc();

        $weeks = $this->weeks(8);
        $paid = array_fill_keys($weeks, 0.0);
        foreach (DB::table('payment_batches')->join('financial_accounts', 'financial_accounts.id', '=', 'payment_batches.financial_account_id')->where('payment_batches.status', 'paid')->where('financial_accounts.currency', $cur)
            ->whereIn('payment_batches.financial_account_id', $accts->pluck('id'))->where('payment_batches.paid_at', '>=', Carbon::parse($weeks[0]))->get(['payment_batches.paid_at as at', 'payment_batches.total_cents as t']) as $p) {
            $paid[$this->weekKey($p->at)] = ($paid[$this->weekKey($p->at)] ?? 0) + $p->t / 100;
        }

        return [
            'cash_total' => round(array_sum($bal->all()) / 100, 2), 'accounts' => $accts->count(),
            'owed' => round($open->sum('stated_total_cents') / 100, 2), 'overdue' => round($open->filter(fn ($i) => $i->due_date->toDateString() < $today)->sum('stated_total_cents') / 100, 2),
            'due_week' => round($open->filter(fn ($i) => $i->due_date->toDateString() >= $today && $i->due_date->toDateString() <= now()->addDays(7)->toDateString())->sum('stated_total_cents') / 100, 2),
            'paid30' => round(array_sum(array_slice(array_values($paid), -4)), 2),
            'charts' => [
                ['id' => 'cAccounts', 'title' => 'Account balances', 'type' => 'hbar', 'fmt' => 'money', 'labels' => $accts->pluck('name')->all(), 'values' => $accts->map(fn ($a) => round(($bal[$a->id] ?? 0) / 100, 2))->all(), 'color' => '#17634a'],
                ['id' => 'cOwed', 'title' => 'Owed to suppliers', 'type' => 'hbar', 'fmt' => 'money', 'labels' => $owedBy->keys()->take(8)->values()->all(), 'values' => $owedBy->values()->take(8)->map(fn ($v) => round($v, 2))->all(), 'color' => '#8CC8E8'],
                ['id' => 'cPaidWeek', 'title' => 'Supplier payments per week', 'type' => 'line', 'fmt' => 'money', 'labels' => array_map(fn ($w) => Carbon::parse($w)->format('d M'), $weeks), 'values' => array_map(fn ($v) => round($v, 2), array_values($paid)), 'color' => '#072D59'],
            ],
        ];
    }
}
