<?php

namespace Tests\Feature;

use App\Models\AllergenGroup;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Services\ItemMasterService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14b: dated recipe versions, production recipes, cost, allergens, nutrition, where used. */
class RecipeVersionsTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function stock(string $code, string $unit = 'kg', array $extra = []): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => $unit] + $extra);
    }

    private function sell(string $token, int $id, string $day, string $sku, int $qty): void
    {
        $at = $day.'T10:00:00Z';
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [['event_id' => "order.closed:$id", 'type' => 'order.closed', 'occurred_at' => $at, 'payload' => ['order_id' => $id, 'order_type' => 'table', 'closed_at' => $at, 'currency' => 'KES', 'total_cents' => 100, 'subtotal_cents' => 100,
            'lines' => [['name' => ucfirst($sku), 'sku' => $sku, 'category' => 'Drinks', 'size' => null, 'qty' => $qty, 'unit_price_cents' => 100, 'total_cents' => 100 * $qty]]]]]], $this->bearer($token))->assertOk();
    }

    public function test_a_new_version_applies_from_its_date_and_history_keeps_the_old_one(): void
    {
        $o = $this->user('manager');
        [, $token] = $this->site('AAA');
        $milk = $this->stock('MILK', 'l');
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $past = now()->subDays(3)->toDateString();
        $eff = now()->addDays(2)->toDateString();
        $later = now()->addDays(5)->toDateString();
        $svc = app(RecipeService::class);
        $this->sell($token, 1, $past, 'latte', 1);
        $this->sell($token, 2, $later, 'latte', 1);
        $svc->save($o, 'latte', 'MILK, 0.3');
        $this->assertSame(RecipeService::BEGINNING, RecipeVersion::first()->effective_from->toDateString());   // a first recipe covers past sales
        $svc->save($o, 'latte', 'MILK, 0.5', $eff, 'Bigger cup');
        $this->assertSame(2, RecipeVersion::count());
        $this->assertSame('MILK, 0.3', $svc->toText('latte'));                     // today still the old one
        $this->assertSame('MILK, 0.5', $svc->toText('latte', $later));
        $this->assertEquals(0.3, collect($svc->usage($o, $past, $past, null)['rows'])->keyBy('code')['MILK']['theoretical']);
        $this->assertEquals(0.5, collect($svc->usage($o, $later, $later, null)['rows'])->keyBy('code')['MILK']['theoretical']);
        $this->assertDatabaseHas('audit_log', ['action' => 'recipe.save', 'reason' => 'Bigger cup']);
    }

    public function test_version_rules(): void
    {
        $o = $this->user('manager');
        $this->stock('MILK', 'l');
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $svc = app(RecipeService::class);
        $svc->save($o, 'latte', 'MILK, 0.3');
        $svc->save($o, 'latte', 'MILK, 0.3');                                       // same text, nothing new
        $this->assertSame(1, RecipeVersion::count());
        $svc->save($o, 'latte', 'MILK, 0.4');                                       // today
        $svc->save($o, 'latte', 'MILK, 0.45');                                      // same day: replaces
        $this->assertSame(2, RecipeVersion::count());
        $this->assertSame('MILK, 0.45', $svc->toText('latte'));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($o, 'latte', 'MILK, 1', now()->subDay()->toDateString())));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($o, 'latte', 'MILK, 1', '2026-13-45')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('viewer'), 'latte', 'MILK, 1')));
        $this->assertSame(2, RecipeVersion::count());
    }

    public function test_production_recipes_need_a_semi_finished_item_a_yield_and_no_loops(): void
    {
        $o = $this->user('manager');
        $im = app(ItemMasterService::class);
        $flour = $this->stock('FLOUR');
        $dough = $this->stock('DOUGH', 'kg', ['item_type' => 'semi_finished']);
        $bread = $this->stock('BREAD', 'kg', ['item_type' => 'semi_finished']);
        $svc = app(RecipeService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $flour, 'DOUGH, 1', 1)));            // not semi-finished
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $dough, 'FLOUR, 1', 0)));            // yield
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $dough, '', 1)));                    // no lines
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $dough, 'FLOUR, 1, Large', 1)));     // no sizes
        $this->assertSame(1, $svc->saveStock($o, $dough, 'FLOUR, 1', 1.5));
        $this->assertSame(1, $svc->saveStock($o, $bread, 'DOUGH, 2', 1.8));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $dough, 'BREAD, 1', 1)));            // dough -> bread -> dough
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveStock($o, $dough, 'DOUGH, 1', 1)));
        $this->assertSame([['kind' => 'Semi-finished', 'key' => (string) $bread->id, 'label' => 'Bread', 'qty' => 2.0, 'size' => null]], $svc->whereUsed($dough->id));
    }

    public function test_cost_allergens_nutrition_and_net_weight_flow_through_semi_finished_items(): void
    {
        $o = $this->user('manager');
        $nuts = AllergenGroup::create(['name' => 'Nuts']);
        $gluten = AllergenGroup::create(['name' => 'Gluten']);
        $flour = $this->stock('FLOUR', 'kg', ['estimated_cost_cents' => 100, 'allergen_ids' => [$gluten->id], 'cold_loss_pct' => 10]);
        $this->assertNotNull(app(ItemMasterService::class)->extras($flour, ['nutrition_kcal' => '364', 'nutrition_protein' => '10', 'nutrition_fat' => '1', 'nutrition_carb' => '76'])['nutrition']);
        $flour->update(app(ItemMasterService::class)->extras($flour, ['nutrition_kcal' => '364', 'nutrition_protein' => '10', 'nutrition_fat' => '1', 'nutrition_carb' => '76']));
        $almond = $this->stock('ALMOND', 'kg', ['estimated_cost_cents' => 1000, 'allergen_ids' => [$nuts->id]]);
        $dough = $this->stock('DOUGH', 'kg', ['item_type' => 'semi_finished']);
        $this->entry($o, 'item', ['code' => 'cake', 'name' => 'Cake']);
        $svc = app(RecipeService::class);
        $svc->saveStock($o, $dough, 'FLOUR, 1', 2);                    // 1 kg flour makes 2 kg dough: 50c per kg
        $svc->save($o, 'cake', "DOUGH, 0.4\nALMOND, 0.1");
        $d = $svc->derive('cake');
        $this->assertEquals(20 + 100, $d['cost']);                       // 0.4 kg dough at 50c + 0.1 kg almonds at 1000c
        $this->assertTrue($d['complete']);
        $this->assertSame(['Gluten', 'Nuts'], $d['allergens']);          // gluten arrives through the dough
        $this->assertNull($d['kcal']);                                   // almonds have no nutrition values yet
        $facts = $svc->stockFacts($dough);
        $this->assertEqualsWithDelta(364 * 1000 / 100 / 2, $facts['kcal'], 0.001);   // per kg of dough: half the flour's per kg
        $f = $svc->facts([(object) ['stock_item_id' => $flour->id, 'qty' => 1.0, 'size' => null]], 1.0, null);
        $this->assertEquals(900.0, $f['net_g']);                         // 1 kg less 10% cold loss
        $this->assertNull($svc->derive('missing'));
    }

    public function test_where_used_lists_only_recipes_in_force_today(): void
    {
        $o = $this->user('manager');
        $milk = $this->stock('MILK', 'l');
        $beans = $this->stock('BEANS');
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $svc = app(RecipeService::class);
        $svc->save($o, 'latte', 'MILK, 0.3');
        $svc->save($o, 'latte', 'BEANS, 0.02', now()->addDays(3)->toDateString());   // scheduled: milk is still the recipe today
        $this->assertCount(1, $svc->whereUsed($milk->id));
        $this->assertSame('Latte', $svc->whereUsed($milk->id)[0]['label']);
        $this->assertSame([], $svc->whereUsed($beans->id));
    }

    public function test_pages_render_and_are_guarded(): void
    {
        $o = $this->user('owner');
        $this->stock('MILK', 'l');
        $dough = $this->stock('DOUGH', 'kg', ['item_type' => 'semi_finished']);
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $this->actingAs($o)->get(route('recipes.index'))->assertOk()->assertSee('Dough');
        $this->get(route('recipes.stock', $dough))->assertOk();
        $this->post(route('recipes.stock.save', $dough), ['recipe' => 'MILK, 1', 'yield' => '2', 'reason' => 'First'])->assertRedirect();
        $this->post(route('recipes.stock.save', $dough), ['recipe' => 'MILK, 1', 'yield' => '0'])->assertSessionHasErrors('form');
        $this->get(route('recipes.stock', $dough))->assertOk()->assertSee('First');
        $this->get(route('recipes.where_used', ['item' => StockItem::where('code', 'MILK')->value('id')]))->assertOk()->assertSee('Dough');
        $this->post(route('recipes.save', 'latte'), ['recipe' => 'MILK, 0.2', 'reason' => 'x'])->assertRedirect();
        $this->get(route('recipes.edit', 'latte'))->assertOk()->assertSee('Cost');
        $v = $this->user('viewer');
        $this->actingAs($v)->get(route('recipes.where_used'))->assertForbidden();
        $this->actingAs($v)->post(route('recipes.stock.save', $dough), ['recipe' => 'MILK, 9', 'yield' => '1'])->assertForbidden();
    }
}
