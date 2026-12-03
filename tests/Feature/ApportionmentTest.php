<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\ApportionmentService;
use App\Services\CostingService;
use App\Services\ProductionService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Cutting an item in the kitchen into results in the commissary: cost shares, by-products, waste, yield and variance, void. */
class ApportionmentTest extends TestCase
{
    private function qty($st, StockItem $i): float
    {
        return (float) (StockBalance::where('storage_id', $st->id)->where('stock_item_id', $i->id)->value('qty') ?? 0);
    }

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

    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $kitchen = CostingService::defaultStorage($site->id);
        $svc = app(StorageService::class);
        $comm = $svc->save($m, null, ['site_id' => $site->id, 'code' => 'COM', 'name' => 'Commissary', 'kind' => 'kitchen', 'purpose' => 'cost']);
        $bar = $svc->save($m, null, ['site_id' => $site->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar', 'purpose' => 'revenue']);
        $pur = app(PurchasingService::class);
        $beef = $pur->saveStockItem($m, null, ['code' => 'BEEF', 'name' => 'Beef side', 'unit' => 'kg']);
        $fillet = $pur->saveStockItem($m, null, ['code' => 'FIL', 'name' => 'Fillet', 'unit' => 'kg']);
        $mince = $pur->saveStockItem($m, null, ['code' => 'MIN', 'name' => 'Mince', 'unit' => 'kg']);
        $liver = $pur->saveStockItem($m, null, ['code' => 'LIV', 'name' => 'Liver', 'unit' => 'kg']);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $kitchen->id, 'stock_item_id' => $beef->id, 'qty' => 20, 'unit_cost_cents' => 50000, 'type' => 'receipt']);

        return compact('m', 'site', 'kitchen', 'comm', 'bar', 'beef', 'fillet', 'mince', 'liver');
    }

    private function plan(array $w, string $basis = 'weight', array $extra = []): \App\Models\DisassemblyTemplate
    {
        return app(ApportionmentService::class)->saveTemplate($w['m'], null, ['name' => 'Beef side', 'stock_item_id' => $w['beef']->id, 'basis' => $basis, 'lines' => [
            ['kind' => 'main', 'stock_item_id' => $w['fillet']->id, 'expected' => '0.4', 'share' => $extra['fs'] ?? '', 'value' => $extra['fv'] ?? ''],
            ['kind' => 'main', 'stock_item_id' => $w['mince']->id, 'expected' => '0.3', 'share' => $extra['ms'] ?? '', 'value' => $extra['mv'] ?? ''],
            ['kind' => 'byproduct', 'stock_item_id' => $w['liver']->id, 'expected' => '0.05', 'share' => $extra['ls'] ?? '', 'value' => $extra['lv'] ?? ''],
            ['kind' => 'waste', 'label' => 'Bones', 'expected' => '0.2'],
        ]]);
    }

    public function test_a_run_moves_the_cost_from_the_kitchen_to_the_commissary_and_the_shares_add_up_to_the_input_cost(): void
    {
        $w = $this->world();
        $t = $this->plan($w);
        $o = app(ApportionmentService::class)->runTemplate($w['m'], $t, $w['site']->id, $w['comm']->id, $w['kitchen']->id, '10', [$t->lines[0]->id => '4', $t->lines[1]->id => '3', $t->lines[2]->id => '0.5', $t->lines[3]->id => '2.2']);
        $this->assertSame(10.0, $this->qty($w['kitchen'], $w['beef']), '20 less the 10 cut');
        $this->assertSame([4.0, 3.0, 0.5], [$this->qty($w['comm'], $w['fillet']), $this->qty($w['comm'], $w['mince']), $this->qty($w['comm'], $w['liver'])]);
        $o = $o->fresh('lines');
        $this->assertSame(75.0, (float) $o->yield_pct, '7.5 of 10 is good output');
        $shared = $o->lines->where('direction', 'out')->sum(fn ($l) => $l->qty * $l->unit_cost_cents);
        $this->assertEqualsWithDelta(10 * 50000, $shared, 0.01, 'the results carry exactly what went in');
        $v = app(ApportionmentService::class)->variance($o->fresh(['lines', 'waste']));
        $this->assertSame(0.0, $v['rows'][0]['variance_pct'], 'fillet: 4 of the 4 expected');
        $this->assertSame(10.0, $v['rows'][3]['variance_pct'], 'bones: 2.2 against 2.0 expected');
    }

    public function test_cost_can_be_shared_by_market_value(): void
    {
        $w = $this->world();
        $t = $this->plan($w, 'value', ['fv' => '1000', 'mv' => '500', 'lv' => '100']);
        $o = app(ApportionmentService::class)->runTemplate($w['m'], $t, $w['site']->id, $w['comm']->id, $w['kitchen']->id, '10', [$t->lines[0]->id => '4', $t->lines[1]->id => '3', $t->lines[2]->id => '0.5']);
        $fil = $o->fresh('lines')->lines->firstWhere('stock_item_id', $w['fillet']->id);
        $this->assertEqualsWithDelta(100 * 4000 / 5550, (float) $fil->share_pct, 0.01, 'fillet 4 x 1000 of 4000+1500+50');
    }

    public function test_a_void_puts_the_stock_back_in_both_storages(): void
    {
        $w = $this->world();
        $t = $this->plan($w);
        $o = app(ApportionmentService::class)->runTemplate($w['m'], $t, $w['site']->id, $w['comm']->id, $w['kitchen']->id, '10', [$t->lines[0]->id => '4', $t->lines[1]->id => '3']);
        app(ProductionService::class)->void($w['m'], $o, 'wrong weight');
        $this->assertSame([20.0, 0.0, 0.0], [$this->qty($w['kitchen'], $w['beef']), $this->qty($w['comm'], $w['fillet']), $this->qty($w['comm'], $w['mince'])]);
    }

    public function test_refuses_results_heavier_than_the_input_revenue_storages_and_unequal_units_by_weight(): void
    {
        $w = $this->world();
        $t = $this->plan($w);
        $svc = app(ApportionmentService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->runTemplate($w['m'], $t, $w['site']->id, $w['comm']->id, $w['kitchen']->id, '10', [$t->lines[0]->id => '8', $t->lines[1]->id => '5'])), 'weighs more than went in');
        $this->assertSame('REVENUE_STORAGE', $this->code(fn () => $svc->runTemplate($w['m'], $t, $w['site']->id, $w['bar']->id, $w['kitchen']->id, '10', [$t->lines[0]->id => '4'])));
        $each = app(PurchasingService::class)->saveStockItem($w['m'], null, ['code' => 'EGG', 'name' => 'Egg', 'unit' => 'each']);
        $this->assertSame('INVALID', $this->code(fn () => $svc->run($w['m'], $w['site']->id, $w['comm']->id, $w['kitchen']->id, $w['beef'], 10.0, [['stock_item_id' => $each->id, 'qty' => 5, 'kind' => 'main']], [], 'weight')), 'different units cannot be shared by weight');
        $this->assertSame(0, ProductionOrder::where('kind', 'apportion')->count());
    }
}
