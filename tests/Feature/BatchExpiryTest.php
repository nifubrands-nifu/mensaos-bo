<?php

namespace Tests\Feature;

use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\BatchService;
use App\Services\CostingService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use App\Services\StorageTransferService;
use App\Support\ApiError;
use Tests\TestCase;

/** Batches with expiry dates: oldest expiry out first, temperature checks at delivery, held batches, carrying batches in a transfer, write-off. */
class BatchExpiryTest extends TestCase
{
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $main = CostingService::defaultStorage($site->id);
        $milk = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l', 'tracks_batches' => true, 'temp_max_c' => '5']);

        return compact('m', 'site', 'main', 'milk');
    }

    private function receive($site, $main, $milk, float $q, string $no, string $exp, string $status = 'ok'): void
    {
        BatchService::with(['batch_no' => $no, 'expiry_date' => $exp, 'status' => $status], fn () => StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $milk->id, 'qty' => $q, 'unit_cost_cents' => 1000, 'type' => 'receipt']));
    }

    private function left(string $no): float
    {
        return (float) StockBatch::where('batch_no', $no)->sum('qty_left');
    }

    public function test_stock_leaves_the_batch_that_expires_first_and_held_batches_last(): void
    {
        ['site' => $s, 'main' => $main, 'milk' => $milk] = $this->world();
        $this->receive($s, $main, $milk, 10, 'LATE', now()->addDays(10)->toDateString());
        $this->receive($s, $main, $milk, 10, 'SOON', now()->addDays(3)->toDateString());
        $this->receive($s, $main, $milk, 10, 'HELD', now()->addDays(1)->toDateString(), 'quarantined');
        StockLedger::create(['site_id' => $s->id, 'storage_id' => $main->id, 'stock_item_id' => $milk->id, 'qty' => -12, 'type' => 'waste', 'reason' => 'test']);
        $this->assertSame([0.0, 8.0, 10.0], [$this->left('SOON'), $this->left('LATE'), $this->left('HELD')], 'SOON first, then LATE; the held batch is untouched');
        StockLedger::create(['site_id' => $s->id, 'storage_id' => $main->id, 'stock_item_id' => $milk->id, 'qty' => -10, 'type' => 'waste', 'reason' => 'test']);
        $this->assertSame([0.0, 8.0], [$this->left('LATE'), $this->left('HELD')], 'the held batch goes only when nothing else is left');
    }

    public function test_a_transfer_carries_the_expiry_dates_with_the_stock(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'milk' => $milk] = $this->world();
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar', 'purpose' => 'cost']);
        $this->receive($s, $main, $milk, 10, 'B1', now()->addDays(4)->toDateString());
        $t = app(StorageTransferService::class)->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $milk->id, 'qty' => 6]]);
        $b = StockBatch::where('storage_id', $bar->id)->first();
        $this->assertSame(['B1', 6.0, now()->addDays(4)->toDateString()], [$b->batch_no, $b->qty_left, $b->expiry_date->toDateString()]);
        $this->assertSame(4.0, (float) StockBatch::where('storage_id', $main->id)->sum('qty_left'));
        app(StorageTransferService::class)->void($m, $t, 'mistake');
        $this->assertSame([0.0, 10.0], [(float) StockBatch::where('storage_id', $bar->id)->sum('qty_left'), (float) StockBatch::where('storage_id', $main->id)->where('batch_no', 'B1')->sum('qty_left')]);
    }

    public function test_delivery_checks_temperature_and_expiry(): void
    {
        ['milk' => $milk] = $this->world();
        $svc = app(BatchService::class);
        $code = function (array $in) use ($svc, $milk) {
            try {
                return $svc->checkDelivery($milk, $in, 'GRN1-1')['status'];
            } catch (ApiError $e) {
                return $e->errorCode;
            } catch (\Illuminate\Validation\ValidationException) {
                return 'INVALID';
            }
        };
        $exp = now()->addDays(5)->toDateString();
        $this->assertSame('ok', $code(['temperature' => '4', 'expiry' => $exp]));
        $this->assertSame('INVALID', $code(['expiry' => $exp]), 'temperature is required for a chilled item');
        $this->assertSame('TEMP_TOO_HIGH', $code(['temperature' => '9', 'expiry' => $exp]));
        $this->assertSame('quarantined', $code(['temperature' => '9', 'expiry' => $exp, 'temp_note' => 'Supplier van broke down, checked core temp']));
        $this->assertSame('INVALID', $code(['temperature' => '4']), 'expiry is required');
        $this->assertSame('EXPIRED', $code(['temperature' => '4', 'expiry' => now()->subDay()->toDateString()]));
    }

    public function test_writing_off_a_batch_takes_it_from_that_batch_and_release_frees_a_held_one(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'milk' => $milk] = $this->world();
        $this->receive($s, $main, $milk, 5, 'OLD', now()->addDays(2)->toDateString());
        $this->receive($s, $main, $milk, 5, 'NEW', now()->addDays(9)->toDateString(), 'quarantined');
        $svc = app(BatchService::class);
        $new = StockBatch::where('batch_no', 'NEW')->first();
        $svc->writeOff($m, $new, 'Warm on arrival, discarded');
        $this->assertSame([5.0, 0.0], [$this->left('OLD'), $this->left('NEW')]);
        $old = StockBatch::where('batch_no', 'OLD')->first();
        $svc->hold($m, $old, 'Recall notice');
        $this->assertSame('quarantined', $old->fresh()->status);
        $svc->release($m, $old->fresh(), 'Recall cleared');
        $this->assertSame('ok', $old->fresh()->status);
    }

    public function test_switching_batches_on_makes_one_batch_of_what_is_on_hand(): void
    {
        $m = $this->user('manager');
        [$s] = $this->site('AAA');
        $main = CostingService::defaultStorage($s->id);
        $rice = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'RICE', 'name' => 'Rice', 'unit' => 'kg']);
        StockLedger::create(['site_id' => $s->id, 'storage_id' => $main->id, 'stock_item_id' => $rice->id, 'qty' => 20, 'unit_cost_cents' => 500, 'type' => 'receipt']);
        $this->assertSame(0, StockBatch::count());
        app(PurchasingService::class)->saveStockItem($m, $rice, ['code' => 'RICE', 'name' => 'Rice', 'unit' => 'kg', 'tracks_batches' => true]);
        $this->assertSame([1, 20.0], [StockBatch::count(), (float) StockBatch::sum('qty_left')]);
    }
}
