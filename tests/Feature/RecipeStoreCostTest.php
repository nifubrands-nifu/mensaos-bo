<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\StockItem;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use App\Services\StorageService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Written but never executed in the build environment: a menu item is costed at each store's own stock cost, without what that store leaves out. */
class RecipeStoreCostTest extends TestCase
{
    public function test_one_portion_is_costed_per_store_with_its_own_costs_and_without_ingredients_it_does_not_use(): void
    {
        $m = $this->user('manager');
        [$a] = $this->site('AAA');
        $b = Site::create(['code' => 'BBB', 'name' => 'Site BBB', 'timezone' => 'UTC', 'currency' => 'KES', 'is_active' => true]);
        $stock = fn ($code) => app(PurchasingService::class)->saveStockItem($m, null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => 'kg']);
        $beef = $stock('BEEF');
        $bun = $stock('BUNS');
        $this->entry($m, 'item', ['code' => 'burger', 'name' => 'Burger']);
        $svc = app(RecipeService::class);
        $svc->save($m, 'burger', "BEEF, 0.2\nBUNS, 1");
        $store = fn (Site $s, int $cost) => tap(app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'S'.$s->id, 'name' => 'Store', 'kind' => 'kitchen', 'purpose' => 'revenue']), function ($st) use ($beef, $bun, $cost) {
            DB::table('stock_balances')->insert([['storage_id' => $st->id, 'stock_item_id' => $beef->id, 'qty' => 10, 'avg_cost' => $cost], ['storage_id' => $st->id, 'stock_item_id' => $bun->id, 'qty' => 10, 'avg_cost' => 10]]);
        });
        $store($a, 1000);   // beef 1000 cents per kg here
        $store($b, 2000);   // and 2000 there
        $this->assertEqualsWithDelta(0.2 * 1000 + 10, $svc->deriveAt($a->id, 'burger')['cost'], 0.01);
        $this->assertEqualsWithDelta(0.2 * 2000 + 10, $svc->deriveAt($b->id, 'burger')['cost'], 0.01);
        // site B does not use the buns
        $svc->saveStoreRules($m, 'burger', [$b->id => ['off' => [$bun->id]]]);
        $this->assertEqualsWithDelta(0.2 * 2000, $svc->deriveAt($b->id, 'burger')['cost'], 0.01);
        $this->assertEqualsWithDelta(0.2 * 1000 + 10, $svc->deriveAt($a->id, 'burger')['cost'], 0.01, 'site A is unchanged');
    }
}
