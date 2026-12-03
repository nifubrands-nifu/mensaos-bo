<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The four management sales reports: by shift, by waiter, by item, by category. Same rules as SalesQuery: only sites the user may see,
 * business date = close time in the site's timezone, closed sales only, one currency per row, money in minor units until display.
 *
 * Each report returns ['title', 'note', 'columns' => [key => [label, kind]], 'rows' => list<array>]; kind is text | int | money | qty.
 * Item and category figures are line totals (price x quantity) before any bill-level discount, service fee or tax.
 */
class ReportQuery
{
    public const TYPES = ['shift' => 'By shift', 'waiter' => 'By waiter', 'item' => 'By item', 'category' => 'By category'];

    /** @return array<string, mixed> */
    public function run(User $u, string $type, string $from, string $to, ?int $siteId): array
    {
        return match ($type) {
            'shift' => $this->byShift($u, $from, $to, $siteId),
            'waiter' => $this->byWaiter($u, $from, $to, $siteId),
            'item' => $this->byItem($u, $from, $to, $siteId),
            'category' => $this->byCategory($u, $from, $to, $siteId),
            default => abort(404),
        };
    }

    /** Closed sales in range the user may see. */
    private function sales(User $u, string $from, string $to, ?int $siteId)
    {
        return DB::table('sales')->where('sales.status', 'closed')->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($u->siteIds() !== null, fn ($q) => $q->whereIn('sales.site_id', $u->siteIds()))
            ->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('sales.site_id', $siteId));
    }

    /** @return array<string, mixed> */
    private function byShift(User $u, string $from, string $to, ?int $siteId): array
    {
        $ids = $u->siteIds();
        $shifts = DB::table('shifts')->whereRaw('date(coalesce(closed_at, opened_at)) >= ?', [$from])->whereRaw('date(coalesce(closed_at, opened_at)) <= ?', [$to])
            ->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('site_id', $siteId))
            ->orderByDesc(DB::raw('coalesce(closed_at, opened_at)'))->limit(500)->get();
        $sites = Site::pluck('code', 'id');
        $pay = DB::table('sale_payments')->whereIn('pos_shift_id', $shifts->pluck('pos_shift_id'))->selectRaw('site_id, pos_shift_id, method, sum(amount_cents) t, sum(refunded_cents) r')->groupBy('site_id', 'pos_shift_id', 'method')->get()->groupBy(fn ($r) => $r->site_id.'|'.$r->pos_shift_id);
        $sales = DB::table('sales')->where('status', 'closed')->whereIn('pos_shift_id', $shifts->pluck('pos_shift_id'))->selectRaw('site_id, pos_shift_id, count(*) n, sum(total_cents) t')->groupBy('site_id', 'pos_shift_id')->get()->keyBy(fn ($r) => $r->site_id.'|'.$r->pos_shift_id);
        $mv = DB::table('cash_movements')->whereIn('pos_shift_id', $shifts->pluck('pos_shift_id'))->selectRaw('site_id, pos_shift_id, type, sum(amount_cents) t')->groupBy('site_id', 'pos_shift_id', 'type')->get()->groupBy(fn ($r) => $r->site_id.'|'.$r->pos_shift_id);

        $rows = $shifts->map(function ($s) use ($sites, $pay, $sales, $mv) {
            $k = $s->site_id.'|'.$s->pos_shift_id;
            $p = $pay[$k] ?? collect();
            $cash = (int) $p->where('method', 'cash')->sum('t');
            $other = (int) $p->where('method', '!=', 'cash')->where('method', '!=', 'house')->sum('t');
            $house = (int) $p->where('method', 'house')->sum('t');
            $m = $mv[$k] ?? collect();

            return ['site' => $sites[$s->site_id] ?? '', 'cashier' => $s->cashier, 'opened' => $s->opened_at, 'closed' => $s->closed_at, 'status' => $s->status, 'sales' => (int) ($sales[$k]->n ?? 0), 'sales_total' => (int) ($sales[$k]->t ?? 0),
                'cash' => $cash, 'other' => $other, 'house' => $house, 'refunds' => (int) $p->sum('r'), 'paid_in' => (int) $m->where('type', 'deposit')->sum('t'), 'paid_out' => (int) $m->where('type', 'withdrawal')->sum('t'),
                'opening' => (int) $s->opening_cents, 'expected' => $s->expected_cents, 'counted' => $s->counted_cents, 'variance' => $s->variance_cents];
        })->all();

        return ['title' => 'Sales by shift', 'note' => 'Shifts opened or closed in the period. "Taken" splits the money by what was paid in that shift; "Sales" are the closed bills whose last payment fell in it. House = settled to house accounts (no money taken).',
            'columns' => ['site' => ['Site', 'text'], 'cashier' => ['Cashier', 'text'], 'opened' => ['Opened', 'text'], 'closed' => ['Closed', 'text'], 'status' => ['Status', 'text'], 'sales' => ['Sales', 'int'], 'sales_total' => ['Sales total', 'money'],
                'cash' => ['Cash taken', 'money'], 'other' => ['Card / other taken', 'money'], 'house' => ['To house', 'money'], 'refunds' => ['Refunded', 'money'], 'paid_in' => ['Paid in', 'money'], 'paid_out' => ['Paid out', 'money'],
                'opening' => ['Opening', 'money'], 'expected' => ['Expected cash', 'money'], 'counted' => ['Counted', 'money'], 'variance' => ['Variance', 'money']],
            'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function byWaiter(User $u, string $from, string $to, ?int $siteId): array
    {
        $rows = $this->sales($u, $from, $to, $siteId)->selectRaw("coalesce(waiter, '—') waiter, currency, count(*) n, coalesce(sum(guests),0) guests, sum(subtotal_cents) sub, sum(discount_cents) disc, sum(total_cents) t, sum(refunded_cents) r")
            ->groupBy('waiter', 'currency')->orderByDesc('t')->get();
        $voids = DB::table('sales')->where('status', 'voided')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->when($u->siteIds() !== null, fn ($q) => $q->whereIn('site_id', $u->siteIds()))->when($siteId && $u->canSeeSite($siteId), fn ($q) => $q->where('site_id', $siteId))
            ->selectRaw("coalesce(waiter, '—') waiter, count(*) n")->groupBy('waiter')->pluck('n', 'waiter');

        return ['title' => 'Sales by waiter', 'note' => 'Closed sales credited to the server who owns the order. Average per guest uses the guest count the POS recorded.',
            'columns' => ['waiter' => ['Waiter', 'text'], 'currency' => ['Cur.', 'text'], 'n' => ['Sales', 'int'], 'guests' => ['Guests', 'int'], 'sub' => ['Before discounts', 'money'], 'disc' => ['Discounts', 'money'], 'total' => ['Total', 'money'],
                'avg' => ['Avg per sale', 'money'], 'avg_guest' => ['Avg per guest', 'money'], 'refunds' => ['Refunded', 'money'], 'voids' => ['Voided orders', 'int']],
            'rows' => $rows->map(fn ($r) => ['waiter' => $r->waiter, 'currency' => $r->currency, 'n' => (int) $r->n, 'guests' => (int) $r->guests, 'sub' => (int) $r->sub, 'disc' => (int) $r->disc, 'total' => (int) $r->t,
                'avg' => $r->n ? (int) round($r->t / $r->n) : 0, 'avg_guest' => $r->guests ? (int) round($r->t / $r->guests) : 0, 'refunds' => (int) $r->r, 'voids' => (int) ($voids[$r->waiter] ?? 0)])->all()];
    }

    /** @return array<string, mixed> */
    private function byItem(User $u, string $from, string $to, ?int $siteId): array
    {
        $rows = DB::table('sale_lines')->joinSub($this->sales($u, $from, $to, $siteId)->select('sales.id', 'sales.currency'), 's', 's.id', '=', 'sale_lines.sale_id')
            ->selectRaw("coalesce(sale_lines.sku, '') sku, sale_lines.name, coalesce(sale_lines.category, '') category, s.currency, sum(sale_lines.qty) qty, sum(sale_lines.total_cents) t, count(distinct sale_lines.sale_id) bills")
            ->groupBy('sale_lines.sku', 'sale_lines.name', 'sale_lines.category', 's.currency')->orderByDesc('t')->limit(1000)->get();
        $sum = $rows->groupBy('currency')->map->sum('t');

        return ['title' => 'Sales by item', 'note' => 'Line totals (price x quantity) of items on closed sales, before bill-level discounts, service fee and tax. Items with a size are listed under the name the cashier saw. Top 1000.',
            'columns' => ['sku' => ['SKU', 'text'], 'name' => ['Item', 'text'], 'category' => ['Category', 'text'], 'currency' => ['Cur.', 'text'], 'qty' => ['Quantity', 'qty'], 'bills' => ['On bills', 'int'], 'total' => ['Sales', 'money'], 'share' => ['Share', 'pct']],
            'rows' => $rows->map(fn ($r) => ['sku' => $r->sku, 'name' => $r->name, 'category' => $r->category ?: 'Uncategorised', 'currency' => $r->currency, 'qty' => (float) $r->qty, 'bills' => (int) $r->bills, 'total' => (int) $r->t,
                'share' => ($sum[$r->currency] ?? 0) ? round($r->t / $sum[$r->currency] * 100, 1) : 0])->all()];
    }

    /** @return array<string, mixed> */
    private function byCategory(User $u, string $from, string $to, ?int $siteId): array
    {
        $rows = DB::table('sale_lines')->joinSub($this->sales($u, $from, $to, $siteId)->select('sales.id', 'sales.currency'), 's', 's.id', '=', 'sale_lines.sale_id')
            ->selectRaw("coalesce(sale_lines.category, 'Uncategorised') category, s.currency, sum(sale_lines.qty) qty, sum(sale_lines.total_cents) t, count(distinct sale_lines.name) items, count(distinct sale_lines.sale_id) bills")
            ->groupBy('sale_lines.category', 's.currency')->orderByDesc('t')->get();
        $sum = $rows->groupBy('currency')->map->sum('t');

        return ['title' => 'Sales by category', 'note' => 'Line totals by the category the item was listed under on the POS (the first, when an item is in several). Items sold before categories were reported show as Uncategorised.',
            'columns' => ['category' => ['Category', 'text'], 'currency' => ['Cur.', 'text'], 'items' => ['Different items', 'int'], 'qty' => ['Quantity', 'qty'], 'bills' => ['On bills', 'int'], 'total' => ['Sales', 'money'], 'share' => ['Share', 'pct']],
            'rows' => $rows->map(fn ($r) => ['category' => $r->category, 'currency' => $r->currency, 'items' => (int) $r->items, 'qty' => (float) $r->qty, 'bills' => (int) $r->bills, 'total' => (int) $r->t,
                'share' => ($sum[$r->currency] ?? 0) ? round($r->t / $sum[$r->currency] * 100, 1) : 0])->all()];
    }
}
