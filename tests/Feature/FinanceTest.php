<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\PaymentBatch;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Services\FinanceService;
use App\Services\InvoiceService;
use App\Services\PurchasingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12e: financial accounts, entries, transfers, supplier payment batches and balances. */
class FinanceTest extends TestCase
{
    private function world(): array
    {
        Setting::put('require_second_approver', true);
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        $boss = $this->user('accountant');
        [$site] = $this->site('AAA');   // currency KES
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($mgr, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $item = $p->saveStockItem($mgr, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($mgr, null, $site->id, $sup->id, [['stock_item_id' => $item->id, 'qty' => '10', 'unit_cost' => '10']], null, null);
        $p->transition($mgr, $po, 'submit');
        $other = $this->user('manager');
        $p->transition($other, $po, 'approve');
        $line = $po->lines()->first();
        $p->receive($other, $po, 'k', [$line->id => '10'], null, null);
        $inv = app(InvoiceService::class)->enter($mgr, $po->refresh(), 'INV-1', now()->toDateString(), '100.00', [['purchase_order_line_id' => $line->id, 'qty' => '10', 'unit_cost' => '10']]);
        app(InvoiceService::class)->act($other, $inv, 'approve');

        return [app(FinanceService::class), $acct, $boss, $site, $inv->refresh()];
    }

    private function account(FinanceService $svc, $by, string $name, string $cur = 'KES', string $opening = '500'): \App\Models\FinancialAccount
    {
        return $svc->saveAccount($by, null, ['name' => $name, 'kind' => 'bank', 'currency' => $cur, 'opening' => $opening]);
    }

    public function test_accounts_are_validated_and_entries_drive_the_balance(): void
    {
        [$svc, $a] = $this->world();
        $bank = $this->account($svc, $a, 'Main bank');
        $this->assertSame(50000, $bank->balanceCents());
        foreach ([['name' => ''], ['name' => 'X', 'kind' => 'wallet'], ['name' => 'Y', 'kind' => 'bank', 'currency' => 'KE'], ['name' => 'Main bank', 'kind' => 'bank', 'currency' => 'KES']] as $bad) {
            try {
                $svc->saveAccount($a, null, $bad);
                $this->fail('accepted');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $svc->record($a, $bank->id, 'deposit', '100', 'SLIP-1', null);
        $svc->record($a, $bank->id, 'withdrawal', '50.50', null, 'Bank charges');
        $this->assertSame(54950, $bank->balanceCents());
        try {
            $svc->record($a, $bank->id, 'withdrawal', '50', null, '');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertSame(54950, $bank->balanceCents());
        }
        try {
            $svc->record($a, $bank->id, 'withdrawal', '9999', null, 'Too much');
            $this->fail('overdrawn');
        } catch (ApiError $e) {
            $this->assertSame('BELOW_ZERO', $e->errorCode);
            $this->assertSame(54950, $bank->balanceCents());
        }
        try {
            $svc->saveAccount($a, $bank, ['name' => 'Main bank', 'kind' => 'bank', 'currency' => 'USD']);
            $this->fail('currency changed');
        } catch (ValidationException) {
            $this->assertSame('KES', $bank->refresh()->currency);
        }
    }

    public function test_reversal_happens_once_and_only_for_deposits_and_withdrawals(): void
    {
        [$svc, $a, $boss] = $this->world();
        $bank = $this->account($svc, $a, 'Main bank', 'KES', '0');
        $dep = $svc->record($a, $bank->id, 'deposit', '80', null, null);
        try {
            $svc->reverse($this->user('manager'), $dep->id, 'Entered twice');
            $this->fail('manager reversed');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $svc->reverse($boss, $dep->id, 'Entered twice');
        $this->assertSame(0, $bank->balanceCents());
        try {
            $svc->reverse($boss, $dep->id, 'again');
            $this->fail('reversed twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertSame(0, $bank->balanceCents());
        }
        $rev = AccountEntry::where('type', 'reversal')->first();
        try {
            $svc->reverse($boss, $rev->id, 'x');
            $this->fail('reversed a reversal');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
    }

    public function test_transfers_move_money_between_accounts_of_the_same_currency_atomically(): void
    {
        [$svc, $a] = $this->world();
        $x = $this->account($svc, $a, 'Safe', 'KES', '200');
        $y = $this->account($svc, $a, 'Bank', 'KES', '0');
        $usd = $this->account($svc, $a, 'Dollar', 'USD', '0');
        $svc->transfer($a, $x->id, $y->id, '75', 'T-1', 'Banking');
        $this->assertSame(12500, $x->balanceCents());
        $this->assertSame(7500, $y->balanceCents());
        foreach ([[$x->id, $x->id, '1'], [$x->id, $usd->id, '1']] as [$f, $t, $amt]) {
            try {
                $svc->transfer($a, $f, $t, $amt, null, null);
                $this->fail('accepted');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        try {
            $svc->transfer($a, $x->id, $y->id, '1000', null, null);
            $this->fail('overdrawn');
        } catch (ApiError $e) {
            $this->assertSame('BELOW_ZERO', $e->errorCode);
            $this->assertSame(12500, $x->balanceCents());
            $this->assertSame(7500, $y->balanceCents());   // nothing half-done
        }
    }

    public function test_a_payment_batch_goes_prepared_approved_paid_and_settles_invoices_once(): void
    {
        [$svc, $a, $boss, , $inv] = $this->world();
        $bank = $this->account($svc, $a, 'Main bank');
        $b = $svc->createBatch($a, $bank->id, [$inv->id]);
        $this->assertSame(10000, $b->total_cents);
        $this->assertSame($b->id, $inv->refresh()->payment_batch_id);
        try {
            $svc->createBatch($a, $bank->id, [$inv->id]);
            $this->fail('invoice in two batches');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        try {
            $svc->batchAction($a, $b, 'approve');
            $this->fail('self approval');
        } catch (ApiError $e) {
            $this->assertSame('SELF_APPROVAL', $e->errorCode);
        }
        try {
            $svc->batchAction($boss, $b, 'pay', null, 'REF');
            $this->fail('paid before approval');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $svc->batchAction($boss, $b, 'approve');
        try {
            $svc->batchAction($boss, $b, 'pay', null, '');
            $this->fail('no reference');
        } catch (ValidationException) {
            $this->assertSame(50000, $bank->balanceCents());
        }
        $svc->batchAction($boss, $b, 'pay', null, 'EFT-991');
        $this->assertSame(40000, $bank->balanceCents());
        $this->assertSame('paid', $inv->refresh()->status);
        try {
            $svc->batchAction($boss, $b, 'pay', null, 'EFT-991');
            $this->fail('paid twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertSame(40000, $bank->balanceCents());
        }
        $this->assertDatabaseHas('audit_log', ['action' => 'payment.pay']);
        $this->assertSame([], app(InvoiceService::class)->payables($a));

        $svc->batchAction($boss, $b, 'void', 'Paid the wrong supplier');
        $this->assertSame(50000, $bank->balanceCents());
        $this->assertSame('approved', $inv->refresh()->status);
        $this->assertNull($inv->payment_batch_id);
        $this->assertSame('voided', $b->refresh()->status);
    }

    public function test_insufficient_funds_currency_and_cancelling(): void
    {
        [$svc, $a, $boss, , $inv] = $this->world();
        $poor = $this->account($svc, $a, 'Petty', 'KES', '10');
        $usd = $this->account($svc, $a, 'Dollar', 'USD', '5000');
        try {
            $svc->createBatch($a, $usd->id, [$inv->id]);
            $this->fail('currency mismatch');
        } catch (ApiError $e) {
            $this->assertSame('CURRENCY_MISMATCH', $e->errorCode);
            $this->assertNull($inv->refresh()->payment_batch_id);
        }
        $b = $svc->createBatch($a, $poor->id, [$inv->id]);
        $svc->batchAction($boss, $b, 'approve');
        try {
            $svc->batchAction($boss, $b, 'pay', null, 'R1');
            $this->fail('not enough money');
        } catch (ApiError $e) {
            $this->assertSame('BELOW_ZERO', $e->errorCode);
            $this->assertSame('approved', $b->refresh()->status);
            $this->assertSame('approved', $inv->refresh()->status);
        }
        try {
            $svc->batchAction($a, $b, 'cancel', '');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->batchAction($a, $b, 'cancel', 'Wait for funds');
        $this->assertNull($inv->refresh()->payment_batch_id);   // free to be batched again
        $this->assertNotNull($svc->createBatch($a, $poor->id, [$inv->id]));
    }

    public function test_supplier_balances_permissions_and_site_scope(): void
    {
        [$svc, $a, $boss, $site, $inv] = $this->world();
        $bal = $svc->supplierBalances($a);
        $this->assertSame(10000, $bal[0]['owed_cents']);
        $this->assertSame(0, $bal[0]['paid_cents']);
        $bank = $this->account($svc, $a, 'Main bank');
        $b = $svc->createBatch($a, $bank->id, [$inv->id]);
        $svc->batchAction($boss, $b, 'approve');
        $svc->batchAction($boss, $b, 'pay', null, 'R9');
        $bal = $svc->supplierBalances($a);
        $this->assertSame(0, $bal[0]['owed_cents']);
        $this->assertSame(10000, $bal[0]['paid_cents']);

        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->get(route('finance.accounts'))->assertForbidden();
        try {
            $svc->saveAccount($this->user('manager'), null, ['name' => 'N', 'kind' => 'cash', 'currency' => 'KES']);
            $this->assertTrue(true);   // managers may manage accounts…
            $svc->batchAction($this->user('manager'), $b, 'void', 'x');
            $this->fail('manager voided a payment');   // …but not approve or void payments
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        [$other] = $this->site('BBB');
        $m = $this->user('accountant', ['all_sites' => false]);
        $m->sites()->sync([$other->id]);
        $this->actingAs($m)->get(route('finance.account', $bank))->assertForbidden();   // head-office account, site-limited user
        $this->assertSame([], $svc->supplierBalances($m));
    }

    public function test_the_screens_work(): void
    {
        [$svc, $a, $boss, , $inv] = $this->world();
        $this->actingAs($a);
        $this->post(route('finance.accounts.save'), ['name' => 'Main bank', 'kind' => 'bank', 'currency' => 'kes', 'opening' => '300', 'is_active' => '1'])->assertRedirect();
        $bank = \App\Models\FinancialAccount::firstOrFail();
        foreach (['finance.accounts', 'finance.payments', 'finance.payment.new'] as $n) {
            $this->get(route($n))->assertOk();
        }
        $this->get(route('finance.account', $bank))->assertOk()->assertSee('Main bank');
        $this->post(route('finance.record', $bank), ['type' => 'deposit', 'amount' => '20'])->assertRedirect();
        $this->post(route('finance.payment.create'), ['account' => $bank->id, 'invoices' => [$inv->id]])->assertRedirect();
        $b = PaymentBatch::firstOrFail();
        $this->get(route('finance.payment', $b))->assertOk()->assertSee($b->number);
        $this->post(route('finance.payment.act', [$b, 'approve']))->assertSessionHasErrors('form');
        $this->actingAs($boss)->post(route('finance.payment.act', [$b, 'approve']))->assertRedirect();
        $this->post(route('finance.payment.act', [$b, 'pay']), ['reference' => 'EFT-1'])->assertRedirect();
        $this->assertSame('paid', SupplierInvoice::firstOrFail()->status);
        $this->assertSame(22000, $bank->balanceCents());
    }
}
