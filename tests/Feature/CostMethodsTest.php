<?php

namespace Tests\Feature;

use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\CostMethodService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use Tests\TestCase;

/** Moving average, FIFO and LIFO side by side: comparison report, food cost and consumption analysis. */
class CostMethodsTest extends TestCase
{
    private function item(string $code, string $unit = 'kg'): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => $unit]);
    }

    private function move(int $site, StockItem $i, string $type, float $qty, ?int $cost = null): void
    {
        \App\Services\SiteStorages::ensure(\App\Models\Site::findOrFail($site));
        StockLedger::create(['site_id' => $site, 'storage_id' => \App\Models\Storage::where('site_id', $site)->orderBy('id')->value('id'), 'stock_item_id' => $i->id, 'type' => $type, 'qty' => $qty, 'unit_cost_cents' => $cost, 'reason' => 'test']);
    }

    /** buy 10 at 1.00, buy 10 at 2.00, waste 15, buy 10 at 3.00 */
    private function layered(): array
    {
        [$site] = $this->site();
        $beef = $this->item('BEEF');
        $this->move($site->id, $beef, 'receipt', 10, 100);
        $this->move($site->id, $beef, 'receipt', 10, 200);
        $this->move($site->id, $beef, 'waste', -15);
        $this->move($site->id, $beef, 'receipt', 10, 300);

        return [$site, $beef];
    }

    public function test_replay_costs_the_same_issue_three_ways(): void
    {
        $r = fn ($id, $t, $q, $c) => (object) ['id' => $id, 'type' => $t, 'qty' => $q, 'unit_cost_cents' => $c];
        $rows = [$r(1, 'receipt', 10, 100), $r(2, 'receipt', 10, 200), $r(3, 'waste', -15, 150)];
        $this->assertSame(2250.0, CostMethodService::replay($rows, 'mwac')['issues'][3]['cost']);
        $this->assertSame(2000.0, CostMethodService::replay($rows, 'fifo')['issues'][3]['cost']);
        $this->assertSame(2500.0, CostMethodService::replay($rows, 'lifo')['issues'][3]['cost']);
        $short = CostMethodService::replay([$r(1, 'receipt', 10, 100), $r(2, 'count', -30, 150)], 'fifo')['issues'][2];
        $this->assertSame(20.0, $short['short']);
    }

    public function test_unit_cost_now_differs_by_method(): void
    {
        [, $beef] = $this->layered();
        $this->assertEquals(250.0, CostMethodService::unitCost('mwac', $beef->id));
        $this->assertEquals(200.0, CostMethodService::unitCost('fifo', $beef->id));   // oldest layer left: 5 at 2.00
        $this->assertEquals(300.0, CostMethodService::unitCost('lifo', $beef->id));   // newest layer: 10 at 3.00
    }

    public function test_comparison_report_shows_use_and_value_under_each_method(): void
    {
        $this->layered();
        $res = app(\App\Services\StockReportService::class)->run($this->user('manager'), 'cost_methods', ['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]);
        $row = collect($res['rows'])->firstWhere('code', 'BEEF');
        $this->assertNotNull($row, 'BEEF missing from the report; rows: '.json_encode($res['rows']).' ledger: '.json_encode(StockLedger::all(['site_id', 'storage_id', 'stock_item_id', 'type', 'qty', 'created_at'])->toArray()));
        $this->assertSame(15.0, (float) $row['used_qty']);
        $this->assertSame([2250.0, 2000.0, 2500.0], [(float) $row['used_mwac'], (float) $row['used_fifo'], (float) $row['used_lifo']]);
        $this->assertSame([3750.0, 4000.0, 3500.0], [(float) $row['close_mwac'], (float) $row['close_fifo'], (float) $row['close_lifo']]);
        $this->assertSame('TOTAL', collect($res['rows'])->last()['item']);
    }

    public function test_default_method_is_saved_and_unknown_ones_are_refused(): void
    {
        $this->assertSame('mwac', CostMethodService::default());
        $owner = $this->user();
        $this->actingAs($owner)->post(route('stockreports.method'), ['method' => 'lifo'])->assertRedirect();
        $this->assertSame('lifo', CostMethodService::default());
        $this->actingAs($owner)->post(route('stockreports.method'), ['method' => 'nonsense'])->assertSessionHasErrors();
        $this->assertSame('lifo', CostMethodService::default());
    }

    public function test_report_pages_open(): void
    {
        $this->layered();
        $this->actingAs($this->user());
        foreach (['cost_methods', 'food_cost', 'consumption'] as $t) {
            $this->get(route('stockreports.show', $t))->assertOk();
        }
        $this->get(route('stockreports.show', ['type' => 'food_cost', 'method' => 'fifo']))->assertOk()->assertSee('First in, first out');
    }

    public function test_consumption_shows_counted_use_against_recipes_and_leaves_uncounted_blank(): void
    {
        [$site, $beef] = $this->layered();
        $salt = $this->item('SALT');
        $this->move($site->id, $salt, 'receipt', 5, 50);
        $this->move($site->id, $beef, 'count', -2);                  // a count found 2 kg gone
        $res = app(\App\Services\StockReportService::class)->run($this->user('manager'), 'consumption', ['from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]);
        $b = collect($res['rows'])->firstWhere('code', 'BEEF');
        $this->assertSame(2.0, (float) $b['counted']);
        $this->assertSame(2.0, (float) $b['diff']);                  // no recipe uses beef, so all of it is unexplained
        $this->assertNull(collect($res['rows'])->firstWhere('code', 'SALT'));   // nothing used, nothing counted: not listed
    }

    public function test_food_cost_uses_the_chosen_method_for_recipe_costs(): void
    {
        [$site, $token] = $this->site();
        $beef = $this->item('BEEF');
        $this->move($site->id, $beef, 'receipt', 10, 100);
        $this->move($site->id, $beef, 'receipt', 10, 200);
        $this->entry($this->user('owner'), 'item', ['code' => 'burger', 'name' => 'Burger']);
        app(RecipeService::class)->save($this->user('manager'), 'burger', 'BEEF, 0.2');
        $at = now()->toDateString().'T10:00:00Z';
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [['event_id' => 'order.closed:77', 'type' => 'order.closed', 'occurred_at' => $at, 'payload' => ['order_id' => 77, 'order_type' => 'table', 'closed_at' => $at,
            'currency' => 'KES', 'total_cents' => 300, 'subtotal_cents' => 300, 'lines' => [['name' => 'Burger', 'sku' => 'burger', 'category' => 'Mains', 'size' => null, 'qty' => 3, 'unit_price_cents' => 100, 'total_cents' => 300]]]]]], $this->bearer($token))->assertOk();
        $svc = app(\App\Services\StockReportService::class);
        $cost = fn (string $m) => collect($svc->run($this->user('manager'), 'food_cost', ['method' => $m])['rows'])->firstWhere('item', 'Burger');
        $this->assertEquals(90.0, $cost('mwac')['cost']);     // 3 x 0.2 kg at the average 1.50
        $this->assertEquals(60.0, $cost('fifo')['cost']);     // oldest purchase, 1.00
        $this->assertEquals(120.0, $cost('lifo')['cost']);    // newest purchase, 2.00
        $this->assertEquals(30.0, $cost('mwac')['cost_pct']);
        $this->assertNull(CostMethodService::$active);        // the method does not leak out of the report
    }
}
