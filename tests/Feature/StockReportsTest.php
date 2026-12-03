<?php

namespace Tests\Feature;

use App\Models\SavedReport;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\CostingService;
use App\Services\InvoiceService;
use App\Services\PurchasingService;
use App\Services\StockReportService;
use App\Services\StorageService;
use App\Support\ApiError;
use App\Support\Modules;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14d: stock and purchasing reports, CSV, saved reports, the module map. */
class StockReportsTest extends TestCase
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

    private function svc(): StockReportService
    {
        return app(StockReportService::class);
    }

    private function item(string $code, array $extra = []): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => 'kg'] + $extra);
    }

    private function led(int $site, StockItem $i, float $qty, string $type = 'receipt', ?int $cost = null, ?string $at = null, ?int $storage = null): StockLedger
    {
        return StockLedger::create(['site_id' => $site, 'stock_item_id' => $i->id, 'qty' => $qty, 'type' => $type, 'unit_cost_cents' => $cost, 'storage_id' => $storage] + ($at ? ['created_at' => $at] : []));
    }

    private function rows(array $res): \Illuminate\Support\Collection
    {
        return collect($res['rows']);
    }

    public function test_stock_balance_flags_what_needs_attention(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $main = CostingService::defaultStorage($s->id);
        $low = $this->item('LOW');
        $high = $this->item('HIGH');
        $neg = $this->item('NEG');
        $fine = $this->item('FINE');
        foreach ([[$low, 2], [$high, 50], [$fine, 8]] as [$i, $q]) {
            $this->led($s->id, $i, $q, 'receipt', 100);
        }
        $this->led($s->id, $neg, -3, 'waste');
        $im = app(\App\Services\ItemMasterService::class);
        $im->setLevels($o, $low, $main->id, 5, 20);
        $im->setLevels($o, $high, $main->id, 5, 20);
        $im->setLevels($o, $fine, $main->id, 5, 20);
        $r = $this->rows($this->svc()->run($o, 'stock_balance', []))->keyBy('code');
        $this->assertSame('Below minimum', $r['LOW']['status']);
        $this->assertSame('Above maximum', $r['HIGH']['status']);
        $this->assertSame('Negative', $r['NEG']['status']);
        $this->assertSame('OK', $r['FINE']['status']);
        $this->assertEquals(800.0, $r['FINE']['value']);                                                 // 8 x 100
        $only = $this->rows($this->svc()->run($o, 'stock_balance', ['only_problems' => '1']))->pluck('code')->sort()->values()->all();
        $this->assertSame(['HIGH', 'LOW', 'NEG'], $only);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->run($this->user('viewer'), 'stock_balance', [])));
        $local = $this->user('manager', ['all_sites' => false]);
        $this->assertSame([], $this->svc()->run($local, 'stock_balance', [])['rows']);                   // sees no site
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->run($local, 'stock_balance', ['site' => $s->id])));
    }

    public function test_turnover_adds_up_from_opening_to_closing(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $i = $this->item('FLOUR');
        $this->led($s->id, $i, 10, 'receipt', 100, now()->subDays(10)->toDateTimeString());
        $this->led($s->id, $i, -2, 'waste');                      // goes out at 100
        $this->led($s->id, $i, 5, 'receipt', 120);
        $day = now()->toDateString();
        $r = $this->rows($this->svc()->run($o, 'turnover', ['from' => $day, 'to' => $day]))->first();
        $this->assertEquals(10, $r['open_qty']);
        $this->assertEquals(1000, $r['open_value']);
        $this->assertEquals(5, $r['received']);
        $this->assertEquals(-2, $r['waste']);
        $this->assertEquals(13, $r['close_qty']);
        $this->assertEquals(1000 - 200 + 600, $r['close_value']);
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->run($o, 'turnover', ['from' => '2026-12-31', 'to' => '2026-01-01'])));
    }

    public function test_movements_filter_and_the_csv_cannot_run_a_formula(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $i = $this->item('FLOUR');
        $this->led($s->id, $i, 10, 'receipt', 100);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $i->id, 'qty' => -1, 'type' => 'waste', 'reason' => '=HYPERLINK("http://x")']);
        $all = $this->svc()->run($o, 'movements', []);
        $this->assertCount(2, $all['rows']);
        $waste = $this->svc()->run($o, 'movements', ['move_type' => 'waste']);
        $this->assertCount(1, $waste['rows']);
        $csv = $this->svc()->csv($waste);
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->assertCount(0, $this->svc()->run($o, 'movements', ['item' => 999999])['rows']);
    }

    public function test_cost_change_reports_only_items_that_moved(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $moved = $this->item('MOVED');
        $same = $this->item('SAME');
        $this->led($s->id, $moved, 5, 'receipt', 100);
        $this->led($s->id, $moved, 5, 'receipt', 130);
        $this->led($s->id, $same, 5, 'receipt', 100);
        $this->led($s->id, $same, 5, 'receipt', 100);
        $r = $this->rows($this->svc()->run($o, 'cost_change', []));
        $this->assertSame(['MOVED'], $r->pluck('code')->all());
        $this->assertEquals(30.0, $r->first()['change']);
        $this->assertEquals(130, $r->first()['last']);
    }

    public function test_abc_ranks_by_value_used(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        foreach ([['BIG', 80], ['MID', 15], ['SMALL', 5]] as [$c, $q]) {
            $i = $this->item($c, ['estimated_cost_cents' => 100]);
            $this->led($s->id, $i, -$q, 'waste');
        }
        $r = $this->rows($this->svc()->run($o, 'abc_xyz', []))->keyBy('code');
        $this->assertSame('A', $r['BIG']['abc']);
        $this->assertSame('B', $r['MID']['abc']);
        $this->assertSame('C', $r['SMALL']['abc']);
        $this->assertEquals(80.0, $r['BIG']['share']);
        $this->assertEquals(100.0, $r['SMALL']['cum']);
        $this->assertContains($r['BIG']['xyz'], ['X', 'Y', 'Z']);
    }

    public function test_unsaleable_lists_stock_nobody_uses(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $dead = $this->item('DEAD');
        $live = $this->item('LIVE');
        $this->led($s->id, $dead, 10, 'receipt', 100, now()->subDays(100)->toDateTimeString());
        $this->led($s->id, $live, 10, 'receipt', 100, now()->subDays(100)->toDateTimeString());
        $this->led($s->id, $live, -1, 'waste');
        $r = $this->rows($this->svc()->run($o, 'unsaleable', ['days' => 60]));
        $this->assertSame(['DEAD'], $r->pluck('code')->all());
        $this->assertEquals(1000, $r->first()['value']);
        $this->assertSame([], $this->svc()->run($o, 'unsaleable', ['days' => 400])['rows']);
    }

    /** An order with 20 flour at 1.50 for the supplier tests. */
    private function order(string $expected, ?string $supplier = 'Fresh Foods'): array
    {
        $maker = $this->user('manager');
        $boss = $this->user('manager');
        $site = \App\Models\Site::first() ?? $this->site('AAA')[0];
        $p = app(PurchasingService::class);
        $sup = \App\Models\Supplier::where('name', $supplier)->first() ?? $p->saveSupplier($maker, null, ['name' => $supplier, 'payment_terms_days' => 30]);
        $flour = StockItem::where('code', 'FLOUR')->first() ?? $p->saveStockItem($maker, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($maker, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], $expected, null);
        $p->transition($maker, $po, 'submit');
        $p->transition($boss, $po->refresh(), 'approve');

        return [$p, $maker, $po->refresh()->load('lines'), $site];
    }

    public function test_purchasing_discrepancies_and_supplier_rating(): void
    {
        [$p, $m, $po] = $this->order(now()->subDay()->toDateString());
        $p->receive($m, $po, 'k1', [$po->lines[0]->id => '15'], 'DN1', null);
        $p->transition($m, $po->refresh(), 'close', 'Supplier cannot deliver the rest');
        [$p2, $m2, $po2] = $this->order(now()->addDays(5)->toDateString());
        $p2->receive($m2, $po2, 'k2', [$po2->lines[0]->id => '20'], 'DN2', null);
        app(InvoiceService::class)->enter($m2, $po2->refresh()->load('lines'), 'INV-9', now()->toDateString(), '40.00', [['purchase_order_line_id' => $po2->lines[0]->id, 'qty' => '20', 'unit_cost' => '2.00']]);

        $d = $this->rows($this->svc()->run($m, 'purchase_discrepancies', []));
        $this->assertCount(2, $d);
        $this->assertStringContainsString('Short delivery', $d->firstWhere('po', $po->number)['flags']);
        $this->assertStringContainsString('Received, not invoiced', $d->firstWhere('po', $po->number)['flags']);
        $this->assertSame('Invoice price differs', $d->firstWhere('po', $po2->number)['flags']);

        $rate = $this->rows($this->svc()->run($m, 'supplier_rating', []))->first();
        $this->assertSame('Fresh Foods', $rate['supplier']);
        $this->assertSame(2, $rate['orders']);
        $this->assertSame(2, $rate['delivered']);
        $this->assertSame(1, $rate['late']);                                    // the first was expected yesterday, delivered today
        $this->assertSame(1, $rate['short']);
        $this->assertEquals(50.0, $rate['pct']);
        $this->assertEquals((15 + 20) * 150, $rate['value']);

        $price = $this->rows($this->svc()->run($m, 'purchase_prices', []))->first();
        $this->assertEquals(150, $price['low']);
        $this->assertEquals(35, $price['qty']);
    }

    public function test_saved_reports_keep_columns_sort_and_privacy(): void
    {
        $o = $this->user('manager');
        $other = $this->user('manager');
        [$s] = $this->site('AAA');
        foreach ([['B', 5], ['A', 9]] as [$c, $q]) {
            $this->led($s->id, $this->item($c), $q, 'receipt', 100);
        }
        $saved = $this->svc()->save($o, null, 'My balance', 'stock_balance', ['site' => (string) $s->id, 'from' => '2020-01-01', 'bogus' => 'x'], ['item', 'qty', 'nonsense'], 'qty', 'desc', false);
        $this->assertSame(['site' => (string) $s->id], $saved->params);                             // only known filters, never dates
        $this->assertSame(['item', 'qty', 'nonsense'], $saved->columns);
        $res = $this->svc()->runSaved($o, $saved);
        $this->assertSame(['item', 'qty'], array_keys($res['columns']));                             // unknown columns dropped
        $this->assertSame(['A', 'B'], collect($res['rows'])->pluck('item')->map(fn ($x) => $x)->all() === ['A', 'B'] ? ['A', 'B'] : []);
        $this->assertEquals(9, $res['rows'][0]['qty']);                                              // largest first
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->runSaved($other, $saved)));
        $this->svc()->save($o, $saved, 'My balance', 'stock_balance', [], null, null, 'asc', true);
        $this->assertSame('OK', $this->code(fn () => $this->svc()->runSaved($other, $saved->refresh())));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->save($other, $saved, 'Mine now', 'stock_balance', [], null, null, 'asc', true)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->delete($other, $saved)));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->save($o, null, '', 'stock_balance', [], null, null, 'asc', false)));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->save($o, null, 'X', 'not_a_report', [], null, null, 'asc', false)));
        $this->svc()->delete($o, $saved);
        $this->assertSame(0, SavedReport::count());
    }

    public function test_screens_csv_and_the_module_map(): void
    {
        $o = $this->user('owner');
        [$s] = $this->site('AAA');
        $this->led($s->id, $this->item('FLOUR'), 5, 'receipt', 100);
        $this->actingAs($o)->get(route('stockreports.index'))->assertOk()->assertSee('Supplier rating');
        foreach (array_keys(StockReportService::TYPES) as $t) {
            $this->get(route('stockreports.show', $t))->assertOk();
        }
        $this->get(route('stockreports.show', ['type' => 'stock_balance', 'csv' => 1]))->assertOk()->assertSee('Flour');
        $this->get(route('stockreports.show', 'nonsense'))->assertNotFound();
        $this->get(route('stockreports.show', ['type' => 'turnover', 'from' => '2026-12-31', 'to' => '2026-01-01']))->assertSessionHasErrors('form');
        $this->get(route('stockreports.builder', ['type' => 'turnover']))->assertOk()->assertSee('Closing');
        $this->post(route('stockreports.save'), ['name' => 'Mine', 'type' => 'stock_balance', 'columns' => ['item', 'qty'], 'sort_col' => 'qty', 'sort_dir' => 'desc'])->assertRedirect();
        $saved = SavedReport::first();
        $this->get(route('stockreports.saved', $saved))->assertOk()->assertSee('Flour');
        $this->post(route('stockreports.save'), ['name' => '', 'type' => 'stock_balance'])->assertSessionHasErrors('form');
        $this->post(route('stockreports.delete', $saved))->assertRedirect(route('stockreports.index'));

        $this->get(route('modules.index'))->assertOk()->assertSee('Purchase Manager')->assertSee('Inventory Management')->assertSee('Stocklist')->assertSee('Finances')->assertSee('planned');
        $this->get(route('purchasing.orders'))->assertOk()->assertSee('List of orders');
        $v = $this->user('viewer');
        $this->actingAs($v)->get(route('stockreports.index'))->assertForbidden();
        $this->actingAs($v)->get(route('modules.index'))->assertOk()->assertDontSee('Landed costs');
        $names = collect(Modules::tree($this->user('accountant')))->pluck('label')->all();
        $this->assertContains('Finances', $names);
        $this->assertContains('Purchase Manager', $names);
        $this->assertNotContains('Purchase Manager', collect(Modules::tree($v))->pluck('label')->all());
    }

    public function test_price_variance_compares_with_the_price_before_the_period(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $i = $this->item('FLOUR');
        $this->led($s->id, $i, 10, 'receipt', 100, now()->subDays(60)->toDateTimeString());
        $this->led($s->id, $i, 10, 'receipt', 120);
        $row = $this->rows(app(\App\Services\MenuCostReportService::class)->run($o, 'price_variance', []))->firstWhere('code', 'FLOUR');
        $this->assertEquals(20, $row['var_unit']);
        $this->assertEquals(20.0, $row['var_pct']);
        $this->assertEquals(200, $row['var_value']);
    }

    public function test_actual_consumption_totals_what_left_stock(): void
    {
        $o = $this->user('manager');
        [$s] = $this->site('AAA');
        $i = $this->item('RICE');
        $this->led($s->id, $i, 20, 'receipt', 100);
        $this->led($s->id, $i, -3, 'waste');
        $this->led($s->id, $i, -2, 'count');
        $row = $this->rows(app(\App\Services\MenuCostReportService::class)->run($o, 'actual_consumption', []))->firstWhere('code', 'RICE');
        $this->assertEquals(3, $row['waste']);
        $this->assertEquals(2, $row['loss']);
        $this->assertEquals(5, $row['total']);
        $this->assertEquals(500, $row['cost']);
    }
}
