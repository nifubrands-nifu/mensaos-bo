<?php

namespace App\Services;

use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Front of house summary: covers, spend per guest, dishes sold and the top ones, hours, order types, waiters, chefs and payments for a period.
 * It reads closed sales as the tills sent them. The same analysis is on the POS for the current shift or day.
 */
class FohSummary
{
    public const MAX_DAYS = 62;

    /** @return array<string, mixed> */
    public function run(User $u, ?int $siteId, string $from, string $to): array
    {
        $vis = Site::visibleTo($u)->pluck('timezone', 'id')->all();
        $ids = $siteId && isset($vis[$siteId]) ? [$siteId] : array_keys($vis);
        $a = CarbonImmutable::parse($from)->startOfDay();
        $b = CarbonImmutable::parse($to)->startOfDay();
        if ($b < $a) {
            [$a, $b] = [$b, $a];
        }
        if ($a->diffInDays($b) > self::MAX_DAYS) {
            $a = $b->subDays(self::MAX_DAYS);
        }
        $q = fn () => DB::table('sales')->where('sales.status', 'closed')->whereIn('sales.site_id', $ids)->whereDate('sales.business_date', '>=', $a->toDateString())->whereDate('sales.business_date', '<=', $b->toDateString());

        $sales = $q()->get(['sales.id', 'sales.site_id', 'sales.pos_order_id', 'sales.waiter', 'sales.order_type', 'sales.guests', 'sales.total_cents', 'sales.closed_at']);
        $orders = $sales->count();
        $guests = (int) $sales->sum('guests');
        $seated = $sales->where('guests', '>', 0);
        $seatedGuests = (int) $seated->sum('guests');
        $total = (int) $sales->sum('total_cents');
        $perGuest = $seatedGuests > 0 ? intdiv((int) $seated->sum('total_cents'), $seatedGuests) : 0;
        $coverage = $orders ? (int) round($seated->count() / $orders * 100) : 0;

        $hours = [];
        foreach ($sales as $s) {
            $h = (int) CarbonImmutable::parse($s->closed_at, 'UTC')->setTimezone($vis[$s->site_id] ?? 'UTC')->format('G');
            $hours[$h]['orders'] = ($hours[$h]['orders'] ?? 0) + 1;
            $hours[$h]['guests'] = ($hours[$h]['guests'] ?? 0) + (int) $s->guests;
            $hours[$h]['sales'] = ($hours[$h]['sales'] ?? 0) + (int) $s->total_cents;
        }
        ksort($hours);
        $group = function ($key) use ($sales) {
            return $sales->groupBy(fn ($s) => (string) ($s->{$key} ?: '—'))->map(function ($g, $name) {
                $seat = $g->where('guests', '>', 0);
                $sg = (int) $seat->sum('guests');
                $v = (int) $g->sum('total_cents');

                return ['name' => (string) $name, 'orders' => $g->count(), 'guests' => (int) $g->sum('guests'), 'sales' => $v, 'avg' => $g->count() ? intdiv($v, $g->count()) : 0, 'per_guest' => $sg > 0 ? intdiv((int) $seat->sum('total_cents'), $sg) : null];
            })->sortByDesc('sales')->values()->all();
        };

        $lines = $q()->join('sale_lines', 'sale_lines.sale_id', '=', 'sales.id');
        $dishes = (clone $lines)->groupBy('sale_lines.name')->selectRaw('sale_lines.name name, sum(sale_lines.qty) qty, sum(sale_lines.total_cents) sales')->orderByDesc('qty')->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'qty' => round((float) $r->qty, 3), 'sales' => (int) $r->sales])->all();
        $dishQty = array_sum(array_column($dishes, 'qty'));
        foreach ($dishes as &$d) {
            $d['share'] = $dishQty > 0 ? round($d['qty'] / $dishQty * 100, 1) : 0;
        }
        unset($d);
        $cats = (clone $lines)->groupBy('sale_lines.category')->selectRaw('sale_lines.category name, sum(sale_lines.qty) qty, sum(sale_lines.total_cents) sales')->orderByDesc('sales')->get()
            ->map(fn ($r) => ['name' => (string) ($r->name ?: 'No category'), 'qty' => round((float) $r->qty, 3), 'sales' => (int) $r->sales])->all();
        $places = (clone $lines)->groupBy('sale_lines.production_place')->selectRaw('sale_lines.production_place name, sum(sale_lines.qty) qty, sum(sale_lines.total_cents) sales')->orderByDesc('qty')->get()
            ->map(fn ($r) => ['name' => (string) ($r->name ?: 'No production place'), 'qty' => round((float) $r->qty, 3), 'sales' => (int) $r->sales])->all();
        $chefs = (clone $lines)->whereNotNull('sale_lines.chef')->groupBy('sale_lines.chef')->selectRaw('sale_lines.chef name, count(*) n_lines, sum(sale_lines.qty) qty, avg(sale_lines.prep_seconds) avg_s')->orderByDesc('n_lines')->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'lines' => (int) $r->n_lines, 'qty' => round((float) $r->qty, 3), 'avg_s' => $r->avg_s !== null ? (int) round((float) $r->avg_s) : null])->all();

        $pays = $q()->join('sale_payments', fn ($j) => $j->on('sale_payments.pos_order_id', '=', 'sales.pos_order_id')->on('sale_payments.site_id', '=', 'sales.site_id'))
            ->groupBy('sale_payments.tender_label', 'sale_payments.method')->selectRaw('sale_payments.tender_label tender, sale_payments.method method, count(distinct sales.id) orders, sum(sale_payments.amount_cents) taken, sum(sale_payments.refunded_cents) refunded')->get()
            ->map(fn ($r) => ['name' => (string) ($r->tender ?: ucfirst((string) ($r->method ?: 'Other'))), 'orders' => (int) $r->orders, 'taken' => (int) $r->taken, 'refunded' => (int) $r->refunded, 'net' => (int) $r->taken - (int) $r->refunded])
            ->groupBy('name')->map(fn ($g, $n) => ['name' => $n, 'orders' => (int) $g->sum('orders'), 'taken' => (int) $g->sum('taken'), 'refunded' => (int) $g->sum('refunded'), 'net' => (int) $g->sum('net')])->sortByDesc('net')->values()->all();
        $net = array_sum(array_column($pays, 'net'));
        foreach ($pays as &$p) {
            $p['share'] = $net > 0 ? round($p['net'] / $net * 100, 1) : 0;
        }
        unset($p);

        return ['from' => $a->toDateString(), 'to' => $b->toDateString(), 'site' => count($ids) === 1 ? $ids[0] : null, 'empty' => $orders === 0,
            'kpis' => ['orders' => $orders, 'guests' => $guests, 'sales' => $total, 'per_guest' => $perGuest, 'avg_order' => $orders ? intdiv($total, $orders) : 0, 'coverage' => $coverage, 'dishes' => round($dishQty, 3), 'net' => $net,
                'top' => $dishes[0] ?? null, 'days' => $a->diffInDays($b) + 1],
            'hours' => array_map(fn ($h, $v) => ['hour' => sprintf('%02d:00', $h)] + $v, array_keys($hours), array_values($hours)),
            'types' => $group('order_type'), 'waiters' => $group('waiter'), 'dishes' => $dishes, 'top' => array_slice($dishes, 0, 10), 'categories' => $cats, 'places' => $places, 'chefs' => $chefs, 'payments' => $pays];
    }
}
