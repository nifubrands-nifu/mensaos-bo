<?php

namespace Tests\Feature;

use App\Models\ProdBatch;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Services\CostingService;
use App\Services\ProdBatchService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Food production accounting: production orders, requisitions, work in progress, labour, overheads, losses, actual cost, transfers. */
class ProdBatchTest extends TestCase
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

    private function bal(int $site, StockItem $i, ?int $storage = null): float
    {
        return (float) (StockBalance::where('storage_id', $storage ?? CostingService::defaultStorage($site)->id)->where('stock_item_id', $i->id)->value('qty') ?? 0);
    }

    private function world(): array
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $flour = $this->stock('FLOUR');
        $water = $this->stock('WATER', 'l');
        $dough = $this->stock('DOUGH', 'kg', ['item_type' => 'semi_finished']);
        app(RecipeService::class)->saveStock($o, $dough, "FLOUR, 1\nWATER, 0.6", 1.5);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 200]);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $water->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 10]);

        return [$o, $s, $flour, $water, $dough, app(ProdBatchService::class)];
    }

    public function test_a_batch_is_costed_from_ingredients_labour_and_overheads(): void
    {
        [$o, $s, $flour, $water, $dough, $svc] = $this->world();
        $b = $svc->create($o, $s->id, null, null, $dough, 3, null, 'Morning dough');
        $this->assertSame('planned', $b->status);
        $this->assertSame('PB-'.str_pad((string) $b->id, 6, '0', STR_PAD_LEFT), $b->number);
        $this->assertEquals(2, (float) $b->lines->firstWhere('stock_item_id', $flour->id)->planned_qty);     // 3 kg = two batches of 1 kg flour
        $this->assertEquals(1.2, (float) $b->lines->firstWhere('stock_item_id', $water->id)->planned_qty);
        $this->assertEqualsWithDelta(137.3333, (float) $b->standard_unit_cost_cents, 0.01);                                 // (200 + 0.6 x 10) / 1.5

        $svc->issue($o, $b);
        $this->assertSame('requisitioned', $b->fresh()->status);
        $this->assertEquals(8, $this->bal($s->id, $flour));
        $this->assertEquals(412, (float) $b->fresh()->material_cents);                                       // 2 x 200 + 1.2 x 10
        $this->assertEquals(412, $svc->wip($o)['total_cents']);

        $svc->start($o, $b);
        $svc->addLabour($o, $b, null, 'Chef Amina', 30, 1200);                                              // 30 minutes at 12.00 an hour
        $svc->addOverhead($o, $b, 'Gas', 50);
        $svc->addWaste($o, $b, $b->lines->firstWhere('stock_item_id', $flour->id)->id, 0.1, 'prep', 'Spilled');
        $this->assertEquals(20, (float) $b->fresh()->waste_cents);
        $this->assertEquals(1062, $svc->wip($o)['total_cents']);

        $done = $svc->complete($o, $b, 2.8);
        $this->assertSame('completed', $done->status);
        $this->assertEquals(1062, (float) $done->total_cents);
        $this->assertEqualsWithDelta(379.2857, (float) $done->unit_cost_cents, 0.001);                      // 1062 / 2.8
        $this->assertEquals(2.8, $this->bal($s->id, $dough));
        $this->assertEquals(0, $svc->wip($o)['total_cents']);
        $row = $svc->costReport($o, now()->subDay()->toDateString(), now()->addDay()->toDateString())[0];
        $this->assertEqualsWithDelta(93.3, $row['yield_pct'], 0.05);                                                      // 2.8 of 3
        $this->assertGreaterThan(100, $row['variance_pct']);                                               // dearer than the recipe says
        $this->assertDatabaseHas('audit_log', ['action' => 'batch.complete', 'entity_id' => (string) $b->id]);
    }

    public function test_standing_overhead_rates_are_added_on_completion(): void
    {
        [$o, $s, , , $dough, $svc] = $this->world();
        $svc->saveRates($o, ['labour' => 1200, 'overhead_pct' => 10, 'overhead_per_hour' => 600, 'tolerance' => 5]);
        $b = $svc->create($o, $s->id, null, null, $dough, 3);
        $svc->issue($o, $b);
        $svc->start($o, $b);
        $svc->addLabour($o, $b, null, 'Chef', 60, null);                                                   // takes the standing 12.00 an hour
        $done = $svc->complete($o, $b, 3);
        $this->assertEquals(1200, (float) $done->labour_cents);
        $this->assertEqualsWithDelta(641.2, (float) $done->overhead_cents, 0.01);                              // 10% of materials + 6.00 for the hour
        $this->assertEqualsWithDelta(2253.2, (float) $done->total_cents, 0.01);
    }

    public function test_unused_ingredients_go_back_and_a_cancelled_batch_restores_stock(): void
    {
        [$o, $s, $flour, $water, $dough, $svc] = $this->world();
        $b = $svc->create($o, $s->id, null, null, $dough, 3);
        $svc->issue($o, $b);
        $line = $b->fresh()->lines->firstWhere('stock_item_id', $flour->id);
        $svc->returnUnused($o, $b, $line->id, 0.5);
        $this->assertEquals(8.5, $this->bal($s->id, $flour));
        $this->assertEquals(300, (float) $line->fresh()->cost_cents);                                      // 1.5 kg left at 200
        $this->assertSame('OK', $this->code(fn () => $svc->cancel($o, $b, 'Oven broke')));
        $this->assertEquals(10, $this->bal($s->id, $flour));
        $this->assertEquals(10, $this->bal($s->id, $water));
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertSame('BATCH_CLOSED', $this->code(fn () => $svc->issue($o, $b)));
    }

    public function test_the_workflow_is_guarded(): void
    {
        [$o, $s, $flour, , $dough, $svc] = $this->world();
        $b = $svc->create($o, $s->id, null, null, $dough, 3);
        $this->assertSame('INVALID', $this->code(fn () => $svc->start($o, $b)));                           // nothing issued yet
        $this->assertSame('BATCH_STATE', $this->code(fn () => $svc->complete($o, $b, 3)));                 // not started
        $this->assertSame('INVALID', $this->code(fn () => $svc->issue($o, $b, [$b->lines->first()->id => 9])));   // far more than the recipe needs
        $this->assertSame('INVALID', $this->code(fn () => $svc->addLabour($o, $b, null, '', 30, 100)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->addWaste($o, $b, null, 1, 'prep', '')));
        $this->assertSame('NO_RECIPE', $this->code(fn () => $svc->create($o, $s->id, null, null, $flour, 1)));
        $big = $svc->create($o, $s->id, null, null, $dough, 30);                                           // needs 20 kg flour, only 10 on hand
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->issue($o, $big)));
        $this->assertEquals(10, $this->bal($s->id, $flour));                                               // nothing was taken
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->issue($this->user('viewer'), $b)));
    }

    public function test_finished_goods_transfer_at_actual_cost(): void
    {
        [$o, $s, , , $dough, $svc] = $this->world();
        $b = $svc->create($o, $s->id, null, null, $dough, 3);
        $svc->issue($o, $b);
        $svc->start($o, $b);
        $this->assertSame('BATCH_STATE', $this->code(fn () => $svc->transfer($o, $b, CostingService::defaultStorage($s->id)->id, 1)));              // not complete yet
        $svc->complete($o, $b, 3);
        $dest = Storage::create(['site_id' => $s->id, 'code' => 'BAR2', 'name' => 'Bar store', 'kind' => 'bar', 'is_default' => false, 'is_active' => true]);
        $svc->transfer($o, $b, $dest->id, 1.5, 'To the bar');
        $this->assertEquals(1.5, $this->bal($s->id, $dough, $dest->id));
        $this->assertEquals(1.5, $this->bal($s->id, $dough));
        $this->assertSame('INVALID', $this->code(fn () => $svc->transfer($o, $b, $dest->id, 2)));          // only 1.5 left of the batch
        $this->assertEquals(1, $b->fresh()->transfers->count());
        $this->assertEquals(1.5, (float) $b->fresh()->transfers->first()->qty);
    }

    public function test_the_screens_render_and_the_flow_works_over_http(): void
    {
        [$o, $s, , , $dough] = $this->world();
        $this->actingAs($o);
        $this->get(route('batches.index'))->assertOk()->assertSee('Production orders');
        $this->post(route('batches.create'), ['site_id' => $s->id, 'stock_item_id' => $dough->id, 'planned_qty' => 3])->assertRedirect();
        $b = ProdBatch::firstOrFail();
        $this->get(route('batches.show', $b))->assertOk()->assertSee($b->number)->assertSee('Ingredients (requisition)');
        $this->post(route('batches.issue', $b))->assertSessionHasNoErrors();
        $this->post(route('batches.start', $b))->assertSessionHasNoErrors();
        $this->post(route('batches.labour', $b), ['name' => 'Amina', 'minutes' => 20, 'rate' => 900])->assertSessionHasNoErrors();
        $this->post(route('batches.overhead', $b), ['label' => 'Gas', 'amount' => 40])->assertSessionHasNoErrors();
        $this->post(route('batches.waste', $b), ['qty' => 0.1, 'stage' => 'handling', 'reason' => 'Dropped'])->assertSessionHasNoErrors();
        $this->post(route('batches.complete', $b), ['actual_qty' => 2.9])->assertSessionHasNoErrors();
        $this->get(route('batches.show', $b))->assertOk()->assertSee('Production transfers');
        $this->get(route('batches.wip'))->assertOk()->assertSee('Work in progress');
        $this->get(route('batches.costs'))->assertOk()->assertSee($b->number);
        $this->get(route('batches.index'))->assertOk()->assertSee($b->number);
        $this->post(route('batches.rates'), ['labour' => 1000, 'overhead_pct' => 5, 'overhead_per_hour' => 0, 'tolerance' => 5])->assertSessionHasNoErrors();
        $this->assertEquals(1000, Setting::get('prod_labour_rate_cents'));
        $this->post(route('batches.issue', $b))->assertSessionHasErrors('form');                           // completed: closed
    }
}
