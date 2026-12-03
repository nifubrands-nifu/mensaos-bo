<?php

namespace Tests\Feature;

use App\Models\ExpenseReceipt;
use App\Services\ExpensePolicyService;
use App\Services\ExpenseReceiptService;
use App\Services\ExpenseReportService;
use App\Services\ExpenseService;
use App\Services\FinanceReportService;
use App\Services\ReceiptOcrService;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Receipts on claims, suggestions from the reader, policy limits, duplicate flags and the expense reports. */
class ExpenseReceiptsPolicyTest extends TestCase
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

    private function claim($by, $site, $cat, string $amt = '100.00', array $over = [])
    {
        return app(ExpenseService::class)->save($by, null, $over + ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Supplies', 'expense_date' => now()->toDateString(), 'amount' => $amt]);
    }

    public function test_the_reader_finds_total_tax_date_and_receipt_number(): void
    {
        $f = app(ReceiptOcrService::class)->parse("QUICKMART LTD\nReceipt No: 88231\nDate: 12/03/2026\nVAT 16%  16.00\nTOTAL KES 116.00\n");
        $this->assertEquals(116.0, (float) $f['total']);
        $this->assertEquals(16.0, (float) $f['tax']);
        $this->assertSame('2026-03-12', $f['date']);
        $this->assertSame('88231', $f['receipt_no']);
    }

    public function test_a_receipt_is_attached_by_the_claimant_only_and_suggestions_are_applied_only_on_request(): void
    {
        Storage::fake('local');
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('S1');
        $cat = app(ExpenseService::class)->saveCategory($acct, null, 'Cleaning', true);
        $x = $this->claim($mgr, $site, $cat);
        $svc = app(ExpenseReceiptService::class);
        $file = UploadedFile::fake()->create('r.pdf', 20, 'application/pdf');
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->attach($acct, $x, $file)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->attach($mgr, $x, UploadedFile::fake()->create('r.exe', 5))));
        $r = $svc->attach($mgr, $x, $file);
        $this->assertSame(64, strlen($r->sha256));
        $this->assertIsString($svc->open($mgr, $r));
        $r->update(['ocr_status' => 'suggested', 'ocr_json' => ['total' => 250.5, 'tax' => 34.55, 'receipt_no' => 'A-9']]);
        $this->assertSame(10000, $x->fresh()->amount_cents);
        $svc->apply($mgr, $x, $r->fresh());
        $this->assertSame(25050, $x->fresh()->amount_cents);
        $this->assertSame('A-9', $x->fresh()->receipt_ref);
    }

    public function test_a_claim_over_the_receipt_threshold_cannot_be_submitted_without_a_file(): void
    {
        Storage::fake('local');
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('S1');
        $es = app(ExpenseService::class);
        $cat = $es->saveCategory($acct, null, 'Travel', true);
        app(ExpensePolicyService::class)->saveLimits($acct, $cat, '', '500');
        $x = $this->claim($mgr, $site, $cat, '800.00');
        $this->assertSame('INVALID', $this->code(fn () => $es->act($mgr, $x, 'submit')));
        app(ExpenseReceiptService::class)->attach($mgr, $x, UploadedFile::fake()->create('r.pdf', 20, 'application/pdf'));
        $es->act($mgr, $x->fresh(), 'submit');
        $this->assertSame('submitted', $x->fresh()->status);
        $small = $this->claim($mgr, $site, $cat, '300.00', ['description' => 'Small']);
        $es->act($mgr, $small, 'submit');
        $this->assertSame('submitted', $small->fresh()->status);
    }

    public function test_over_limit_and_duplicate_claims_are_flagged_and_approval_needs_a_reason(): void
    {
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('S1');
        $es = app(ExpenseService::class);
        $cat = $es->saveCategory($acct, null, 'Meals', true);
        app(ExpensePolicyService::class)->saveLimits($acct, $cat, '1000', '');
        $a = $this->claim($mgr, $site, $cat, '1500.00');
        $es->act($mgr, $a, 'submit');
        $this->assertContains('over_limit', $a->fresh()->policy_flags);
        $b = $this->claim($mgr, $site, $cat, '1500.00');
        $es->act($mgr, $b, 'submit');
        $this->assertContains('duplicate_claim', $b->fresh()->policy_flags);
        $this->assertSame('INVALID', $this->code(fn () => $es->act($acct, $a->fresh(), 'approve')));
        $es->act($acct, $a->fresh(), 'approve', 'Client dinner, agreed with the owner');
        $this->assertSame('approved', $a->fresh()->status);
        $clean = $this->claim($mgr, $site, $cat, '200.00', ['description' => 'Tea']);
        $es->act($mgr, $clean, 'submit');
        $this->assertNull($clean->fresh()->policy_flags);
    }

    public function test_the_same_receipt_picture_on_two_claims_is_flagged(): void
    {
        Storage::fake('local');
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('S1');
        $es = app(ExpenseService::class);
        $cat = $es->saveCategory($acct, null, 'Fuel', true);
        $one = $this->claim($mgr, $site, $cat, '100.00');
        $two = $this->claim($mgr, $site, $cat, '110.00', ['description' => 'Other']);
        $svc = app(ExpenseReceiptService::class);
        $svc->attach($mgr, $one, UploadedFile::fake()->createWithContent('a.pdf', 'same bytes'));
        $svc->attach($mgr, $two, UploadedFile::fake()->createWithContent('b.pdf', 'same bytes'));
        $this->assertContains('duplicate_receipt', app(ExpensePolicyService::class)->flags($two->fresh()));
    }

    public function test_the_expense_reports_run_and_need_finance_access(): void
    {
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('S1');
        $es = app(ExpenseService::class);
        $cat = $es->saveCategory($acct, null, 'Repairs', true);
        $x = $this->claim($mgr, $site, $cat, '400.00');
        $es->act($mgr, $x, 'submit');
        $es->act($acct, $x->fresh(), 'approve');
        $rep = app(FinanceReportService::class);
        foreach (array_keys(ExpenseReportService::TYPES) as $t) {
            $out = $rep->run($acct, $t, []);
            $this->assertArrayHasKey('rows', $out, $t);
        }
        $this->assertSame(40000, $rep->run($acct, 'expense_by_category', [])['rows'][0]['total']);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $rep->run($this->user('cashier'), 'expense_by_branch', [])));
    }
}
