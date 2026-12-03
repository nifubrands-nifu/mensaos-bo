<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\GiftCard;
use App\Models\GiftCardLedger;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\Voucher;
use App\Services\ChartService;
use App\Services\CorporateAccountService;
use App\Services\CustomerService;
use App\Services\FinanceService;
use App\Services\GiftCardService;
use App\Services\LedgerReportService;
use App\Services\LoyaltyService;
use App\Services\PostingService;
use App\Services\VoucherService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 15a: corporate accounts, loyalty, vouchers, gift cards, their ledger postings and the POS endpoints. */
class ProgramsTest extends TestCase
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

    private function customer(string $name, string $type = 'person', array $more = []): Customer
    {
        return app(CustomerService::class)->save($this->user('manager'), null, ['type' => $type, 'display_name' => $name] + $more);
    }

    private function account(?Customer $c = null, string $limit = '1000', string $offline = '100'): \App\Models\CorporateAccount
    {
        $c ??= $this->customer('Acme Ltd', 'company');

        return app(CorporateAccountService::class)->save($this->user('accountant'), null, ['customer_id' => $c->id, 'credit_limit' => $limit, 'offline_limit' => (string) min((float) $offline, (float) $limit), 'terms_days' => 30]);
    }

    private function sale(int $siteId, int $order, int $total, ?Customer $c = null, string $method = 'cash', int $tax = 0, ?string $day = null): Sale
    {
        $s = Sale::create(['site_id' => $siteId, 'pos_order_id' => $order, 'status' => 'closed', 'business_date' => $day ?? now()->toDateString(), 'closed_at' => now(), 'currency' => 'KES', 'subtotal_cents' => $total - $tax, 'tax_cents' => $tax, 'total_cents' => $total, 'paid_cents' => $total, 'customer_id' => $c?->id]);
        SalePayment::create(['site_id' => $siteId, 'pos_payment_id' => $order, 'pos_order_id' => $order, 'method' => $method, 'amount_cents' => $total]);

        return $s;
    }

    // ------------------------------------------------------------ corporate accounts

    public function test_an_account_needs_an_active_company_and_sensible_terms(): void
    {
        $acc = $this->user('accountant');
        $svc = app(CorporateAccountService::class);
        $co = $this->customer('Acme Ltd', 'company');
        $person = $this->customer('Jane Doe');
        $ok = ['customer_id' => $co->id, 'credit_limit' => '1000', 'offline_limit' => '100', 'terms_days' => 30];
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['customer_id' => $person->id] + $ok)));        // not a company
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['offline_limit' => '2000'] + $ok)));            // above the limit
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['terms_days' => 400] + $ok)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['credit_limit' => 'lots'] + $ok)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['billing_email' => 'nope'] + $ok)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('manager'), null, $ok)));
        $a = $svc->save($acc, null, $ok);
        $this->assertSame('ACC-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT), $a->number);
        $this->assertSame(100000, $a->credit_limit_cents);
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, $ok)));                                          // one account each
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, $a, ['credit_limit' => '2000'] + $ok)));               // a changed limit needs a reason
        $svc->save($acc, $a, ['credit_limit' => '2000', 'reason' => 'Annual review'] + $ok);
        $this->assertSame(100000, $a->refresh()->credit_limit_cents);                                                            // a higher limit waits for someone else
        $req = app(\App\Services\CreditLimitService::class)->pendingFor($a);
        $this->assertSame(200000, (int) $req->requested_cents);
        app(\App\Services\CreditLimitService::class)->decide($this->user('accountant'), $req, true, null);
        $this->assertSame(200000, $a->refresh()->credit_limit_cents);
        $this->assertDatabaseHas('audit_log', ['action' => 'account.update']);
    }

    public function test_the_till_asks_first_and_a_hold_uses_up_the_limit(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(CorporateAccountService::class);
        $co = $this->customer('Acme Ltd', 'company');
        $a = $this->account($co, '100');                                                                      // 10,000 cents
        $svc->addPerson($this->user('accountant'), $a, ['name' => 'Bob', 'card_number' => 'CARD-BOB', 'per_txn_limit' => '30']);
        $r = $svc->authorize($site, $co->number, 6000, 'O-1', 'key-00000001');
        $this->assertTrue($r['approved']);
        $this->assertSame(4000, $r['available_cents']);
        $again = $svc->authorize($site, $co->number, 6000, 'O-1', 'key-00000001');                             // a retry returns the same hold
        $this->assertTrue($again['repeat']);
        $this->assertSame(1, \App\Models\AccountAuthorization::count());
        $over = $svc->authorize($site, $co->number, 4500, 'O-2', 'key-00000002');
        $this->assertFalse($over['approved']);
        $this->assertSame('OVER_LIMIT', $over['code']);
        $this->assertTrue($svc->authorize($site, $co->number, 4000, 'O-3', 'key-00000003')['approved']);
        $bob = $svc->authorize($site, 'CARD-BOB', 1000, 'O-4', 'key-00000004');                                // nothing left
        $this->assertSame('OVER_LIMIT', $bob['code']);
        \App\Models\AccountAuthorization::query()->update(['expires_at' => now()->subMinute()]);               // holds lapse
        $this->assertSame('OVER_PERSON_LIMIT', $svc->authorize($site, 'CARD-BOB', 3500, 'O-5', 'key-00000005')['code']);
        $this->assertTrue($svc->authorize($site, 'CARD-BOB', 3000, 'O-5', 'key-00000006')['approved']);
        $this->assertSame('UNKNOWN', $svc->authorize($site, 'NOBODY', 100, 'O-6', 'key-00000007')['code']);
        $svc->setStatus($this->user('accountant'), $a, 'on_hold', 'Late payer');
        $this->assertSame('ON_HOLD', $svc->authorize($site, $co->number, 100, 'O-7', 'key-00000008')['code']);
        $this->assertSame(0, $svc->available($a->refresh()));
        $this->assertSame('INVALID', $this->code(fn () => $svc->authorize($site, $co->number, 0, 'O-8', 'key-00000009')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->authorize($site, $co->number, 100, 'O-8', 'short')));
    }

    public function test_sales_on_account_become_charges_and_later_changes_post_a_difference(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(CorporateAccountService::class);
        $co = $this->customer('Acme Ltd', 'company');
        $a = $this->account($co, '30');                                                                       // 3,000 cents
        $sale = $this->sale($site->id, 1, 5000, $co, 'account');
        $this->sale($site->id, 2, 900, $co, 'cash');                                                          // paid in cash: not a charge
        $this->sale($site->id, 3, 700, null, 'account');                                                      // no customer on it: ignored
        $r = $svc->syncCharges();
        $this->assertSame(1, $r['posted']);
        $this->assertSame(5000, $svc->balance($a));
        $this->assertTrue($a->refresh()->over_limit);                                                          // arrived after the fact, past the limit
        $this->assertSame(0, $svc->syncCharges()['posted']);
        SalePayment::where('pos_payment_id', 1)->update(['refunded_cents' => 2000]);
        $this->assertSame(1, $svc->syncCharges()['posted']);
        $this->assertSame(3000, $svc->balance($a));
        $sale->update(['status' => 'voided']);
        $this->assertSame(1, $svc->syncCharges()['posted']);
        $this->assertSame(0, $svc->balance($a));
        $this->assertFalse($a->refresh()->over_limit);
        $this->assertSame(3, CustomerLedger::count());
        $this->assertSame(0, $svc->syncCharges()['posted']);
    }

    public function test_payments_credits_reversals_statement_and_ageing(): void
    {
        [$site] = $this->site('AAA');
        $acc = $this->user('accountant');
        $svc = app(CorporateAccountService::class);
        $co = $this->customer('Acme Ltd', 'company');
        $a = $this->account($co, '10000');
        $bank = app(FinanceService::class)->saveAccount($acc, null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
        $this->sale($site->id, 1, 5000, $co, 'account', 0, now()->subDays(40)->toDateString());
        $this->sale($site->id, 2, 3000, $co, 'account');
        $svc->syncCharges();
        $age = $svc->ageing($a);
        $this->assertSame(5000, $age['d1_30']);                                                                // due 10 days ago
        $this->assertSame(3000, $age['current']);
        $this->assertSame(8000, $age['total']);
        $pay = $svc->payment($acc, $a, '50.00', $bank->id, 'SLIP-9');
        $this->assertSame(-5000, $pay->amount_cents);
        $this->assertSame(5000, $bank->refresh()->balanceCents());
        $age = $svc->ageing($a);
        $this->assertSame(0, $age['d1_30']);                                                                   // the oldest charge is settled first
        $this->assertSame(3000, $age['total']);
        $this->assertSame('INVALID', $this->code(fn () => $svc->payment($acc, $a, '10', $bank->id, ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->payment($acc, $a, '-5', $bank->id, 'X')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->payment($this->user('manager'), $a, '10', $bank->id, 'X')));
        $svc->adjust($acc, $a, 'credit', '10.00', 'Goodwill');
        $this->assertSame(2000, $svc->balance($a));
        $this->assertSame('INVALID', $this->code(fn () => $svc->adjust($acc, $a, 'credit', '10', '')));
        $adj = $svc->adjust($acc, $a, 'adjustment', '-5.00', 'Rounding');
        $this->assertSame(-500, $adj->amount_cents);
        // reversing the payment takes the money back out of the bank account, once
        $rev = $svc->reverse($acc, $pay->id, 'Cheque bounced');
        $this->assertSame(5000, $rev->amount_cents);
        $this->assertSame(0, $bank->refresh()->balanceCents());
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverse($acc, $pay->id, 'again')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverse($acc, $rev->id, 'undo')));
        $st = $svc->statement($a, now()->subDays(60)->toDateString(), now()->toDateString());
        $this->assertSame(0, $st['opening']);
        $this->assertSame($svc->balance($a), $st['closing']);
        $this->assertSame('INVALID', $this->code(fn () => $svc->statement($a, '2026-12-31', '2026-01-01')));
        $later = $svc->statement($a, now()->addDay()->toDateString(), now()->addDays(2)->toDateString());
        $this->assertSame($svc->balance($a), $later['opening']);
        $this->assertSame([], $later['rows']);
    }

    public function test_an_account_closes_only_at_zero_and_then_stays_closed(): void
    {
        $acc = $this->user('accountant');
        $svc = app(CorporateAccountService::class);
        $a = $this->account();
        $svc->adjust($acc, $a, 'adjustment', '10', 'Opening');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->setStatus($acc, $a, 'closed', 'Done')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->setStatus($acc, $a, 'closed', '')));
        $svc->adjust($acc, $a, 'credit', '10', 'Cleared');
        $svc->setStatus($acc, $a, 'closed', 'Contract ended');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->setStatus($acc, $a, 'active', 'Back')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->adjust($acc, $a, 'adjustment', '5', 'x')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($acc, $a, ['credit_limit' => '5', 'reason' => 'x'])));
    }

    // ------------------------------------------------------------ loyalty

    private function rule(array $over = [], ?string $from = null): void
    {
        app(LoyaltyService::class)->saveRule($this->user('manager'), $from ?? now()->toDateString(), $over + ['earn_unit' => '10', 'points_per_unit' => 1, 'redeem_value' => '0.50', 'expiry_months' => 1, 'min_redeem_points' => 5, 'tiers' => 'Silver,10,150', 'exclude_methods' => 'voucher', 'reason' => 'Launch']);
    }

    public function test_rules_are_versioned_and_validated(): void
    {
        $m = $this->user('manager');
        $svc = app(LoyaltyService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveRule($this->user('viewer'), now()->toDateString(), ['earn_unit' => '10', 'redeem_value' => '1', 'reason' => 'x'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['reason' => ''])));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['earn_unit' => '0'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['tiers' => 'Gold,abc,150'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['tiers' => "A,100,150\nB,50,200"])));       // must rise
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['tiers' => 'A,100,50'])));                  // multiplier below 100%
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['expiry_months' => 500])));
        $this->rule([], '2026-01-01');                                                                             // the first rule may start in the past
        $this->assertSame('INVALID', $this->code(fn () => $this->rule([], '2026-02-01')));                          // a later one may not
        $this->rule(['redeem_value' => '1'], now()->addDays(10)->toDateString());
        $this->assertSame(50, $svc->ruleOn(now()->toDateString())->redeem_value_cents);
        $this->assertSame(100, $svc->ruleOn(now()->addDays(10)->toDateString())->redeem_value_cents);               // the rule in force on the date applies
        $this->rule(['redeem_value' => '2'], now()->addDays(10)->toDateString());                                  // the same date replaces
        $this->assertSame(1, \App\Models\LoyaltyRule::where('effective_from', now()->addDays(10)->toDateString())->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'loyalty.rule_replace']);
    }

    public function test_points_are_earned_once_per_sale_and_follow_refunds_tiers_and_exclusions(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(LoyaltyService::class);
        $this->rule();
        $c = $this->customer('Jane Doe');
        $la = $svc->enroll($this->user('manager'), $c);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->enroll($this->user('manager'), $c)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->enroll($this->user('viewer'), $this->customer('Other'))));
        $s1 = $this->sale($site->id, 1, 11600, $c, 'cash', 1600);                                                   // 10,000 after tax = 10 points
        $this->assertSame(1, $svc->accrue()['posted']);
        $this->assertSame(10, $svc->balance($la));
        $this->assertSame(0, $svc->accrue()['posted']);                                                            // again: nothing
        $this->assertSame('Silver', $svc->tierFor($la->id)['name']);
        $this->sale($site->id, 2, 5000, $c);                                                                       // earns at the Silver rate: 5 x 150%
        $svc->accrue();
        $this->assertSame(10 + 7, $svc->balance($la));
        $s1->update(['refunded_cents' => 5800]);                                                                   // half of the first sale comes back
        SalePayment::where('pos_payment_id', 1)->update(['refunded_cents' => 5800]);
        $this->assertSame(1, $svc->accrue()['posted']);
        $this->assertSame(7 + 5, $svc->balance($la));
        $this->assertSame(0, $svc->accrue()['posted']);
        $this->sale($site->id, 3, 3000, $c, 'voucher');                                                            // paid by voucher: earns nothing
        $svc->accrue();
        $this->assertSame(12, $svc->balance($la));
        $s1->update(['status' => 'voided']);                                                                       // a voided sale gives it all back
        $svc->accrue();
        $this->assertSame(7, $svc->balance($la));
        // a suspended member earns nothing, and a sale from before joining earns nothing
        $svc->setStatus($this->user('manager'), $la, 'suspended', 'Misuse');
        $this->sale($site->id, 4, 9000, $c);
        $svc->accrue();
        $this->assertSame(7, $svc->balance($la));
        $this->assertSame(1, LoyaltyLedger::where('type', 'reversal')->where('points', '<', 0)->count() > 0 ? 1 : 0);
    }

    public function test_redeeming_is_decided_once_per_key_and_cannot_overspend(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(LoyaltyService::class);
        $this->rule();
        $la = $svc->enroll($m, $this->customer('Jane Doe'));
        $svc->adjust($m, $la, 30, 'Welcome', true);
        $r = $svc->redeem($la, 10, 'O-1', 'redeem-key-1', $site);
        $this->assertSame(10, $r['points']);
        $this->assertSame(500, $r['value_cents']);                                                                 // 10 x 0.50
        $this->assertSame(20, $r['balance']);
        $again = $svc->redeem($la, 10, 'O-1', 'redeem-key-1', $site);                                              // the till retried
        $this->assertTrue($again['repeat']);
        $this->assertSame(20, $svc->balance($la));
        $this->assertSame('INVALID', $this->code(fn () => $svc->redeem($la, 4, 'O-2', 'redeem-key-2', $site)));    // under the minimum
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->redeem($la, 25, 'O-2', 'redeem-key-3', $site)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->redeem($la, 5, 'O-2', 'k', $site)));
        $svc->reverseRedeemByKey($site, 'redeem-key-1', 'Order voided');
        $this->assertSame(30, $svc->balance($la));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverseRedeemByKey($site, 'redeem-key-1', 'again')));
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->reverseRedeemByKey($site, 'nope-nope-nope', 'x')));
        // points adjustments need a reason and cannot go below zero
        $this->assertSame('INVALID', $this->code(fn () => $svc->adjust($m, $la, 5, ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->adjust($m, $la, 0, 'x')));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->adjust($m, $la, -31, 'Too many')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->adjust($this->user('viewer'), $la, 5, 'x')));
        $svc->setStatus($m, $la, 'suspended', 'Review');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->redeem($la, 5, 'O-3', 'redeem-key-4', $site)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->setStatus($m, $la, 'closed', 'Gone')));         // points remain
    }

    public function test_unused_points_expire_oldest_first_and_only_once(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(LoyaltyService::class);
        $this->rule();
        $la = $svc->enroll($m, $this->customer('Jane Doe'));
        $svc->adjust($m, $la, 30, 'Welcome');
        $svc->redeem($la, 5, 'O-1', 'exp-key-001', $site);
        $this->assertSame(['accounts' => 0, 'points' => 0], $svc->expireDue($m));                                    // not due yet
        $later = now()->addMonths(2)->toDateString();
        $this->assertSame(['accounts' => 1, 'points' => 25], $svc->expireDue($m, $later));
        $this->assertSame(0, $svc->balance($la));
        $this->assertSame(['accounts' => 0, 'points' => 0], $svc->expireDue($m, $later));                           // once
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->expireDue($this->user('viewer'), $later)));
        $svc->setStatus($m, $la, 'closed', 'Left the programme');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->adjust($m, $la, 5, 'x')));
    }

    public function test_a_customer_with_money_or_points_cannot_be_merged_or_erased(): void
    {
        $o = $this->user('owner');
        $m = $this->user('manager');
        $this->rule();
        $a = $this->customer('Jane Doe');
        $b = $this->customer('Jane D');
        $la = app(LoyaltyService::class)->enroll($m, $b);
        app(LoyaltyService::class)->adjust($m, $la, 10, 'Welcome');
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->merge($o, $a->id, $b->id, 'Same person')));
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->erase($o, $b, 'Request')));
        $co = $this->customer('Acme Ltd', 'company');
        $this->account($co);
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->erase($o, $co, 'Request')));
        $v = app(VoucherService::class)->issue($m, ['kind' => 'amount', 'value' => '5', 'customer_id' => $a->id])[0];
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->erase($o, $a, 'Request')));
        app(VoucherService::class)->void($m, $v, 'Not needed');
        $this->assertSame('OK', $this->code(fn () => app(CustomerService::class)->erase($o, $a, 'Request')));
    }

    // ------------------------------------------------------------ vouchers

    public function test_vouchers_are_issued_validated_and_spent_once(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(VoucherService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->issue($this->user('accountant'), ['kind' => 'amount', 'value' => '5'])));
        foreach ([['kind' => 'x', 'value' => '5'], ['kind' => 'amount', 'value' => '0'], ['kind' => 'percent', 'value' => '150'], ['kind' => 'amount', 'value' => '5', 'valid_to' => '2020-01-01'],
            ['kind' => 'amount', 'value' => '5', 'valid_from' => '2030-02-01', 'valid_to' => '2030-01-01'], ['kind' => 'amount', 'value' => '5', 'max_uses' => 0], ['kind' => 'amount', 'value' => '5', 'code' => '!!']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->issue($m, $bad)), json_encode($bad));
        }
        $this->assertSame('INVALID', $this->code(fn () => $svc->issue($m, ['kind' => 'amount', 'value' => '5'], 501)));
        $v = $svc->issue($m, ['kind' => 'amount', 'value' => '50', 'min_spend' => '100', 'code' => 'welcome50'])[0];
        $this->assertSame('WELCOME50', $v->code);
        $this->assertSame('INVALID', $this->code(fn () => $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'code' => 'WELCOME50'])));
        $this->assertSame('MIN_SPEND', $svc->check('welcome-50', 5000)['code']);                                    // dashes, spaces and case do not matter
        $this->assertSame(5000, $svc->check(' welcome 50 ', 12000)['amount_cents']);
        $this->assertSame(1200, $svc->check('WELCOME50', 12000)['amount_cents'] > 1200 ? 1200 : 0);
        $r = $svc->redeem($site, 'WELCOME50', 'O-1', 12000, 'vkey-0000001');
        $this->assertTrue($r['ok']);
        $this->assertSame(5000, $r['amount_cents']);
        $this->assertTrue($svc->redeem($site, 'WELCOME50', 'O-1', 12000, 'vkey-0000001')['repeat']);                // the same key: same answer, no second use
        $this->assertSame(1, $v->refresh()->uses);
        $two = $svc->redeem($site, 'WELCOME50', 'O-2', 12000, 'vkey-0000002');                                      // another till, another key
        $this->assertFalse($two['ok']);
        $this->assertSame('USED', $two['code']);
        $this->assertSame(1, \App\Models\VoucherRedemption::count());
        $svc->reverse($site, null, 'vkey-0000001', 'Order voided');                                                 // the use comes back, once
        $this->assertSame(0, $v->refresh()->uses);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverse($site, null, 'vkey-0000001', 'again')));
        $this->assertTrue($svc->redeem($site, 'WELCOME50', 'O-3', 12000, 'vkey-0000003')['ok']);
        $this->assertSame('UNKNOWN', $svc->redeem($site, 'NOPE', 'O-4', 100, 'vkey-0000004')['code']);
    }

    public function test_percent_dates_customer_limits_cancelling_and_batches(): void
    {
        $m = $this->user('manager');
        $svc = app(VoucherService::class);
        $pct = $svc->issue($m, ['kind' => 'percent', 'value' => '10'])[0];
        $this->assertSame(2000, $svc->evaluate($pct, 20000)['amount_cents']);
        $small = $svc->issue($m, ['kind' => 'amount', 'value' => '500'])[0];
        $this->assertSame(300, $svc->evaluate($small, 300)['amount_cents']);                                         // never more than the bill
        $future = $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'valid_from' => now()->addDays(5)->toDateString()])[0];
        $this->assertSame('NOT_YET', $svc->evaluate($future, 1000)['code']);
        $this->assertTrue($svc->evaluate($future, 1000, null, now()->addDays(6)->toDateString())['ok']);
        $ends = $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'valid_to' => now()->addDay()->toDateString()])[0];
        $this->assertSame('EXPIRED', $svc->evaluate($ends, 1000, null, now()->addDays(2)->toDateString())['code']);
        $a = $this->customer('Jane Doe');
        $b = $this->customer('John Roe');
        $mine = $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'customer_id' => $a->id])[0];
        $this->assertSame('WRONG_CUSTOMER', $svc->evaluate($mine, 1000)['code']);
        $this->assertSame('WRONG_CUSTOMER', $svc->evaluate($mine, 1000, $b->id)['code']);
        $this->assertTrue($svc->evaluate($mine, 1000, $a->id)['ok']);
        $svc->void($m, $mine, 'Issued by mistake');
        $mine->refresh();
        $this->assertSame('VOID', $svc->evaluate($mine, 1000, $a->id)['code']);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->void($m, $mine, 'again')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->void($m, $pct, ' ')));
        $batch = $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'campaign' => 'Easter'], 5);
        $codes = array_map(fn ($v) => $v->code, $batch);
        $this->assertCount(5, array_unique($codes));
        $this->assertSame(10, strlen($codes[0]));
        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{10}$/', $codes[0]);
        $this->assertStringContainsString($codes[2], $svc->csv($batch));
        $this->assertSame('INVALID', $this->code(fn () => $svc->issue($m, ['kind' => 'amount', 'value' => '5', 'customer_id' => $a->id], 2)));
    }

    // ------------------------------------------------------------ gift cards

    public function test_gift_cards_load_redeem_partly_and_refund_once(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(GiftCardService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->activate($this->user('accountant'), null, '100', 'cash')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->activate($m, null, '0', 'cash')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->activate($m, null, '100', '')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->activate($m, null, '100', 'cash', null, '12')));          // PIN length
        $this->assertSame('INVALID', $this->code(fn () => $svc->activate($m, null, '100', 'cash', null, null, '2020-01-01')));
        $c = $svc->activate($m, $site, '100', 'cash');
        $this->assertSame(16, strlen($c->number));
        $this->assertSame(GiftCardService::luhn(substr($c->number, 0, 15)), (int) substr($c->number, 15));                // a mistyped number is caught
        $this->assertSame(10000, $svc->balance($c));
        $r = $svc->redeem($site, $c, 3000, 'O-1', 'gkey-00000001');
        $this->assertSame(7000, $r['balance_cents']);
        $this->assertTrue($svc->redeem($site, $c, 3000, 'O-1', 'gkey-00000001')['repeat']);
        $this->assertSame(7000, $svc->balance($c));
        $this->assertSame('INSUFFICIENT', $this->code(fn () => $svc->redeem($site, $c, 8000, 'O-2', 'gkey-00000002')));
        $this->assertSame(7000, $svc->balance($c));
        $svc->refund($site, null, 'gkey-00000001', 'Order voided');
        $this->assertSame(10000, $svc->balance($c));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->refund($site, null, 'gkey-00000001', 'again')));
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->refund($site, null, 'nothing-here', 'x')));
        $svc->load($m, null, $c, '20', 'card');
        $this->assertSame(12000, $svc->balance($c));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->adjust($m, $c, '-500', 'Too much')));
        $svc->adjust($m, $c, '-20', 'Mis-keyed top up');
        $this->assertSame(10000, $svc->balance($c));
        $this->assertSame('INVALID', $this->code(fn () => $svc->adjust($m, $c, '5', '')));
        // a till activating the same card twice (a retry) makes one card
        $one = $svc->activate(null, $site, '50', 'cash', null, null, null, null, 'activate-key-1');
        $two = $svc->activate(null, $site, '50', 'cash', null, null, null, null, 'activate-key-1');
        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, GiftCardLedger::where('gift_card_id', $one->id)->count());
    }

    public function test_pin_cancel_and_expiry(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(GiftCardService::class);
        $c = $svc->activate($m, $site, '100', 'cash', null, '1234');
        $this->assertSame('BAD_PIN', $this->code(fn () => $svc->redeem($site, $c, 1000, 'O-1', 'pkey-00000001')));
        $this->assertSame('BAD_PIN', $this->code(fn () => $svc->redeem($site, $c, 1000, 'O-1', 'pkey-00000002', '0000')));
        $this->assertSame(9000, $svc->redeem($site, $c, 1000, 'O-1', 'pkey-00000003', '1234')['balance_cents']);
        $svc->void($m, $c, 'Reported lost');
        $this->assertSame(0, $svc->balance($c));                                                                      // what was left is written off
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->redeem($site, $c, 100, 'O-2', 'pkey-00000004', '1234')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->refund($site, null, 'pkey-00000003', 'Voided')));   // nothing goes back onto a cancelled card
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->void($m, $c, 'again')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->void($m, $svc->activate($m, $site, '10', 'cash'), ' ')));
        $e = $svc->activate($m, $site, '40', 'cash', null, null, now()->addDay()->toDateString());
        GiftCard::whereKey($e->id)->update(['expires_on' => now()->subDay()->toDateString()]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->redeem($site, $e->refresh(), 100, 'O-3', 'pkey-00000005')));
        $r = $svc->expireDue($m);
        $this->assertSame(['cards' => 1, 'cents' => 4000], $r);
        $this->assertSame('expired', $e->refresh()->status);
        $this->assertSame(0, $svc->balance($e));
        $this->assertSame(['cards' => 0, 'cents' => 0], $svc->expireDue($m));
    }

    // ------------------------------------------------------------ the ledger

    public function test_gift_cards_and_customer_accounts_post_to_the_ledger_and_the_checks_agree(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $acc = $this->user('accountant');
        $o = $this->user('owner');
        $bal = fn (string $key) => app(ChartService::class)->balanceCents(ChartService::byKey($key));
        $cards = app(GiftCardService::class);
        $c = $cards->activate($m, $site, '100', 'cash');
        $cards->redeem($site, $c, 3000, 'O-1', 'lkey-00000001');
        app(PostingService::class)->sync($o);
        $this->assertSame(7000, $bal('gift_card_liability'));
        $cards->void($m, $c, 'Lost');
        app(PostingService::class)->sync($o);
        $this->assertSame(0, $bal('gift_card_liability'));
        $this->assertSame(7000, $bal('breakage'));
        $co = $this->customer('Acme Ltd', 'company');
        $a = $this->account($co, '10000');
        $bank = app(FinanceService::class)->saveAccount($acc, null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
        $this->sale($site->id, 9, 5000, $co, 'account');
        app(CorporateAccountService::class)->syncCharges();
        app(CorporateAccountService::class)->payment($acc, $a, '20.00', $bank->id, 'SLIP-1');
        $r = app(PostingService::class)->sync($o);
        $this->assertSame([], $r['errors']);
        $this->assertSame(5000 - 2000, $bal('customer_receivable'));
        $this->assertSame(5000 - 2000 + 0, app(CorporateAccountService::class)->balance($a));
        $this->assertSame(0, $bal('other_clearing') - (10000 - 3000));                                                  // the card's tender is still waiting to be settled; the account sale cleared
        $checks = collect(app(LedgerReportService::class)->checks($o)['checks']);
        $this->assertSame(0, $checks->firstWhere('label', 'Customer accounts against the account ledgers')['diff']);
        $this->assertSame(0, $checks->firstWhere('label', 'Gift card liability against card balances')['diff']);
        $this->assertSame(0, app(PostingService::class)->sync($o)['posted']);
        // a reversed charge is reversed in the books too
        $row = CustomerLedger::where('type', 'adjustment')->first();
        app(CorporateAccountService::class)->adjust($acc, $a, 'adjustment', '15', 'Late fee');
        $fee = CustomerLedger::where('type', 'adjustment')->latest('id')->first();
        app(CorporateAccountService::class)->reverse($acc, $fee->id, 'Waived');
        app(PostingService::class)->sync($o);
        $this->assertSame(3000, $bal('customer_receivable'));
        $this->assertSame(0, $bal('suspense'));
        $this->assertNull($row);
    }

    // ------------------------------------------------------------ the POS endpoints

    private function h_post(string $token, string $path, array $body)
    {
        return $this->postJson('/api/v1/sync/'.$path, $body, $this->bearer($token));
    }

    public function test_the_feed_is_minimal_and_conditional(): void
    {
        [$site, $token] = $this->site('AAA');
        $co = $this->customer('Acme Ltd', 'company', ['card_number' => 'ACME-1']);
        app(CustomerService::class)->addContact($this->user('manager'), $co, ['kind' => 'email', 'value' => 'secret@acme.test']);
        $a = $this->account($co);
        app(CorporateAccountService::class)->addPerson($this->user('accountant'), $a, ['name' => 'Bob', 'card_number' => 'BOB-1']);
        $this->rule();
        $jane = $this->customer('Jane Doe');
        app(LoyaltyService::class)->enroll($this->user('manager'), $jane);
        $this->getJson('/api/v1/sync/customers')->assertStatus(401);
        $r = $this->getJson('/api/v1/sync/customers', $this->bearer($token))->assertOk();
        $this->assertCount(2, $r->json('customers'));
        $acme = collect($r->json('customers'))->firstWhere('number', $co->number);
        $this->assertSame(10000, $acme['account']['offline_limit_cents']);
        $this->assertSame('BOB-1', $acme['account']['people'][0]['card_number']);
        $this->assertStringNotContainsString('secret@acme.test', $r->getContent());                                       // no contact details leave
        $this->assertSame(0, collect($r->json('customers'))->firstWhere('number', $jane->number)['loyalty']['points_as_of']);
        $same = $this->getJson('/api/v1/sync/customers?have='.$r->json('checksum'), $this->bearer($token))->assertOk();
        $this->assertTrue($same->json('up_to_date'));
        app(LoyaltyService::class)->adjust($this->user('manager'), LoyaltyAccount::first(), 5, 'x');
        $this->assertFalse($this->getJson('/api/v1/sync/customers?have='.$r->json('checksum'), $this->bearer($token))->json('up_to_date'));
    }

    public function test_the_till_endpoints_decide_online_and_retries_are_safe(): void
    {
        [$site, $token] = $this->site('AAA');
        $co = $this->customer('Acme Ltd', 'company');
        $this->account($co, '100');
        $this->h_post($token, 'accounts/authorize', ['ref' => $co->number, 'amount_cents' => 6000, 'order_ref' => 'O-1', 'key' => 'api-key-0001'])->assertOk()->assertJson(['ok' => true, 'approved' => true, 'available_cents' => 4000]);
        $this->h_post($token, 'accounts/authorize', ['ref' => $co->number, 'amount_cents' => 6000, 'order_ref' => 'O-2', 'key' => 'api-key-0002'])->assertOk()->assertJson(['approved' => false, 'code' => 'OVER_LIMIT']);
        $this->h_post($token, 'accounts/authorize', ['ref' => $co->number, 'amount_cents' => 0, 'order_ref' => 'O-2', 'key' => 'api-key-0002'])->assertStatus(422);
        $this->postJson('/api/v1/sync/accounts/authorize', [], [])->assertStatus(401);
        // vouchers
        $v = app(VoucherService::class)->issue($this->user('manager'), ['kind' => 'amount', 'value' => '20', 'code' => 'API20'])[0];
        $this->h_post($token, 'vouchers/check', ['code' => 'api20', 'order_total_cents' => 5000])->assertOk()->assertJson(['valid' => true, 'amount_cents' => 2000]);
        $this->h_post($token, 'vouchers/redeem', ['code' => 'API20', 'order_ref' => 'O-3', 'order_total_cents' => 5000, 'key' => 'vkey-api-001'])->assertOk()->assertJson(['approved' => true, 'amount_cents' => 2000]);
        $this->h_post($token, 'vouchers/redeem', ['code' => 'API20', 'order_ref' => 'O-3', 'order_total_cents' => 5000, 'key' => 'vkey-api-001'])->assertOk()->assertJson(['approved' => true, 'repeat' => true]);
        $this->h_post($token, 'vouchers/redeem', ['code' => 'API20', 'order_ref' => 'O-4', 'order_total_cents' => 5000, 'key' => 'vkey-api-002'])->assertOk()->assertJson(['approved' => false, 'code' => 'USED']);
        $this->h_post($token, 'vouchers/reverse', ['key' => 'vkey-api-001', 'reason' => 'Voided'])->assertOk();
        $this->h_post($token, 'vouchers/reverse', ['key' => 'vkey-api-001', 'reason' => 'Voided'])->assertStatus(409);
        $this->assertSame(0, $v->refresh()->uses);
        // gift cards
        $n = $this->h_post($token, 'gift-cards/activate', ['amount' => 100, 'tender' => 'cash', 'key' => 'gc-act-0001', 'pin' => '4321'])->assertOk()->json('number');
        $this->getJson('/api/v1/sync/gift-cards/'.$n.'?pin=4321', $this->bearer($token))->assertOk()->assertJson(['status' => 'active', 'balance_cents' => 10000]);
        $this->getJson('/api/v1/sync/gift-cards/'.$n, $this->bearer($token))->assertStatus(403);
        $this->h_post($token, 'gift-cards/redeem', ['number' => $n, 'pin' => '4321', 'amount_cents' => 2500, 'order_ref' => 'O-5', 'key' => 'gc-red-0001'])->assertOk()->assertJson(['balance_cents' => 7500]);
        $this->h_post($token, 'gift-cards/redeem', ['number' => $n, 'pin' => '4321', 'amount_cents' => 2500, 'order_ref' => 'O-5', 'key' => 'gc-red-0001'])->assertOk()->assertJson(['balance_cents' => 7500, 'repeat' => true]);
        $this->h_post($token, 'gift-cards/redeem', ['number' => $n, 'pin' => '4321', 'amount_cents' => 99999, 'key' => 'gc-red-0002'])->assertStatus(422);
        $this->h_post($token, 'gift-cards/refund', ['key' => 'gc-red-0001', 'reason' => 'Voided'])->assertOk()->assertJson(['balance_cents' => 10000]);
        $this->h_post($token, 'gift-cards/redeem', ['number' => '9999999999999999', 'amount_cents' => 100, 'key' => 'gc-red-0003'])->assertStatus(404);
        $this->assertSame(1, GiftCard::count());
        // loyalty
        $this->rule();
        $jane = $this->customer('Jane Doe', 'person', ['card_number' => 'JANE-1']);
        $la = app(LoyaltyService::class)->enroll($this->user('manager'), $jane);
        app(LoyaltyService::class)->adjust($this->user('manager'), $la, 40, 'Welcome');
        $this->getJson('/api/v1/sync/loyalty/JANE-1', $this->bearer($token))->assertOk()->assertJson(['points' => 40, 'point_value_cents' => 50]);
        $this->h_post($token, 'loyalty/redeem', ['ref' => 'JANE-1', 'points' => 10, 'order_ref' => 'O-6', 'key' => 'loy-key-0001'])->assertOk()->assertJson(['points' => 10, 'value_cents' => 500, 'balance' => 30]);
        $this->h_post($token, 'loyalty/redeem', ['ref' => 'JANE-1', 'points' => 10, 'order_ref' => 'O-6', 'key' => 'loy-key-0001'])->assertOk()->assertJson(['balance' => 30, 'repeat' => true]);
        $this->h_post($token, 'loyalty/redeem', ['ref' => 'JANE-1', 'points' => 500, 'key' => 'loy-key-0002'])->assertStatus(422);
        $this->h_post($token, 'loyalty/redeem', ['ref' => 'NOBODY', 'points' => 5, 'key' => 'loy-key-0003'])->assertStatus(404);
        $this->h_post($token, 'loyalty/reverse', ['key' => 'loy-key-0001', 'reason' => 'Voided'])->assertOk();
        $this->assertSame(40, app(LoyaltyService::class)->balance($la));
    }

    public function test_an_order_can_say_who_it_was_for_and_the_card_of_an_authorised_person_means_the_company(): void
    {
        [$site, $token] = $this->site('AAA');
        $co = $this->customer('Acme Ltd', 'company');
        $a = $this->account($co);
        app(CorporateAccountService::class)->addPerson($this->user('accountant'), $a, ['name' => 'Bob', 'card_number' => 'BOB-1']);
        $ev = fn (int $order, string $customer) => ['event_id' => 'order.closed:'.$order, 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z',
            'payload' => ['order_id' => $order, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000, 'customer' => $customer]];
        $pay = ['event_id' => 'payment.succeeded:1', 'type' => 'payment.succeeded', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => ['payment_id' => 1, 'order_id' => 1, 'amount_cents' => 1000, 'method' => 'account']];
        $this->h_post($token, 'events', ['terminal' => 'T1', 'events' => [$pay, $ev(1, 'BOB-1'), $ev(2, $co->number), $ev(3, 'UNKNOWN-REF')]])->assertOk();
        $this->assertSame($co->id, Sale::where('pos_order_id', 1)->value('customer_id'));
        $this->assertSame($co->id, Sale::where('pos_order_id', 2)->value('customer_id'));
        $this->assertNull(Sale::where('pos_order_id', 3)->value('customer_id'));
        app(CorporateAccountService::class)->syncCharges();
        $this->assertSame(1000, app(CorporateAccountService::class)->balance($a));
    }
}
