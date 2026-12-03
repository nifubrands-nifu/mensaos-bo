<?php

namespace App\Services;

use App\Models\Site;
use App\Models\StockCount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The stock control dashboard: what needs someone's attention today, each figure leading to the page where it is dealt with.
 * Everything is computed from the ledger and documents as they are, for the sites the user can see.
 */
class InventoryDashboardService
{
    /** @return list<int> */
    private function sites(User $u, ?int $siteId): array
    {
        $ids = Site::visibleTo($u)->where('is_active', true)->pluck('id')->all();

        return $siteId && in_array($siteId, $ids, true) ? [$siteId] : $ids;
    }

    /**
     * Menu items that cannot be sold because an ingredient is at or below zero in the revenue storages of the site (the 86 list).
     * An ingredient counts as out when the total in the site's revenue storages is not above zero. Menu items whose recipe uses it are named.
     *
     * @return list<array{site_id: int, item: string, missing: list<string>}>
     */
    public function eightySix(array $siteIds): array
    {
        if (! $siteIds) {
            return [];
        }
        $today = now()->toDateString();
        $recipes = DB::table('recipe_versions as v')->where('v.scope', 'menu')
            ->whereRaw('v.effective_from = (select max(v2.effective_from) from recipe_versions v2 where v2.scope_key = v.scope_key and v2.effective_from <= ?)', [$today])
            ->join('recipe_lines as l', 'l.recipe_version_id', '=', 'v.id')->whereNotNull('l.stock_item_id')->where('l.qty', '>', 0)->get(['v.item_sku', 'l.stock_item_id']);
        if ($recipes->isEmpty()) {
            return [];
        }
        $names = DB::table('stock_items')->whereIn('id', $recipes->pluck('stock_item_id'))->pluck('name', 'id');
        $out = [];
        foreach ($siteIds as $sid) {
            $storages = DB::table('storages')->where('site_id', $sid)->where('purpose', 'revenue')->where('is_active', true)->pluck('id');
            if ($storages->isEmpty()) {
                continue;
            }
            $have = DB::table('stock_balances')->whereIn('storage_id', $storages)->whereIn('stock_item_id', $recipes->pluck('stock_item_id')->unique())->groupBy('stock_item_id')->selectRaw('stock_item_id, sum(qty) as q')->pluck('q', 'stock_item_id');
            foreach ($recipes->groupBy('item_sku') as $sku => $lines) {
                $missing = $lines->filter(fn ($l) => (float) ($have[$l->stock_item_id] ?? 0) <= 0)->pluck('stock_item_id')->unique()->map(fn ($i) => $names[$i] ?? '')->values()->all();
                $missing && $out[] = ['site_id' => (int) $sid, 'item' => (string) $sku, 'missing' => $missing];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function tiles(User $u, ?int $siteId = null): array
    {
        $sites = $this->sites($u, $siteId);
        $month = now()->startOfMonth();
        $in = fn ($q, string $col = 'site_id') => $q->whereIn($col, $sites);
        $rec = app(StockReconciliationService::class);

        // Control
        $open = $in(DB::table('handovers'))->where('status', 'counting');
        $submitted = StockCount::whereIn('site_id', $sites)->where('status', 'submitted')->get();
        $needDecision = $submitted->filter(fn ($c) => $rec->required($c))->count();
        $charges = DB::table('variance_dispositions as d')->join('stock_reconciliations as r', 'r.id', '=', 'd.stock_reconciliation_id')->join('storages as s', 's.id', '=', 'r.storage_id')->whereIn('s.site_id', $sites)
            ->where('d.kind', 'chargeback')->whereIn('d.status', ['proposed', 'approved', 'acknowledged', 'disputed']);
        $byStatus = (clone $charges)->groupBy('d.status')->selectRaw('d.status, count(*) as n, sum(d.amount_cents + d.penalty_cents) as v')->get()->keyBy('status');
        $noCustody = DB::table('storages as s')->whereIn('s.site_id', $sites)->where('s.is_active', true)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('custody_periods as p')->join('custody_period_custodians as c', 'c.custody_period_id', '=', 'p.id')->whereColumn('p.storage_id', 's.id')->whereNull('p.closed_at')->whereNull('c.to_at'))->count();

        // Tolerance utilisation this month, per storage that has a rule
        $tol = app(ToleranceService::class);
        $util = [];
        foreach (DB::table('storages')->whereIn('site_id', $sites)->where('is_active', true)->get(['id', 'name', 'site_id']) as $st) {
            $rule = $tol->ruleFor($st->site_id, $st->id, now()->toDateString());
            if (! $rule) {
                continue;
            }
            $a = $tol->allowance($rule, $st->id, now()->toDateString());
            $loss = (int) DB::table('stock_ledger')->where('storage_id', $st->id)->where('type', 'count')->where('qty', '<', 0)->where('created_at', '>=', $month)->selectRaw('coalesce(sum(abs(qty) * coalesce(unit_cost_cents,0)),0) as v')->value('v');
            $util[] = ['storage' => $st->name, 'limit' => $a['limit'], 'used' => $a['used'], 'loss' => $loss, 'pct' => $a['limit'] > 0 ? (int) round(100 * $loss / $a['limit']) : null];
        }

        // Expiry
        $warn = app(BatchService::class)->warnDays();
        $batches = $in(DB::table('stock_batches'))->where('qty_left', '>', 0);
        $expired = (clone $batches)->whereNotNull('expiry_date')->whereDate('expiry_date', '<', now()->toDateString())->count();
        $expiring = (clone $batches)->whereNotNull('expiry_date')->whereDate('expiry_date', '>=', now()->toDateString())->whereDate('expiry_date', '<=', now()->addDays($warn)->toDateString())->count();
        $held = (clone $batches)->where('status', 'quarantined')->count();

        // Store
        $low = DB::table('stock_items as i')->where('i.is_active', true)->where('i.reorder_level', '>', 0)
            ->whereRaw('coalesce((select sum(b.qty) from stock_balances b join storages s on s.id = b.storage_id where b.stock_item_id = i.id and s.site_id in ('.implode(',', array_map('intval', $sites ?: [0])).') and s.purpose = \'cost\'), 0) <= i.reorder_level')->count();
        $negative = DB::table('stock_balances as b')->join('storages as s', 's.id', '=', 'b.storage_id')->whereIn('s.site_id', $sites)->where('b.qty', '<', 0)->count();

        // Waste and production this month
        $waste = (int) DB::table('stock_ledger')->whereIn('site_id', $sites)->where('type', 'waste')->where('created_at', '>=', $month)->selectRaw('coalesce(sum(abs(qty) * coalesce(unit_cost_cents,0)),0) as v')->value('v');
        $yield = DB::table('production_orders')->whereIn('site_id', $sites)->where('kind', 'apportion')->where('status', 'posted')->whereNotNull('yield_pct')->where('created_at', '>=', now()->subDays(30))->selectRaw('avg(yield_pct) as y, count(*) as n')->first();

        $e = $this->eightySix($sites);

        // Chart data
        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $days[now()->subDays($i)->format('Y-m-d')] = 0.0;
        }
        foreach (DB::table('stock_ledger')->whereIn('site_id', $sites)->where('type', 'waste')->where('created_at', '>=', now()->subDays(13)->startOfDay())->get(['created_at', 'qty', 'unit_cost_cents']) as $w) {
            $k = substr((string) $w->created_at, 0, 10);
            isset($days[$k]) && $days[$k] += abs((float) $w->qty) * (float) ($w->unit_cost_cents ?? 0) / 100;
        }
        $live = (clone $batches)->get(['expiry_date', 'qty_left', 'unit_cost_cents']);
        $bucket = ['Expired' => 0.0, 'Within '.$warn.' days' => 0.0, 'Later' => 0.0, 'No expiry' => 0.0];
        foreach ($live as $b) {
            $v = (float) $b->qty_left * (float) ($b->unit_cost_cents ?? 0) / 100;
            $d = $b->expiry_date ? substr((string) $b->expiry_date, 0, 10) : null;
            $bucket[! $d ? 'No expiry' : ($d < now()->toDateString() ? 'Expired' : ($d <= now()->addDays($warn)->toDateString() ? 'Within '.$warn.' days' : 'Later'))] += $v;
        }
        $value = DB::table('stock_balances as b')->join('storages as s', 's.id', '=', 'b.storage_id')->whereIn('s.site_id', $sites)->where('b.qty', '>', 0)->groupBy('s.name')
            ->selectRaw('s.name as n, sum(b.qty * b.avg_cost) / 100 as v')->orderByDesc('v')->limit(10)->pluck('v', 'n')->map(fn ($v) => round((float) $v, 2))->all();
        $charts = ['waste' => $days, 'expiry' => $bucket, 'value' => $value];

        return ['charts' => $charts, 'sites' => $sites, 'eightySix' => $e, 'handovers' => (clone $open)->count(), 'needDecision' => $needDecision, 'charges' => $byStatus, 'noCustody' => $noCustody, 'util' => $util,
            'expired' => $expired, 'expiring' => $expiring, 'held' => $held, 'warn' => $warn, 'low' => $low, 'negative' => $negative, 'waste' => $waste, 'yield' => $yield && $yield->n ? round((float) $yield->y, 1) : null, 'runs' => (int) ($yield->n ?? 0)];
    }
}
