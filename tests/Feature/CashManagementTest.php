<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\PettyVoucher;
use App\Models\RecurringBill;
use App\Models\RecurringPayment;
use App\Services\FinanceService;
use App\Services\PettyCashService;
use App\Services\RecurringBillService;
use App\Services\TxnDelete;
use App\Support\ApiError;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Cash locations, petty cash vouchers and standing payments that make their own bills. */
class CashManagementTest extends TestCase
{
    private function fin(): FinanceService
    {
        return app(FinanceService::class);
    }

    private function setup2(): array
    {
        $acct = $this->user('accountant');
        $mgr = $this->user('manager');
        [$site] = $this->site('AAA');
        $bank = $this->fin()->saveAccount($acct, null, ['name' => 'Equity bank', 'kind' => 'bank', 'currency' => 'KES', 'site_id' => $site->id, 'opening' => '100000']);
        $petty = $this->fin()->saveAccount($acct, null, ['name' => 'Kitchen petty cash', 'kind' => 'petty', 'currency' => 'KES', 'site_id' => $site->id, 'float' => '5000', 'custodian_id' => $mgr->id, 'notes' => 'Office drawer']);
        $cat = ExpenseCategory::create(['name' => 'Cleaning', 'is_active' => true]);

        return [$acct, $mgr, $site, $bank, $petty, $cat];
    }

    public function test_new_cash_location_kinds_and_float_are_saved(): void
    {
        [$acct, $mgr, $site, , $petty] = $this->setup2();
        $this->assertSame(500000, $petty->float_cents);
        $this->assertSame($mgr->id, $petty->custodian_id);
        foreach (['safe', 'till', 'mobile'] as $k) {
            $a = $this->fin()->saveAccount($acct, null, ['name' => "L-$k", 'kind' => $k, 'currency' => 'KES', 'site_id' => $site->id]);
            $this->assertContains($k, FinanceService::CASH_KINDS);
            $this->assertSame($k, $a->kind);
        }
    }

    public function test_float_top_up_then_voucher_flow_with_a_second_approver(): void
    {
        [$acct, $mgr, $site, $bank, $petty, $cat] = $this->setup2();
        $svc = app(PettyCashService::class);
        $svc->topUp($acct, $petty->id, $bank->id);                                  // empty box: tops up to the float
        $this->assertSame(500000, $petty->balanceCents());
        $this->assertSame(9500000, $bank->balanceCents());

        $v = $svc->save($mgr, null, ['financial_account_id' => $petty->id, 'payee' => 'Mama Safi', 'expense_category_id' => $cat->id, 'description' => 'Mops', 'voucher_date' => now()->toDateString(), 'amount' => '350.50', 'tax' => '48.34', 'receipt_ref' => 'R-9']);
        $this->assertSame('draft', $v->status);
        $svc->act($mgr, $v, 'submit');
        $this->assertSame('FORBIDDEN', $this->tryCode(fn () => $svc->act($mgr, $v, 'approve'), 'x'));   // a manager has no approval right
        $svc->act($acct, $v, 'approve');
        $v = $svc->act($acct, $v, 'pay');
        $this->assertSame('paid', $v->status);
        $this->assertSame(500000 - 35050, $petty->balanceCents());
        $this->assertSame(1, AccountEntry::where('ref_type', 'petty_voucher')->where('ref_id', $v->id)->where('type', 'voucher')->count());

        $svc->act($acct, $v, 'void', 'wrong amount');
        $this->assertSame(500000, $petty->balanceCents());
        $this->assertSame('voided', $v->fresh()->status);
    }

    public function test_requester_with_approval_right_cannot_approve_own_voucher(): void
    {
        [$acct, , , , $petty, $cat] = $this->setup2();
        $svc = app(PettyCashService::class);
        $this->fin()->record($acct, $petty->id, 'deposit', '1000', null, null);
        $v = $svc->save($acct, null, ['financial_account_id' => $petty->id, 'payee' => 'X', 'expense_category_id' => $cat->id, 'description' => 'Y', 'voucher_date' => now()->toDateString(), 'amount' => '10']);
        $svc->act($acct, $v, 'submit');
        $this->expectException(ApiError::class);
        $svc->act($acct, $v, 'approve');
    }

    public function test_voucher_cannot_overdraw_a_cash_location_or_use_a_bank_account(): void
    {
        [$acct, $mgr, , $bank, $petty, $cat] = $this->setup2();
        $svc = app(PettyCashService::class);
        $v = $svc->save($mgr, null, ['financial_account_id' => $petty->id, 'payee' => 'X', 'expense_category_id' => $cat->id, 'description' => 'Y', 'voucher_date' => now()->toDateString(), 'amount' => '50']);
        $svc->act($mgr, $v, 'submit');
        $svc->act($acct, $v, 'approve');
        $this->assertSame('BELOW_ZERO', $this->tryCode(fn () => $svc->act($acct, $v, 'pay'), 'BELOW_ZERO'));
        $this->expectException(ValidationException::class);
        $svc->save($mgr, null, ['financial_account_id' => $bank->id, 'payee' => 'X', 'expense_category_id' => $cat->id, 'description' => 'Y', 'voucher_date' => now()->toDateString(), 'amount' => '5']);
    }

    public function test_draft_voucher_can_be_deleted_but_paid_cannot(): void
    {
        [$acct, $mgr, , , $petty, $cat] = $this->setup2();
        $svc = app(PettyCashService::class);
        $this->fin()->record($acct, $petty->id, 'deposit', '100', null, null);
        $v = $svc->save($mgr, null, ['financial_account_id' => $petty->id, 'payee' => 'X', 'expense_category_id' => $cat->id, 'description' => 'Y', 'voucher_date' => now()->toDateString(), 'amount' => '10']);
        $this->assertTrue(TxnDelete::can($mgr, 'petty_voucher', $v));
        $svc->act($mgr, $v, 'submit');
        $svc->act($acct, $v, 'approve');
        $svc->act($acct, $v, 'pay');
        $this->assertNotNull(TxnDelete::blocker($acct, 'petty_voucher', $v->fresh()));
    }

    private function template(array $over = []): RecurringPayment
    {
        $acct = $this->user('accountant');
        [$site] = [\App\Models\Site::first() ?? $this->site('AAA')[0]];
        $cat = ExpenseCategory::firstOrCreate(['name' => 'Rent'], ['is_active' => true]);

        return app(RecurringBillService::class)->save($acct, null, $over + ['name' => 'Shop rent', 'payee' => 'Landlord Ltd', 'expense_category_id' => $cat->id, 'site_id' => $site->id, 'amount' => '85000', 'currency' => 'KES', 'frequency' => 'monthly',
            'due_day' => 5, 'starts_on' => now()->startOfMonth()->toDateString(), 'lead_days' => 60, 'method' => 'cheque']);
    }

    public function test_bills_are_generated_once_per_period_and_never_duplicated(): void
    {
        $p = $this->template();
        $svc = app(RecurringBillService::class);
        $first = RecurringBill::where('recurring_payment_id', $p->id)->count();
        $this->assertGreaterThanOrEqual(2, $first);                                   // 60 days of lead makes this month and the next
        $this->assertSame(0, $svc->generate());
        $this->assertSame(0, $svc->generate());
        $this->assertSame($first, RecurringBill::where('recurring_payment_id', $p->id)->count());
        $this->assertSame(8500000, (int) RecurringBill::where('recurring_payment_id', $p->id)->first()->amount_cents);
    }

    public function test_due_dates_follow_the_frequency_and_short_months(): void
    {
        $p = new RecurringPayment(['frequency' => 'quarterly', 'due_day' => 31, 'starts_on' => '2027-01-01', 'ends_on' => null]);
        $p->starts_on = \Carbon\Carbon::parse('2027-01-01');
        $d = array_map(fn ($x) => $x->toDateString(), RecurringBillService::dueDates($p, CarbonImmutable::parse('2027-12-31')));
        $this->assertSame(['2027-01-31', '2027-04-30', '2027-07-31', '2027-10-31'], $d);
    }

    public function test_cheque_bill_is_paid_from_bank_and_posts_one_entry(): void
    {
        [$acct, , $site, $bank] = $this->setup2();
        $this->fin()->record($acct, $bank->id, 'deposit', '1000', null, null);
        $p = $this->template();
        $svc = app(RecurringBillService::class);
        $b = RecurringBill::where('recurring_payment_id', $p->id)->orderBy('due_date')->first();
        $this->assertSame('CHEQUE_REF', $this->tryCode(fn () => $svc->pay($acct, $b, $bank->id, 'cheque', ''), 'CHEQUE_REF', true));
        $paid = $svc->pay($acct, $b, $bank->id, 'cheque', 'CHQ 00123');
        $this->assertSame('paid', $paid->status);
        $this->assertSame('CHQ 00123', $paid->reference);
        $this->assertSame(1, AccountEntry::where('ref_type', 'recurring_bill')->where('ref_id', $b->id)->where('type', 'bill_payment')->count());
        $this->assertTrue($this->tryCode(fn () => $svc->pay($acct, $paid, $bank->id, 'cheque', 'again'), 'BAD_STATE') === 'BAD_STATE');   // not twice

        $svc->unpay($acct, $paid, 'paid the wrong landlord');
        $this->assertSame('due', $b->fresh()->status);
        $this->assertSame(10000000 + 100000, $bank->balanceCents());                  // 100000.00 opening + 1000.00 deposit
    }

    public function test_method_must_match_the_account_kind_and_metered_bills_take_the_real_amount(): void
    {
        [$acct, , $site, $bank, $petty] = $this->setup2();
        $this->fin()->record($acct, $petty->id, 'deposit', '5000', null, null);
        $p = $this->template(['name' => 'Water', 'payee' => 'Nairobi Water', 'is_variable' => '1', 'amount' => '0', 'method' => 'cash', 'due_day' => 10]);
        $svc = app(RecurringBillService::class);
        $b = RecurringBill::where('recurring_payment_id', $p->id)->orderBy('due_date')->first();
        $this->assertSame('VALIDATION', $this->tryCode(fn () => $svc->pay($acct, $b, $bank->id, 'cash', null), 'x'));    // cash cannot come from a bank account
        $svc->amend($acct, $b, ['amount' => '1234.50', 'due_date' => $b->due_date->toDateString(), 'invoice_ref' => 'MTR-77']);
        $svc->pay($acct, $b->fresh(), $petty->id, 'cash', null);
        $this->assertSame(500000 - 123450, $petty->balanceCents());
    }

    public function test_skipping_a_bill_keeps_it_on_record_and_it_is_not_made_again(): void
    {
        $p = $this->template();
        $acct = $this->user('accountant');
        $svc = app(RecurringBillService::class);
        $b = RecurringBill::where('recurring_payment_id', $p->id)->orderBy('due_date')->first();
        $svc->cancel($acct, $b, 'landlord waived');
        $this->assertSame('cancelled', $b->fresh()->status);
        $this->assertSame(0, $svc->generate());
    }

    public function test_stopped_template_makes_no_bills_and_pages_load(): void
    {
        $p = $this->template();
        $acct = $this->user('accountant');
        app(RecurringBillService::class)->setActive($acct, $p, false);
        RecurringBill::query()->delete();
        $this->assertSame(0, app(RecurringBillService::class)->generate());
        foreach (['cash.position', 'bills.index', 'bills.templates', 'bills.template.new', 'petty.index', 'petty.new'] as $name) {
            $this->actingAs($acct)->get(route($name))->assertOk();
        }
        $this->actingAs($acct)->get(route('bills.index', ['range' => 'month']))->assertOk();
    }

    private function tryCode(callable $fn, string $want, bool $validation = false): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode ?? $e->getCode() ?: 'ERR';
        } catch (ValidationException $e) {
            return $validation ? $want : 'VALIDATION';
        }

        return 'NONE';
    }
}
