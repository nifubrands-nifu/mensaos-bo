<?php

namespace Tests\Feature;

use App\Models\CorporateAccount;
use App\Models\CreditLimitRequest;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\LedgerStockReconciliation;
use App\Services\AccountingService;
use App\Services\ChartService;
use App\Services\CorporateAccountService;
use App\Services\CreditLimitService;
use App\Services\FinanceReportService;
use App\Services\InvoiceService;
use App\Services\PostingService;
use App\Services\PurchasingService;
use App\Services\StockReconService;
use App\Services\TaxService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Input VAT on supplier invoices, credit limit increase approvals, and the stock to ledger reconciliation. */
class VatRecreditStockReconTest extends TestCase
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

    private function bal(string $key): int
    {
        return app(ChartService::class)->balanceCents(ChartService::byKey($key));
    }

    /** @return array{0: \App\Models\Site, 1: \App\Models\SupplierInvoice, 2: \App\Models\User} an approved invoice of 21.60 (VAT inside) for goods received at 18.00 */
    private function approvedInvoice(): array
    {
        Setting::put('require_second_approver', true);
        app(TaxService::class)->seed();
        $a = $this->user('manager');
        $b = $this->user('manager');
        [$site] = $this->site('VAT');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $line = $po->lines()->first();
        $p->receive($b, $po, 'k1', [$line->id => '12'], 'DN-1', null);
        $inv = app(InvoiceService::class)->enter($a, $po->refresh(), 'INV-1', now()->toDateString(), '21.60', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50']]);
        app(InvoiceService::class)->act($b, $inv, 'approve', 'ok');

        return [$site, $inv->refresh(), $this->user('owner')];
    }

    public function test_input_vat_on_a_supplier_invoice_goes_to_its_own_account(): void
    {
        [, $inv, $o] = $this->approvedInvoice();
        app(PostingService::class)->sync($o);
        $tax = (int) $inv->refresh()->tax_cents;
        $this->assertGreaterThan(0, $tax);
        $this->assertSame($tax, $this->bal('vat_in'));
        $this->assertSame(2160, $this->bal('ap'));
        $this->assertSame(0, $this->bal('grni'));
        $this->assertSame(2160 - $tax - 1800, $this->bal('price_variance'));
    }

    public function test_older_invoices_get_their_vat_moved_once(): void
    {
        [, $inv, $o] = $this->approvedInvoice();
        $post = app(PostingService::class);
        $post->sync($o);
        // pretend this invoice was posted before input VAT had its own account: remove the VAT line from its entry's effect
        $entry = JournalEntry::where('source_type', 'supplier_invoice')->where('source_id', $inv->id)->where('source_event', 'approved')->first();
        DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('gl_account_id', ChartService::byKey('vat_in')->id)->update(['gl_account_id' => ChartService::byKey('price_variance')->id]);
        $this->assertSame(0, $this->bal('vat_in'));
        $this->assertSame(1, $post->reclassInputVat());
        $this->assertSame((int) $inv->tax_cents, $this->bal('vat_in'));
        $this->assertSame(0, $post->reclassInputVat());
    }

    private function account(string $limit = '1000')
    {
        $co = app(\App\Services\CustomerService::class)->save($this->user('manager'), null, ['type' => 'company', 'display_name' => 'Acme Ltd '.random_int(100, 999)]);

        return app(CorporateAccountService::class)->save($this->user('accountant'), null, ['customer_id' => $co->id, 'credit_limit' => $limit, 'offline_limit' => '0', 'terms_days' => 30]);
    }

    public function test_a_higher_credit_limit_waits_for_someone_else(): void
    {
        $a = $this->account();
        $maker = $this->user('accountant');
        $svc = app(CorporateAccountService::class);
        $lim = app(CreditLimitService::class);
        $svc->save($maker, $a, ['credit_limit' => '5000', 'offline_limit' => '0', 'terms_days' => 30, 'reason' => 'Bigger contract']);
        $this->assertSame(100000, $a->refresh()->credit_limit_cents);
        $req = $lim->pendingFor($a);
        $this->assertSame(500000, (int) $req->requested_cents);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($maker, $a, ['credit_limit' => '6000', 'offline_limit' => '0', 'terms_days' => 30, 'reason' => 'Again'])));      // one at a time
        $this->assertSame('BAD_STATE', $this->code(fn () => $lim->decide($maker, $req, true, null)));                       // not the requester
        $this->assertSame('INVALID', $this->code(fn () => $lim->decide($this->user('accountant'), $req, false, '')));        // a refusal needs a reason
        $lim->decide($this->user('accountant'), $req, true, 'Seen the accounts');
        $this->assertSame(500000, $a->refresh()->credit_limit_cents);
        $this->assertSame('BAD_STATE', $this->code(fn () => $lim->decide($this->user('accountant'), $req->fresh(), true, null)));
    }

    public function test_a_lower_limit_is_immediate_and_a_refused_request_changes_nothing(): void
    {
        $a = $this->account('5000');
        $svc = app(CorporateAccountService::class);
        $svc->save($this->user('accountant'), $a, ['credit_limit' => '2000', 'offline_limit' => '0', 'terms_days' => 30, 'reason' => 'Slow payer']);
        $this->assertSame(200000, $a->refresh()->credit_limit_cents);
        $svc->save($this->user('accountant'), $a, ['credit_limit' => '3000', 'offline_limit' => '0', 'terms_days' => 30, 'reason' => 'Paid up']);
        $lim = app(CreditLimitService::class);
        $lim->decide($this->user('accountant'), $lim->pendingFor($a), false, 'Not yet');
        $this->assertSame(200000, $a->refresh()->credit_limit_cents);
        $this->assertNull($lim->pendingFor($a));
    }

    public function test_the_approver_must_be_within_their_authorisation_limit_and_temporary_increases_expire(): void
    {
        $a = $this->account();
        $maker = $this->user('accountant');
        $approver = $this->user('accountant');
        app(CorporateAccountService::class)->save($maker, $a, ['credit_limit' => '4000', 'offline_limit' => '0', 'terms_days' => 30, 'reason' => 'Season', 'valid_until' => now()->addDays(10)->toDateString()]);
        \App\Models\AuthorizationLimit::create(['action' => 'credit.limit', 'subject_type' => 'user', 'subject_key' => (string) $approver->id, 'max_cents' => 200000]);
        $lim = app(CreditLimitService::class);
        $req = $lim->pendingFor($a);
        $this->assertSame('OVER_LIMIT', $this->code(fn () => $lim->decide($approver, $req, true, null)));
        $lim->decide($this->user('accountant'), $req, true, null);
        $this->assertSame(400000, $a->refresh()->credit_limit_cents);
        CreditLimitRequest::where('id', $req->id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->assertSame(1, $lim->expire());
        $this->assertSame(100000, $a->refresh()->credit_limit_cents);
        $this->assertSame(0, $lim->expire());
    }

    private function stockPost(\App\Models\Site $site)
    {
        $p = app(PurchasingService::class);
        $a = $this->user('manager');
        $b = $this->user('manager');
        Setting::put('require_second_approver', true);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $p->receive($b, $po, 'k1', [$po->lines()->first()->id => '12'], 'DN-1', null);
    }

    public function test_the_stock_records_and_the_inventory_accounts_are_compared_and_explained(): void
    {
        [$site] = $this->site('STK');
        $o = $this->user('owner');
        $this->stockPost($site);
        $rec = app(StockReconService::class);
        $x = $rec->reconcile($o, now()->toDateString());
        $this->assertSame(1800, $x['total']['records']);
        $this->assertSame(0, $x['total']['ledger']);
        $this->assertSame(1800, $x['total']['unposted']);                                   // not posted yet: explained
        $this->assertTrue($x['total']['agrees']);
        app(PostingService::class)->sync($o);
        $x = $rec->reconcile($o, now()->toDateString());
        $this->assertSame(1800, $x['total']['ledger']);
        $this->assertSame(0, $x['total']['unposted']);
        $this->assertSame(0, $x['total']['unexplained']);
        // a manual journal to inventory is shown as such, and is explained rather than hidden
        $k = fn ($key) => ChartService::byKey($key)->id;
        app(AccountingService::class)->post(now()->toDateString(), 'Manual stock top-up', [['account' => $k('inventory'), 'debit' => 5000, 'credit' => 0, 'site' => $site->id], ['account' => $k('suspense'), 'debit' => 0, 'credit' => 5000, 'site' => $site->id]], ['source_type' => 'manual_test', 'source_id' => 1, 'source_event' => 'x', 'site_id' => $site->id]);
        $x = $rec->reconcile($o, now()->toDateString());
        $this->assertSame(5000, $x['total']['other']);
        $this->assertSame(-5000, $x['total']['diff']);
        $this->assertSame(0, $x['total']['unexplained']);
    }

    public function test_an_unexplained_difference_needs_an_explanation_to_sign_and_the_reports_run(): void
    {
        [$site] = $this->site('STK');
        $o = $this->user('owner');
        $this->stockPost($site);
        app(PostingService::class)->sync($o);
        $rec = app(StockReconService::class);
        DB::table('stock_ledger')->where('site_id', $site->id)->update(['unit_cost_cents' => 200]);        // records now disagree with what was posted
        $x = $rec->reconcile($o, now()->toDateString());
        $this->assertFalse($x['total']['agrees']);
        $this->assertSame('INVALID', $this->code(fn () => $rec->signOff($o, now()->toDateString(), null, '')));
        $rec->signOff($o, now()->toDateString(), null, 'Cost change being investigated');
        $this->assertSame(1, LedgerStockReconciliation::count());
        $this->assertSame('FORBIDDEN', $this->code(fn () => $rec->signOff($this->user('cashier'), now()->toDateString(), null, 'x')));
        $rep = app(FinanceReportService::class);
        foreach (array_keys(StockReconService::TYPES) as $t) {
            $this->assertArrayHasKey('rows', $rep->run($o, $t, []), $t);
        }
        $this->assertCount(1, $rep->run($o, 'stock_recon_history', [])['rows']);
    }
}
