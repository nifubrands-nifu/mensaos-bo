<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\MenuPricingService;
use App\Services\PriceListService;
use App\Services\PurchasingService;
use App\Services\RecipeCostingService;
use App\Services\RecipeService;
use Tests\TestCase;

/** Menu pricing tree, bulk price changes and the food cost simulator. */
class MenuPricingTest extends TestCase
{
    private function world(): array
    {
        $o = $this->user('manager');
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $flour = $p->saveStockItem($o, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $box = $p->saveStockItem($o, null, ['code' => 'BOX', 'name' => 'Box', 'unit' => 'each']);
        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $flour->id, 'qty' => 20, 'type' => 'receipt', 'unit_cost_cents' => 200]);
        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $box->id, 'qty' => 50, 'type' => 'receipt', 'unit_cost_cents' => 50]);
        $this->entry($o, 'item', ['code' => 'bread', 'name' => 'Bread']);
        $this->entry($o, 'item', ['code' => 'roll', 'name' => 'Roll']);
        $this->entry($o, 'price_list', ['code' => 'STD', 'name' => 'Standard', 'is_default' => true]);
        $this->entry($o, 'list_price', ['code' => 'STD-BREAD', 'name' => 'STD-BREAD', 'price_list' => 'STD', 'sku' => 'bread', 'price' => 12]);
        $this->entry($o, 'list_price', ['code' => 'STD-ROLL', 'name' => 'STD-ROLL', 'price_list' => 'STD', 'sku' => 'roll', 'price' => 4]);
        $r = app(RecipeService::class);
        $r->save($o, 'bread', "FLOUR, 0.5\nBOX, 1, , pack");
        $r->save($o, 'roll', 'FLOUR, 0.1');
        $c = app(RecipeCostingService::class);
        foreach (['bread', 'roll'] as $sku) {
            $c->saveSettings($o, $sku, null, ['packaging_cents' => 0, 'overhead_pct' => 0, 'vat_pct' => 0, 'target_food_cost_pct' => 30]);
        }

        return [$o, ConfigEntry::where('entity', 'price_list')->where('code', 'STD')->firstOrFail(), $flour];
    }

    private function row(array $rows, string $sku): array
    {
        return collect($rows)->first(fn ($r) => strcasecmp($r['sku'], $sku) === 0);
    }

    public function test_every_menu_item_shows_cost_food_cost_markup_and_profit(): void
    {
        [, $list] = $this->world();
        $svc = app(MenuPricingService::class);
        $b = $this->row($svc->rows($list), 'bread');
        $this->assertEquals(150, $b['food_cents']);            // flour 0.5 kg x 2.00 + a box at 0.50
        $this->assertEquals(1200, $b['price_cents']);
        $this->assertEquals(12.5, $b['food_pct']);
        $this->assertEquals(1050, $b['markup_cents']);
        $this->assertEquals(700.0, $b['markup_pct']);
        $this->assertEquals(1050, $b['profit_cents']);
        $t = $svc->tree($svc->rows($list));
        $this->assertSame(2, $t['all']['items']);
        $this->assertCount(2, $t['tree'][0]['rows']);           // neither is in a category yet
    }

    public function test_the_simulator_shows_the_effect_and_the_prices_each_policy_needs(): void
    {
        [, $list] = $this->world();
        $svc = app(MenuPricingService::class);
        $keep = $this->row($svc->simulate($list, ['global_pct' => 100, 'policy' => 'keep'])['rows'], 'bread');
        $this->assertEquals(300, $keep['after']['food_cents']);
        $this->assertEquals(25.0, $keep['after']['food_pct']);
        $this->assertFalse($keep['changed']);
        $this->assertEquals(1200, $keep['after']['price_cents']);
        $hold = $this->row($svc->simulate($list, ['global_pct' => 100, 'policy' => 'hold_pct'])['rows'], 'bread');
        $this->assertEquals(2400, $hold['after']['price_cents']);
        $this->assertEquals(12.5, $hold['after']['food_pct']);
        $this->assertTrue($hold['changed']);
        $mk = $this->row($svc->simulate($list, ['global_pct' => 100, 'policy' => 'hold_markup'])['rows'], 'bread');
        $this->assertEquals(2400, $mk['after']['price_cents']);
        $tg = $this->row($svc->simulate($list, ['global_pct' => 100, 'policy' => 'target', 'target_pct' => 30])['rows'], 'bread');
        $this->assertEquals(1000, $tg['after']['price_cents']);
        $rd = $this->row($svc->simulate($list, ['global_pct' => 100, 'policy' => 'hold_pct', 'round' => 5])['rows'], 'bread');
        $this->assertEquals(2500, $rd['after']['price_cents']);   // 24.00 rounded up to a multiple of 5
    }

    public function test_one_ingredient_can_change_alone_and_real_costs_are_untouched(): void
    {
        [, $list, $flour] = $this->world();
        $svc = app(MenuPricingService::class);
        $r = $svc->simulate($list, ['pick' => [0 => $flour->id], 'pct' => [0 => 50], 'policy' => 'keep']);
        $this->assertEquals(200, $this->row($r['rows'], 'bread')['after']['food_cents']);   // flour 0.5 x 3.00 + box 0.50
        $this->assertEquals(150, $this->row($r['rows'], 'bread')['before']['food_cents']);
        $this->assertEquals(150, $this->row($svc->rows($list), 'bread')['food_cents']);     // nothing was changed for real
    }

    public function test_bad_simulator_input_is_refused(): void
    {
        [, $list] = $this->world();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(MenuPricingService::class)->simulate($list, ['global_pct' => 900]);
    }

    public function test_bulk_change_touches_only_the_chosen_items(): void
    {
        [$o, $list] = $this->world();
        $res = app(PriceListService::class)->bulk($o, $list, ['mode' => 'percent', 'value' => 10, 'round' => 'none', 'exact' => ['bread|']], true);
        $this->assertCount(1, $res['changes']);
        $rows = collect(app(MenuPricingService::class)->rows($list));
        $this->assertEquals(1320, $rows->first(fn ($r) => strcasecmp($r['sku'], 'bread') === 0)['price_cents']);
        $this->assertEquals(400, $rows->first(fn ($r) => strcasecmp($r['sku'], 'roll') === 0)['price_cents']);
    }

    public function test_simulated_prices_can_be_put_on_the_price_list(): void
    {
        [$o, $list] = $this->world();
        $svc = app(MenuPricingService::class);
        $this->assertSame(1, $svc->applyPrices($o, $list, ['bread|' => 24.0], 'test'));
        $this->assertEquals(2400, $this->row($svc->rows($list), 'bread')['price_cents']);
        $this->assertEquals(400, $this->row($svc->rows($list), 'roll')['price_cents']);
    }

    public function test_the_pages_open(): void
    {
        [, $list] = $this->world();
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('menupricing.tree'))->assertOk()->assertSee('Bread')->assertSee('Theoretical profit');
        $this->actingAs($o)->get(route('menupricing.simulator', ['list' => $list->code, 'run' => 1, 'sim' => ['global_pct' => 10, 'policy' => 'hold_pct']]))->assertOk()->assertSee('affected');
        $this->actingAs($o)->post(route('menupricing.bulk'), ['list' => $list->code, 'pick' => ['bread|'], 'bulk' => ['mode' => 'percent', 'value' => 5, 'round' => 'none'], 'do' => 'preview'])->assertOk()->assertSee('Nothing has been saved yet');
    }
}
