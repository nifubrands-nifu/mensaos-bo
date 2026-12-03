<?php

namespace Tests\Feature;

use App\Models\RecipeLine;
use App\Models\StockLedger;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12c: recipes and theoretical usage. */
class RecipeTest extends TestCase
{
    private function world(): array
    {
        $o = $this->user('manager');
        [$site, $token] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $milk = $p->saveStockItem($o, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l']);
        $beans = $p->saveStockItem($o, null, ['code' => 'BEANS', 'name' => 'Beans', 'unit' => 'kg']);
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $this->entry($o, 'item', ['code' => 'tea', 'name' => 'Tea']);
        $sale = fn ($id, $lines) => ['event_id' => "order.closed:$id", 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => ['order_id' => $id, 'order_type' => 'table', 'closed_at' => '2026-11-02T10:00:00Z', 'currency' => 'KES', 'total_cents' => 100, 'subtotal_cents' => 100, 'lines' => $lines]];
        $l = fn ($sku, $name, $size, $qty) => ['name' => $name, 'sku' => $sku, 'category' => 'Drinks', 'size' => $size, 'qty' => $qty, 'unit_price_cents' => 100, 'total_cents' => 100 * $qty];
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [
            $sale(1, [$l('latte', 'Latte', 'Large', 2), $l('latte', 'Latte', 'Small', 1), $l('tea', 'Tea', null, 3)]),
        ]], $this->bearer($token))->assertOk();

        return [$o, $site, $milk, $beans];
    }

    public function test_recipe_text_is_validated_saved_and_audited(): void
    {
        [$o] = $this->world();
        $svc = app(RecipeService::class);
        $this->assertSame(2, $svc->save($o, 'LATTE', "milk, 0.3, Large\nMILK, 0.2, Small\n# comment"));
        $this->assertSame("MILK, 0.3, Large\nMILK, 0.2, Small", $svc->toText('latte'));
        foreach (["NOPE, 1", "MILK", "MILK, 0", "MILK, abc", "MILK, 1\nMILK, 2"] as $bad) {
            try {
                $svc->save($o, 'latte', $bad);
                $this->fail("accepted: $bad");
            } catch (ValidationException) {
                $this->assertSame(2, RecipeLine::count());   // a refused save changes nothing
            }
        }
        try {
            $svc->save($o, 'ghost', 'MILK, 1');
            $this->fail('unknown item');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseHas('audit_log', ['action' => 'recipe.save', 'entity_id' => 'LATTE']);
    }

    public function test_theoretical_usage_follows_sizes_and_reports_coverage_and_recorded_movements(): void
    {
        [$o, $site, $milk, $beans] = $this->world();
        $svc = app(RecipeService::class);
        $svc->save($o, 'latte', "MILK, 0.3, Large\nMILK, 0.2, Small\nBEANS, 0.018");
        $r = $svc->usage($o, '2026-11-02', '2026-11-02', null);
        $rows = collect($r['rows'])->keyBy('code');
        $this->assertEquals(0.8, $rows['MILK']['theoretical']);     // 2×0.3 + 1×0.2
        $this->assertEquals(0.054, $rows['BEANS']['theoretical']);  // 3 lattes × 0.018
        $this->assertSame([['sku' => 'tea', 'name' => 'Tea', 'qty' => 3.0]], $r['uncovered']);   // sold, no recipe

        // outside the dates nothing is theoretical
        $this->assertSame([], $svc->usage($o, '2026-11-03', '2026-11-03', null)['rows']);

        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $milk->id, 'qty' => 10, 'type' => 'receipt']);
        app(PurchasingService::class)->move($o, $site->id, $milk->id, 'waste', '1.5', 'Spoilt');
        $rows = collect($svc->usage($o, '2026-01-01', '2030-12-31', null)['rows'])->keyBy('code');
        $this->assertEquals(1.5, $rows['MILK']['waste']);
        $this->assertEquals(10, $rows['MILK']['received']);
        $this->assertEquals(8.5, $rows['MILK']['on_hand']);
    }

    public function test_usage_respects_site_scope(): void
    {
        [$o, $site] = $this->world();
        app(RecipeService::class)->save($o, 'latte', 'MILK, 0.3');
        [$other] = $this->site('BBB');
        $m = $this->user('manager', ['all_sites' => false]);
        $m->sites()->sync([$other->id]);
        $this->assertSame([], app(RecipeService::class)->usage($m, '2026-11-02', '2026-11-02', null)['rows']);
        $this->assertSame([], app(RecipeService::class)->usage($m, '2026-11-02', '2026-11-02', null)['uncovered']);
    }

    public function test_the_screens_and_permissions(): void
    {
        [$o] = $this->world();
        $this->actingAs($o)->get(route('recipes.index'))->assertOk()->assertSee('Latte');
        $this->get(route('recipes.edit', 'latte'))->assertOk();
        $this->post(route('recipes.save', 'latte'), ['recipe' => 'MILK, 0.25'])->assertRedirect();
        $this->post(route('recipes.save', 'latte'), ['recipe' => 'GHOST, 1'])->assertSessionHasErrors('form');
        $this->get(route('recipes.usage', ['from' => '2026-11-02', 'to' => '2026-11-02']))->assertOk()->assertSee('Milk');
        $acct = $this->user('accountant');
        $this->actingAs($acct)->get(route('recipes.usage'))->assertOk();
        $this->actingAs($acct)->post(route('recipes.save', 'latte'), ['recipe' => 'MILK, 9'])->assertForbidden();
        $this->actingAs($this->user('viewer'))->get(route('recipes.index'))->assertForbidden();
    }
}
