<?php

namespace Tests\Feature;

use App\Models\GlAccount;
use App\Models\StockBalance;
use App\Models\StockLedger;
use App\Services\ConsumptionPolicyService;
use App\Services\CostingService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use App\Services\StorageTransferService;
use Tests\TestCase;

/** Stock issued to a storage either stays in stock there or is expensed on issue, as the storage's policy says. */
class ConsumptionPolicyTest extends TestCase
{
    private function qty($st, $i): float
    {
        return (float) (StockBalance::where('storage_id', $st->id)->where('stock_item_id', $i->id)->value('qty') ?? 0);
    }

    public function test_issue_to_an_expense_storage_consumes_the_stock_and_void_puts_it_back(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $main = CostingService::defaultStorage($site->id);
        $cup = app(StorageService::class)->save($m, null, ['site_id' => $site->id, 'code' => 'CLN', 'name' => 'Cleaning', 'kind' => 'other', 'purpose' => 'cost']);
        $soap = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'SOAP', 'name' => 'Soap', 'unit' => 'each']);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $soap->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 2000]);
        $acct = GlAccount::where('type', 'expense')->where('is_active', true)->first();
        $this->assertNotNull($acct);
        $pol = app(ConsumptionPolicyService::class);
        $tr = app(StorageTransferService::class);

        $t = $tr->transfer($m, $site->id, $main->id, $cup->id, [['stock_item_id' => $soap->id, 'qty' => 2]]);
        $this->assertSame([8.0, 2.0], [$this->qty($main, $soap), $this->qty($cup, $soap)], 'no policy: it stays in stock');
        $tr->void($m, $t, 'mistake');

        $pol->save($m, null, ['storage_id' => $cup->id, 'treatment' => 'expense', 'expense_account_id' => $acct->id]);
        $t = $tr->transfer($m, $site->id, $main->id, $cup->id, [['stock_item_id' => $soap->id, 'qty' => 3]]);
        $this->assertSame([7.0, 0.0], [$this->qty($main, $soap), $this->qty($cup, $soap)], 'consumed on issue');
        $row = StockLedger::where('type', 'issue_expense')->where('ref_id', $t->id)->first();
        $this->assertSame([$acct->id, 2000], [(int) $row->counter_account_id, (int) $row->unit_cost_cents]);
        $tr->void($m, $t->fresh(), 'put back');
        $this->assertSame([10.0, 0.0], [$this->qty($main, $soap), $this->qty($cup, $soap)]);
    }

    public function test_an_expense_policy_needs_an_expense_account_and_one_per_storage_and_group(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $cup = app(StorageService::class)->save($m, null, ['site_id' => $site->id, 'code' => 'CLN', 'name' => 'Cleaning', 'kind' => 'other', 'purpose' => 'cost']);
        $acct = GlAccount::where('type', 'expense')->where('is_active', true)->first();
        $pol = app(ConsumptionPolicyService::class);
        $this->assertSame('INVALID', $this->code(fn () => $pol->save($m, null, ['storage_id' => $cup->id, 'treatment' => 'expense'])));
        $pol->save($m, null, ['storage_id' => $cup->id, 'treatment' => 'expense', 'expense_account_id' => $acct->id]);
        $this->assertSame('INVALID', $this->code(fn () => $pol->save($m, null, ['storage_id' => $cup->id, 'treatment' => 'inventory'])));
    }


    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (\Illuminate\Validation\ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }
}
