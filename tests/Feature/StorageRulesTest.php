<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\StorageTransfer;
use App\Services\CostingService;
use App\Services\PurchasingService;
use App\Services\SaleDepletionService;
use App\Services\ShiftDeskService;
use App\Services\StockControlService;
use App\Services\StockReconciliationService;
use App\Services\StorageRequisitionService;
use App\Services\StorageService;
use App\Services\StorageTransferService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Cost and revenue storages, requisitions, return transfers, sales taking stock out, and a count of a storage nobody answers for. */
class StorageRulesTest extends TestCase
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

    private function qty(Storage $st, StockItem $i): float
    {
        return (float) (StockBalance::where('storage_id', $st->id)->where('stock_item_id', $i->id)->value('qty') ?? 0);
    }

    /** A site with a main store (cost) and a bar (revenue), 24 bottles of soda at 50.00 in the main store. */
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        Storage::where('site_id', $site->id)->whereIn('code', ['KIT', 'BAR'])->delete();     // every new site starts with a kitchen and a bar; these tests set up their own
        $main = CostingService::defaultStorage($site->id);
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $site->id, 'code' => 'BAR2', 'name' => 'Bar counter', 'kind' => 'bar', 'purpose' => 'revenue']);
        $soda = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'SODA', 'name' => 'Soda', 'unit' => 'bottle']);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $soda->id, 'qty' => 24, 'type' => 'receipt', 'unit_cost_cents' => 5000]);

        return compact('m', 'site', 'main', 'bar', 'soda');
    }

    public function test_a_revenue_storage_takes_stock_only_against_a_requisition_or_the_right_to_issue_directly(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'bar' => $bar, 'soda' => $soda] = $this->world();
        $svc = app(StorageTransferService::class);
        $lines = [['stock_item_id' => $soda->id, 'qty' => '10']];
        $this->assertSame('REQUISITION_NEEDED', $this->code(fn () => $svc->transfer($this->user('storekeeper'), $s->id, $main->id, $bar->id, $lines)), 'a storekeeper cannot skip the requisition');
        $req = app(StorageRequisitionService::class);
        $r = $req->request($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $soda->id, 'qty' => '12']], 'weekend');
        $this->assertSame('SRQ-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT), $r->number);
        $this->assertSame('BAD_STATE', $this->code(fn () => $req->issue($m, $r)), 'not approved yet');
        $this->assertSame('INVALID', $this->code(fn () => $req->approve($m, $r, [$r->lines[0]->id => '10'])), 'less than asked needs a reason');
        $req->approve($m, $r, [$r->lines[0]->id => '10'], 'only 10 spare');
        $req->issue($m, $r->fresh());
        $this->assertSame([14.0, 10.0], [$this->qty($main, $soda), $this->qty($bar, $soda)]);
        $this->assertSame('issued', $r->fresh()->status);
        // more than approved, against the same requisition, is refused
        $this->assertSame('REQUISITION_NEEDED', $this->code(fn () => $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $soda->id, 'qty' => '5']], null, null, $r->id)));
        // the manager may issue directly
        $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $soda->id, 'qty' => '2']]);
        $this->assertSame(12.0, $this->qty($bar, $soda));
    }

    public function test_stock_leaves_a_revenue_storage_only_by_a_return_and_cost_storages_cannot_ask(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'bar' => $bar, 'soda' => $soda] = $this->world();
        $svc = app(StorageTransferService::class);
        $t = $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $soda->id, 'qty' => '20']]);
        $this->assertSame('REVENUE_STORAGE', $this->code(fn () => $svc->transfer($m, $s->id, $bar->id, $main->id, [['stock_item_id' => $soda->id, 'qty' => '1']])));
        $back = $svc->returnStock($m, $t, null, [['stock_item_id' => $soda->id, 'qty' => '8']], 'not needed');
        $this->assertSame(['return', $t->id], [$back->type, $back->returns_transfer_id]);
        $this->assertSame([12.0, 12.0], [$this->qty($main, $soda), $this->qty($bar, $soda)]);
        $this->assertSame(5000.0, (float) StockBalance::where('storage_id', $main->id)->where('stock_item_id', $soda->id)->value('avg_cost'), 'returned at its cost');
        $this->assertSame('INVALID', $this->code(fn () => $svc->returnStock($m, $t, null, [['stock_item_id' => $soda->id, 'qty' => '13']])), 'only 12 of the 20 can still go back');
        $svc->returnStock($m, $t, null, [['stock_item_id' => $soda->id, 'qty' => '12']]);
        $this->assertSame(0.0, $this->qty($bar, $soda));
        $this->assertSame('INVALID', $this->code(fn () => app(StorageRequisitionService::class)->request($m, $s->id, $main->id, $main->id, [['stock_item_id' => $soda->id, 'qty' => '1']])), 'only a revenue storage asks');
        $this->assertSame('INVALID', $this->code(fn () => app(StorageService::class)->save($m, $main, ['code' => $main->code, 'name' => $main->name, 'kind' => 'store', 'purpose' => 'revenue', 'is_default' => '1'])), 'the default storage receives purchases');
    }

    public function test_a_sale_takes_the_recipe_stock_out_when_it_syncs_and_a_void_or_a_resend_never_double_counts(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'bar' => $bar, 'soda' => $soda] = $this->world();
        app(StorageTransferService::class)->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $soda->id, 'qty' => '10']]);
        $v = DB::table('recipe_versions')->insertGetId(['scope_key' => 'menu:soda', 'scope' => 'menu', 'item_sku' => 'SODA', 'effective_from' => '2020-01-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('recipe_lines')->insert(['recipe_version_id' => $v, 'item_sku' => 'SODA', 'stock_item_id' => $soda->id, 'qty' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $sale = Sale::create(['site_id' => $s->id, 'pos_order_id' => 1, 'status' => 'closed', 'closed_at' => now()->subHours(2), 'business_date' => now()->toDateString(), 'subtotal_cents' => 30000, 'discount_cents' => 0, 'tax_cents' => 0, 'total_cents' => 30000, 'paid_cents' => 30000]);
        $line = SaleLine::create(['sale_id' => $sale->id, 'site_id' => $s->id, 'sku' => 'SODA', 'name' => 'Soda', 'category' => 'Soft drinks', 'production_place' => 'BAR', 'qty' => 3, 'unit_cents' => 10000, 'total_cents' => 30000]);
        $dep = app(SaleDepletionService::class);
        $this->assertSame(1, $dep->sync($sale->fresh()));
        $this->assertSame(7.0, $this->qty($bar, $soda), '3 sold from 10, no shift acceptance needed');
        $this->assertSame(0, $dep->sync($sale->fresh()), 'a re-sent sale changes nothing');
        $line->update(['qty' => 4]);
        $dep->sync($sale->fresh());
        $this->assertSame(6.0, $this->qty($bar, $soda), 'only the difference is taken');
        $sale->update(['status' => 'voided']);
        $dep->sync($sale->fresh());
        $this->assertSame(10.0, $this->qty($bar, $soda), 'a voided sale puts it all back');
    }

    public function test_a_storage_that_names_a_terminal_takes_that_terminals_sales(): void
    {
        ['m' => $m, 'site' => $s, 'bar' => $bar] = $this->world();
        $lounge = app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'LNG', 'name' => 'Lounge', 'kind' => 'bar', 'purpose' => 'revenue', 'sale_terminals' => 'T2']);
        $dep = app(SaleDepletionService::class);
        $this->assertSame($lounge->id, $dep->storageFor($s->id, 'BAR', 'T2')?->id);
        $this->assertSame($bar->id, $dep->storageFor($s->id, 'BAR', 'T1')?->id, 'other tills use the one storage with no list');
    }

    public function test_counters_do_not_see_the_expected_quantity_and_a_storage_without_responsible_people_needs_no_decision(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main] = $this->world();
        $svc = app(StockControlService::class);
        $c = $svc->startCount($m, $s->id, null, $main->id);
        $svc->saveCounts($m, $c, [$c->lines()->first()->id => '20']);
        $svc->countAction($m, $c, 'submit');
        $this->assertFalse(app(StockReconciliationService::class)->required($c->fresh()), 'nobody answers for this storage');
        $svc->countAction($m, $c->fresh(), 'approve');
        $this->assertSame('approved', $c->fresh()->status);
        $this->actingAs($m)->get(route('stockctl.count', $c))->assertOk();
    }
}
