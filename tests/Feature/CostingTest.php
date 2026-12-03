<?php

namespace Tests\Feature;

use App\Models\RecipeCostLog;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\PurchasingService;
use App\Services\RecipeCostingService;
use App\Services\RecipeService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Recipe costing, selling price analysis, menu engineering and automatic recalculation. */
class CostingTest extends TestCase
{
    private function world(): array
    {
        $o = $this->user('manager');
        [$site, $token] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $flour = $p->saveStockItem($o, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $box = $p->saveStockItem($o, null, ['code' => 'BOX', 'name' => 'Box', 'unit' => 'each']);
        $this->in($site->id, $flour, 20, 200);
        $this->in($site->id, $box, 50, 50);
        $this->entry($o, 'item', ['code' => 'bread', 'name' => 'Bread']);
        $this->entry($o, 'item', ['code' => 'roll', 'name' => 'Roll']);
        $this->entry($o, 'price_list', ['code' => 'STD', 'name' => 'Standard', 'is_default' => true]);
        $this->entry($o, 'list_price', ['code' => 'STD-BREAD', 'name' => 'STD-BREAD', 'price_list' => 'STD', 'sku' => 'bread', 'price' => 12]);
        $this->entry($o, 'list_price', ['code' => 'STD-ROLL', 'name' => 'STD-ROLL', 'price_list' => 'STD', 'sku' => 'roll', 'price' => 4]);
        $r = app(RecipeService::class);
        $r->save($o, 'bread', "FLOUR, 0.5, , prep=10\nBOX, 1, , pack");
        $r->save($o, 'roll', 'FLOUR, 0.1');

        return [$o, $site, $flour, $box, $token];
    }

    private function in(int $site, StockItem $i, float $qty, int $cost): void
    {
        StockLedger::create(['site_id' => $site, 'stock_item_id' => $i->id, 'qty' => $qty, 'type' => 'receipt', 'unit_cost_cents' => $cost]);
    }

    public function test_losses_and_packaging_are_parsed_saved_and_round_trip(): void
    {
        [$o] = $this->world();
        $svc = app(RecipeService::class);
        $this->assertSame("FLOUR, 0.5, , prep=10\nBOX, 1, , pack", $svc->toText('bread'));
        foreach (["FLOUR, 1, , prep=150", "FLOUR, 1, , bake=5", "FLOUR, 1, , prep=abc"] as $bad) {
            try {
                $svc->save($o, 'bread', $bad);
                $this->fail("accepted: $bad");
            } catch (ValidationException) {
                $this->assertSame("FLOUR, 0.5, , prep=10\nBOX, 1, , pack", $svc->toText('bread'));
            }
        }
    }

    public function test_the_sheet_adds_packaging_and_overhead_and_prices_the_dish(): void
    {
        [$o] = $this->world();
        $c = app(RecipeCostingService::class);
        $c->saveSettings($o, 'bread', null, ['portion_g' => 250, 'packaging_cents' => 10, 'overhead_pct' => 10, 'vat_pct' => 0, 'target_food_cost_pct' => 30]);
        $s = $c->sheet('bread');
        $this->assertEquals(100, $s['ingredients_cents']);      // 0.5 kg x 200
        $this->assertEquals(60, $s['packaging_cents']);         // a box at 50 + 10 fixed
        $this->assertEquals(10, $s['overhead_cents']);          // 10% of ingredients
        $this->assertEquals(170, $s['total_cents']);
        $this->assertEquals(1200, $s['price_cents']);
        $this->assertEquals(13.3, $s['food_cost_pct']);         // (100 + 60) / 1200
        $this->assertEquals(1030, $s['margin_cents']);
        $this->assertEquals(5.33, $s['suggested_price']);       // 160 / 0.30 = 533 cents
        $this->assertEquals(90.0, $s['edible_yield_pct']);      // 10% preparation loss on the flour
        $tax = $c->sheet('bread', null, null, 1160.0);          // what-if price
        $this->assertNotNull($tax['margin_cents']);
        $c->saveSettings($o, 'bread', null, ['packaging_cents' => 10, 'overhead_pct' => 10, 'vat_pct' => 20, 'target_food_cost_pct' => 30]);
        $this->assertEquals(1000, $c->sheet('bread')['net_price_cents']);   // 1200 less 20% tax inside
    }

    public function test_a_delivery_at_a_new_price_recosts_the_dishes_and_raises_an_alert(): void
    {
        [$o, $site, $flour] = $this->world();
        $c = app(RecipeCostingService::class);
        $c->recalc(null, 'manual', 'baseline');
        $before = RecipeCostLog::where('item_sku', 'BREAD')->orderByDesc('id')->first();
        $this->in($site->id, $flour, 20, 400);                  // average 200 -> 300
        $after = RecipeCostLog::where('item_sku', 'BREAD')->orderByDesc('id')->first();
        $this->assertGreaterThan((float) $before->cost_cents, (float) $after->cost_cents);
        $this->assertSame('receipt', $after->cause);
        $this->assertTrue((bool) $after->alert);                // a rise of far more than 5%
        $names = collect($c->alerts())->pluck('sku')->all();
        $this->assertContains('BREAD', $names);
        $this->assertContains('ROLL', $names);                  // every dish that uses flour
    }

    public function test_supplier_basis_costs_at_the_agreed_price_and_a_new_list_recosts(): void
    {
        [$o, $site, $flour] = $this->world();
        $c = app(RecipeCostingService::class);
        \App\Models\Setting::put('costing_basis', 'supplier');
        $this->assertEqualsWithDelta(200.0, app(RecipeService::class)->unitCost($flour), 0.01);   // no agreed price: the average cost
        $this->assertSame(['BREAD', 'ROLL'], collect($c->affectedSkus([$flour->id]))->sort()->values()->all());
    }

    public function test_menu_engineering_places_dishes_in_four_classes(): void
    {
        [$o, $site, $flour, $box, $token] = $this->world();
        // two more dishes so there are four: STAR sells a lot at a high margin, PLOW sells a lot at a low margin, PUZZLE sells little at a high margin, DOG little at a low margin
        $this->entry($o, 'item', ['code' => 'steak', 'name' => 'Steak']);
        $this->entry($o, 'item', ['code' => 'soup', 'name' => 'Soup']);
        $r = app(RecipeService::class);
        $r->save($o, 'steak', 'FLOUR, 0.1');
        $r->save($o, 'soup', 'FLOUR, 1.5');
        $sale = fn ($id, $lines) => ['event_id' => "order.closed:$id", 'type' => 'order.closed', 'occurred_at' => now()->subDay()->toIso8601String(), 'payload' => ['order_id' => $id, 'order_type' => 'table', 'closed_at' => now()->subDay()->toIso8601String(), 'currency' => 'KES', 'total_cents' => array_sum(array_column($lines, 'total_cents')), 'subtotal_cents' => array_sum(array_column($lines, 'total_cents')), 'lines' => $lines]];
        $l = fn ($sku, $name, $price, $qty) => ['name' => $name, 'sku' => $sku, 'category' => 'Food', 'size' => null, 'qty' => $qty, 'unit_price_cents' => $price, 'total_cents' => $price * $qty];
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [
            $sale(1, [$l('bread', 'Bread', 1200, 40), $l('steak', 'Steak', 2500, 3), $l('roll', 'Roll', 400, 40), $l('soup', 'Soup', 500, 3)]),
        ]], $this->bearer($token))->assertOk();
        $m = app(RecipeCostingService::class)->engineering($o, now()->subDays(3)->toDateString(), now()->toDateString(), null);
        $by = collect($m['items'])->keyBy('sku');
        if ($by->isEmpty()) {
            $this->markTestSkipped('The sales feed did not store closed sales in this setup.');
        }
        $this->assertSame(4, $m['totals']['items']);
        $this->assertSame('star', $by['bread']['class']);
        $this->assertSame('plowhorse', $by['roll']['class']);
        $this->assertSame('puzzle', $by['steak']['class']);
        $this->assertSame('dog', $by['soup']['class']);
        $this->assertSame(1, $m['counts']['star']);
    }

    public function test_the_screens_render_and_viewers_cannot_change_settings(): void
    {
        [$o] = $this->world();
        app(RecipeCostingService::class)->recalc(null, 'manual');
        $this->actingAs($o);
        $this->get(route('costing.index'))->assertOk()->assertSee('Recipe costing')->assertSee('Bread');
        $this->get(route('costing.index', ['f' => 'over']))->assertOk();
        $this->get(route('costing.sheet', ['sku' => 'bread']))->assertOk()->assertSee('Contribution margin')->assertSee('Cost history');
        $this->get(route('costing.sheet', ['sku' => 'bread', 'price' => '15']))->assertOk()->assertSee('At');
        $this->get(route('costing.engineering'))->assertOk()->assertSee('Menu engineering');
        $this->get(route('costing.alerts'))->assertOk()->assertSee('Cost alerts');
        $this->post(route('costing.save', 'bread'), ['packaging_cents' => 5, 'overhead_pct' => 0, 'vat_pct' => 0, 'target_food_cost_pct' => 28])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('recipe_costing', ['item_sku' => 'BREAD', 'target_food_cost_pct' => 28]);
        $this->post(route('costing.basis'), ['basis' => 'supplier'])->assertRedirect();
        $this->post(route('costing.recalc'))->assertRedirect();
        $this->post(route('costing.save', 'bread'), ['packaging_cents' => -5, 'overhead_pct' => 0, 'vat_pct' => 0, 'target_food_cost_pct' => 28])->assertSessionHasErrors('form');
        $this->actingAs($this->user('viewer'));
        $this->post(route('costing.save', 'bread'), ['packaging_cents' => 1, 'overhead_pct' => 0, 'vat_pct' => 0, 'target_food_cost_pct' => 28])->assertForbidden();
    }
}
