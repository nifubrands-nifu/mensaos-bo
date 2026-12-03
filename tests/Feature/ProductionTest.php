<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\CostingService;
use App\Services\ProductionService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14b: production, cooking, apportion, substitution. */
class ProductionTest extends TestCase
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

    private function in(int $site, StockItem $i, float $qty, ?int $cost): void
    {
        StockLedger::create(['site_id' => $site, 'stock_item_id' => $i->id, 'qty' => $qty, 'type' => 'receipt', 'unit_cost_cents' => $cost]);
    }

    private function bal(int $site, StockItem $i): array
    {
        $b = StockBalance::where('storage_id', CostingService::defaultStorage($site)->id)->where('stock_item_id', $i->id)->first();

        return [(float) ($b->qty ?? 0), (float) ($b->avg_cost ?? 0)];
    }

    private function world(): array
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $flour = $this->stock('FLOUR');
        $water = $this->stock('WATER', 'l');
        $dough = $this->stock('DOUGH', 'kg', ['item_type' => 'semi_finished']);
        app(RecipeService::class)->saveStock($o, $dough, "FLOUR, 1\nWATER, 0.6", 1.5);   // a batch of 1 kg flour + 0.6 l water makes 1.5 kg
        $this->in($s->id, $flour, 10, 200);
        $this->in($s->id, $water, 10, 10);

        return [$o, $s, $flour, $water, $dough];
    }

    public function test_a_batch_uses_the_ingredients_and_costs_the_product(): void
    {
        [$o, $s, $flour, $water, $dough] = $this->world();
        $d = app(ProductionService::class)->produce($o, $s->id, null, $dough, 3, 'Morning prep');   // two batches
        $this->assertSame('posted', $d->status);
        $this->assertEquals(8, $this->bal($s->id, $flour)[0]);
        $this->assertEquals(8.8, $this->bal($s->id, $water)[0]);
        [$q, $avg] = $this->bal($s->id, $dough);
        $this->assertEquals(3, $q);
        $this->assertEqualsWithDelta((2 * 200 + 1.2 * 10) / 3, $avg, 0.6);          // total cost / quantity made
        $this->assertCount(3, $d->lines);
        $this->assertDatabaseHas('audit_log', ['action' => 'production.post', 'entity_id' => (string) $d->id]);
    }

    public function test_production_refusals(): void
    {
        [$o, $s, $flour, , $dough] = $this->world();
        $p = app(ProductionService::class);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->produce($o, $s->id, null, $dough, 30)));        // needs 20 kg flour
        $this->assertEquals(10, $this->bal($s->id, $flour)[0]);                                              // nothing moved
        $this->assertSame(0, ProductionOrder::count());
        $other = $this->stock('SAUCE', 'kg', ['item_type' => 'semi_finished']);
        $this->assertSame('NO_RECIPE', $this->code(fn () => $p->produce($o, $s->id, null, $other, 1)));
        $this->assertSame('INVALID', $this->code(fn () => $p->produce($o, $s->id, null, $dough, 0)));
        $this->assertSame('INVALID', $this->code(fn () => $p->produce($o, $s->id, 99999, $dough, 1)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $p->produce($this->user('viewer'), $s->id, null, $dough, 1)));
        [$b] = $this->site('BBB');
        $local = $this->user('manager', ['all_sites' => false]);
        $local->sites()->sync([$b->id]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $p->produce($local, $s->id, null, $dough, 1)));
    }

    public function test_the_same_token_posts_once(): void
    {
        [$o, $s, $flour, , $dough] = $this->world();
        $p = app(ProductionService::class);
        $a = $p->produce($o, $s->id, null, $dough, 1.5, null, 'prd:abc');
        $b = $p->produce($o, $s->id, null, $dough, 1.5, null, 'prd:abc');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, ProductionOrder::count());
        $this->assertEquals(9, $this->bal($s->id, $flour)[0]);
    }

    public function test_void_puts_everything_back_once_and_only_while_the_product_is_there(): void
    {
        [$o, $s, $flour, $water, $dough] = $this->world();
        $p = app(ProductionService::class);
        $d = $p->produce($o, $s->id, null, $dough, 1.5);
        $this->assertSame('INVALID', $this->code(fn () => $p->void($o, $d, ' ')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $p->void($this->user('viewer'), $d, 'x')));
        $p->void($o, $d, 'Wrong batch');
        $this->assertEquals(10, $this->bal($s->id, $flour)[0]);
        $this->assertEquals(10, $this->bal($s->id, $water)[0]);
        $this->assertEquals(0, $this->bal($s->id, $dough)[0]);
        $this->assertEquals(200, $this->bal($s->id, $flour)[1]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $p->void($o, $d->refresh(), 'again')));
        $this->assertEquals(10, $this->bal($s->id, $flour)[0]);

        $d2 = $p->produce($o, $s->id, null, $dough, 1.5);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $dough->id, 'qty' => -1, 'type' => 'waste']);   // some was used
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->void($o, $d2, 'late')));
        $this->assertSame('posted', $d2->refresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'production.void', 'reason' => 'Wrong batch']);
    }

    public function test_cooking_moves_the_cost_to_the_cooked_item(): void
    {
        [$o, $s, $flour] = $this->world();
        $raw = $this->stock('RAWBEEF');
        $cooked = $this->stock('COOKEDBEEF');
        $this->in($s->id, $raw, 10, 1000);
        $p = app(ProductionService::class);
        $p->convert($o, 'cooking', $s->id, null, $raw, 10, [['stock_item_id' => $cooked->id, 'qty' => 7]]);
        $this->assertEquals(0, $this->bal($s->id, $raw)[0]);
        [$q, $avg] = $this->bal($s->id, $cooked);
        $this->assertEquals(7, $q);
        $this->assertEqualsWithDelta(10000 / 7, $avg, 1);                       // 30% lost, so each kg costs more
        $this->assertSame('INVALID', $this->code(fn () => $p->convert($o, 'cooking', $s->id, null, $cooked, 1, [['stock_item_id' => $cooked->id, 'qty' => 1]])));   // same item
        $this->assertSame('INVALID', $this->code(fn () => $p->convert($o, 'cooking', $s->id, null, $cooked, 1, [['stock_item_id' => $raw->id, 'qty' => 1], ['stock_item_id' => $flour->id, 'qty' => 1]])));
    }

    public function test_apportion_splits_cost_by_weight_or_by_shares(): void
    {
        [$o, $s] = $this->world();
        $carcass = $this->stock('CARCASS');
        $fillet = $this->stock('FILLET');
        $mince = $this->stock('MINCE');
        $this->in($s->id, $carcass, 20, 500);                                    // 10,000 in all
        $p = app(ProductionService::class);
        $p->convert($o, 'apportion', $s->id, null, $carcass, 10, [['stock_item_id' => $fillet->id, 'qty' => 2], ['stock_item_id' => $mince->id, 'qty' => 8]]);
        $this->assertEqualsWithDelta(500, $this->bal($s->id, $fillet)[1], 0.6);   // by weight: same cost per kg
        $this->assertEqualsWithDelta(500, $this->bal($s->id, $mince)[1], 0.6);
        $this->assertSame('INVALID', $this->code(fn () => $p->convert($o, 'apportion', $s->id, null, $carcass, 10, [['stock_item_id' => $fillet->id, 'qty' => 2, 'share' => 60], ['stock_item_id' => $mince->id, 'qty' => 8, 'share' => 30]], 'share')));   // 90
        $p->convert($o, 'apportion', $s->id, null, $carcass, 10, [['stock_item_id' => $fillet->id, 'qty' => 2, 'share' => 60], ['stock_item_id' => $mince->id, 'qty' => 8, 'share' => 40]], 'share');
        $this->assertEqualsWithDelta((500 * 2 + 1500 * 2) / 4, $this->bal($s->id, $fillet)[1], 1);   // 2 kg at 500 blended with 2 kg at 1500
        $this->assertSame('INVALID', $this->code(fn () => $p->convert($o, 'apportion', $s->id, null, $carcass, 1, [['stock_item_id' => $fillet->id, 'qty' => 1]])));   // needs two results
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->convert($o, 'apportion', $s->id, null, $carcass, 50, [['stock_item_id' => $fillet->id, 'qty' => 1], ['stock_item_id' => $mince->id, 'qty' => 1]])));
    }

    public function test_substitution_takes_the_replacement_out_and_shows_in_usage(): void
    {
        [$o, $s, $flour] = $this->world();
        $alt = $this->stock('WHOLEMEAL');
        $this->in($s->id, $alt, 5, 300);
        $p = app(ProductionService::class);
        $p->substitute($o, $s->id, null, $flour, $alt, 2, 2.5, 'Out of white flour');
        $this->assertEquals(2.5, $this->bal($s->id, $alt)[0]);
        $this->assertEquals(10, $this->bal($s->id, $flour)[0]);
        $rows = collect(app(RecipeService::class)->usage($o, '2000-01-01', '2100-01-01', null)['rows'])->keyBy('code');
        $this->assertEquals(2.5, $rows['WHOLEMEAL']['substituted']);
        $this->assertEquals(2, $rows['FLOUR']['replaced']);
        $this->assertSame('INVALID', $this->code(fn () => $p->substitute($o, $s->id, null, $flour, $flour, 1, 1, 'same')));
        $this->assertSame('INVALID', $this->code(fn () => $p->substitute($o, $s->id, null, $flour, $alt, 1, 1, ' ')));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->substitute($o, $s->id, null, $flour, $alt, 1, 40, 'too much')));
    }

    public function test_negative_stock_can_be_allowed_for_those_who_may(): void
    {
        [$o, $s, , , $dough] = $this->world();
        $p = app(ProductionService::class);
        Setting::put('negative_stock', 'allow');
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->produce($o, $s->id, null, $dough, 30)));          // manager lacks stock.negative
        $this->assertSame('OK', $this->code(fn () => $p->produce($this->user('owner'), $s->id, null, $dough, 30)));
    }

    public function test_the_screen_posts_and_guards(): void
    {
        [$o, $s, $flour, , $dough] = $this->world();
        $this->actingAs($o)->get(route('production.index'))->assertOk()->assertSee('Production');
        $this->post(route('production.make'), ['site_id' => $s->id, 'stock_item_id' => $dough->id, 'qty' => '1.5', 'token' => 'abc'])->assertSessionHasNoErrors();
        $this->post(route('production.make'), ['site_id' => $s->id, 'stock_item_id' => $dough->id, 'qty' => '1.5', 'token' => 'abc'])->assertSessionHasNoErrors();
        $this->assertSame(1, ProductionOrder::count());
        $this->post(route('production.make'), ['site_id' => $s->id, 'stock_item_id' => $dough->id, 'qty' => '500'])->assertSessionHasErrors('form');
        $id = ProductionOrder::value('id');
        $this->post(route('production.void', $id), ['reason' => ''])->assertSessionHasErrors('form');
        $this->post(route('production.void', $id), ['reason' => 'Mistake'])->assertSessionHasNoErrors();
        $this->get(route('production.index'))->assertSee('Voided: Mistake');
        $v = $this->user('viewer');
        $this->actingAs($v)->get(route('production.index'))->assertForbidden();
        $acct = $this->user('accountant');
        $this->actingAs($acct)->get(route('production.index'))->assertOk();
        $this->actingAs($acct)->post(route('production.make'), ['site_id' => $s->id, 'stock_item_id' => $dough->id, 'qty' => '1'])->assertForbidden();
    }
}
