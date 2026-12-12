<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\AccountEntryDocument;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\ShiftCashPlacement;
use App\Models\Site;
use App\Services\CashHandlingService;
use App\Services\PostingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Cash after a shift: into a safe or banked with a slip, out of a safe for petty cash, banking, a payment or another reason, and into the books. */
class CashHandlingTest extends TestCase
{
    private function world(): array
    {
        Storage::fake('local');
        [$site] = $this->site('AAA');
        $u = $this->user('owner');
        $shift = Shift::create(['site_id' => $site->id, 'pos_shift_id' => 1, 'cashier' => 'Kerry', 'status' => 'closed', 'opened_at' => now()->subHours(8), 'closed_at' => now()->subHour(), 'opening_cents' => 0,
            'expected_cents' => 600000, 'counted_cents' => 600000, 'variance_cents' => 0, 'count_result' => 'exact', 'count_attempts' => 1, 'review_status' => 'verified', 'reviewed_by' => $u->id, 'reviewed_at' => now()]);
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => 11, 'status' => 'closed', 'waiter' => 'Kerry', 'pos_shift_id' => 1, 'closed_at' => now()->subHours(2), 'subtotal_cents' => 600000, 'total_cents' => 600000,
            'business_date' => now()->toDateString()]);
        SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => 1, 'pos_order_id' => 11, 'method' => 'cash', 'tender_label' => 'Cash', 'amount_cents' => 600000, 'refunded_cents' => 0]);
        SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => 'Lemon cake', 'qty' => 1, 'unit_cents' => 600000, 'total_cents' => 600000]);
        $safe = FinancialAccount::create(['name' => 'Office safe', 'kind' => 'safe', 'currency' => 'KES', 'site_id' => $site->id, 'is_active' => true]);
        $bank = FinancialAccount::create(['name' => 'Equity bank', 'kind' => 'bank', 'currency' => 'KES', 'site_id' => $site->id, 'is_active' => true]);
        $petty = FinancialAccount::create(['name' => 'Petty cash', 'kind' => 'petty', 'currency' => 'KES', 'site_id' => $site->id, 'is_active' => true]);

        return [$u, $shift, $safe, $bank, $petty, app(CashHandlingService::class)];
    }

    private function refused(callable $fn): bool
    {
        try {
            $fn();
        } catch (ValidationException) {
            return true;
        }

        return false;
    }

    public function test_cash_goes_into_the_safe_up_to_what_the_shift_took_and_no_more(): void
    {
        [$u, $shift, $safe, , , $svc] = $this->world();
        $this->assertSame(['collected' => 600000, 'placed' => 0, 'left' => 600000], $svc->position($shift));
        $this->assertTrue($this->refused(fn () => $svc->place($u, $shift, $safe->id, 7000, null, null, null)));
        $svc->place($u, $shift, $safe->id, 4000, null, null, null);
        $this->assertSame(400000, $safe->balanceCents());
        $this->assertSame(200000, $svc->position($shift)['left']);
        $this->assertSame('shift_deposit', AccountEntry::where('financial_account_id', $safe->id)->value('type'));
        $this->assertCount(1, $svc->outstanding($u));
    }

    public function test_a_shift_that_is_not_accepted_has_no_cash_to_place(): void
    {
        [$u, $shift, $safe, , , $svc] = $this->world();
        $shift->update(['review_status' => null]);
        $this->assertSame(0, $svc->position($shift->fresh())['collected']);
        $this->expectException(\App\Support\ApiError::class);
        $svc->place($u, $shift->fresh(), $safe->id, 10, null, null, null);
    }

    public function test_banking_needs_the_reference_and_the_slip_and_keeps_the_slip(): void
    {
        [$u, $shift, , $bank, , $svc] = $this->world();
        $this->assertTrue($this->refused(fn () => $svc->place($u, $shift, $bank->id, 1000, '', null, null)));
        $this->assertTrue($this->refused(fn () => $svc->place($u, $shift, $bank->id, 1000, 'SLIP-1', null, null)));
        $p = $svc->place($u, $shift, $bank->id, 1000, 'SLIP-1', 'Morning banking', UploadedFile::fake()->image('slip.jpg'));
        $this->assertSame('bank', $p->kind);
        $this->assertSame(100000, $bank->balanceCents());
        $doc = AccountEntryDocument::where('account_entry_id', $p->account_entry_id)->firstOrFail();
        Storage::disk('local')->assertExists($doc->path);
        $this->assertTrue($this->refused(fn () => $svc->place($u, $shift, $bank->id, 1000, 'X', null, UploadedFile::fake()->create('slip.exe', 10))));
    }

    public function test_undoing_a_placement_frees_the_cash_to_be_placed_again(): void
    {
        [$u, $shift, $safe, , , $svc] = $this->world();
        $p = $svc->place($u, $shift, $safe->id, 2000, null, null, null);
        $svc->undoPlacement($u, $p, 'Wrong safe');
        $this->assertSame(0, $safe->balanceCents());
        $this->assertSame(600000, $svc->position($shift)['left']);
        $this->assertNotNull($p->fresh()->reversed_at);
    }

    public function test_withdrawing_from_a_safe_for_each_purpose(): void
    {
        [$u, $shift, $safe, $bank, $petty, $svc] = $this->world();
        $svc->place($u, $shift, $safe->id, 5000, null, null, null);
        $svc->withdraw($u, $safe, 'petty_top_up', 500, $petty->id, null, null, null, 'Weekly top-up', null);
        $this->assertSame(50000, $petty->balanceCents());
        $this->assertTrue($this->refused(fn () => $svc->withdraw($u, $safe, 'banking', 1000, $bank->id, null, null, '', null, null)));
        $svc->withdraw($u, $safe, 'banking', 1000, $bank->id, null, null, 'DEP-9', null, UploadedFile::fake()->image('slip.png'));
        $this->assertSame(100000, $bank->balanceCents());
        $cat = ExpenseCategory::create(['name' => 'Repairs']);
        $this->assertTrue($this->refused(fn () => $svc->withdraw($u, $safe, 'payment', 100, null, $cat->id, '', null, null, null)));
        $svc->withdraw($u, $safe, 'payment', 300, null, $cat->id, 'Plumber', null, 'Tap', null);
        $this->assertTrue($this->refused(fn () => $svc->withdraw($u, $safe, 'other', 100, null, null, null, null, '', null)));
        $svc->withdraw($u, $safe, 'other', 100, null, null, null, null, 'Float for the bar', null);
        $this->assertSame(500000 - 50000 - 100000 - 30000 - 10000, $safe->balanceCents());
        $this->assertTrue($this->refused(fn () => $svc->withdraw($u, $petty, 'other', 1, null, null, null, null, 'x', null)), 'only a safe is withdrawn from');
    }

    public function test_the_books_follow_a_placement_and_a_safe_payment(): void
    {
        [$u, $shift, $safe, , , $svc] = $this->world();
        $svc->place($u, $shift, $safe->id, 5000, null, null, null);
        $cat = ExpenseCategory::create(['name' => 'Repairs']);
        $svc->withdraw($u, $safe, 'payment', 300, null, $cat->id, 'Plumber', null, 'Tap', null);
        app(PostingService::class)->sync($u);
        $dep = AccountEntry::where('type', 'shift_deposit')->firstOrFail();
        $j = JournalEntry::where('source_type', 'account_entry')->where('source_id', $dep->id)->firstOrFail();
        $this->assertSame(500000, (int) $j->lines->sum('debit_cents'));
        $this->assertSame(500000, (int) $j->lines->sum('credit_cents'));
        $pay = AccountEntry::where('type', 'safe_payment')->firstOrFail();
        $this->assertNotNull(JournalEntry::where('source_type', 'account_entry')->where('source_id', $pay->id)->first());
    }

    public function test_the_periods_page_opens_with_a_closed_month(): void
    {
        $u = $this->user('owner');
        \App\Models\GlPeriod::create(['period' => now()->startOfMonth()->subMonth()->format('Y-m'), 'status' => 'closed', 'changed_by' => $u->id, 'changed_at' => now(), 'reason' => 'Month end']);
        $this->actingAs($u)->get(route('accounting.periods'))->assertOk()->assertSee('Closed');
    }
}
