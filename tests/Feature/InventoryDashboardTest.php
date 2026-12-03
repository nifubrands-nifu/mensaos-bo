<?php

namespace Tests\Feature;

use App\Models\StockLedger;
use App\Services\BatchService;
use App\Services\CostingService;
use App\Services\InventoryDashboardService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The stock control dashboard and the 86 list. */
class InventoryDashboardTest extends TestCase
{
    public function test_an_ingredient_at_zero_in_the_revenue_storages_puts_its_menu_items_on_the_86_list(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $site->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar', 'purpose' => 'revenue']);
        $gin = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'GIN', 'name' => 'Gin', 'unit' => 'ml']);
        $tonic = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'TON', 'name' => 'Tonic', 'unit' => 'ml']);
        $v = DB::table('recipe_versions')->insertGetId(['scope_key' => 'menu:gt', 'scope' => 'menu', 'item_sku' => 'GT', 'effective_from' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$gin, $tonic] as $i) {
            DB::table('recipe_lines')->insert(['recipe_version_id' => $v, 'item_sku' => 'GT', 'stock_item_id' => $i->id, 'qty' => 50, 'created_at' => now(), 'updated_at' => now()]);
        }
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $bar->id, 'stock_item_id' => $gin->id, 'qty' => 500, 'unit_cost_cents' => 10, 'type' => 'receipt']);
        $svc = app(InventoryDashboardService::class);
        $list = $svc->eightySix([$site->id]);
        $this->assertSame([['site_id' => $site->id, 'item' => 'GT', 'missing' => ['Tonic']]], $list);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $bar->id, 'stock_item_id' => $tonic->id, 'qty' => 500, 'unit_cost_cents' => 5, 'type' => 'receipt']);
        $this->assertSame([], $svc->eightySix([$site->id]));
    }

    public function test_tiles_count_expired_batches_and_storages_without_custody(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $main = CostingService::defaultStorage($site->id);
        $milk = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l', 'tracks_batches' => true]);
        BatchService::with(['batch_no' => 'OLD', 'expiry_date' => now()->subDay()->toDateString()], fn () => StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $milk->id, 'qty' => 5, 'unit_cost_cents' => 100, 'type' => 'receipt']));
        $t = app(InventoryDashboardService::class)->tiles($m, $site->id);
        $this->assertSame(1, $t['expired']);
        $this->assertGreaterThanOrEqual(1, $t['noCustody']);
        $this->assertSame(0, $t['needDecision']);
    }
}
