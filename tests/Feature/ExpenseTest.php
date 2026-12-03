<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Setting;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12h: expense claims. */
class ExpenseTest extends TestCase
{
    private function world(): array
    {
        Setting::put('require_second_approver', true);
        $claimant = $this->user('manager');
        $acct = $this->user('accountant');
        [$site] = $this->site('EXP');   // KES
        $svc = app(ExpenseService::class);
        $cat = $svc->saveCategory($acct, null, 'Cleaning', true);
        $bank = app(FinanceService::class)->saveAccount($acct, null, ['name' => 'Petty cash', 'kind' => 'petty', 'currency' => 'KES', 'opening' => '500', 'is_active' => '1']);

        return [$svc, $claimant, $acct, $site, $cat, $bank];
    }

    private function claim($svc, $by, $site, $cat, array $over = []): Expense
    {
        return $svc->save($by, null, $over + ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Mop and bucket', 'expense_date' => now()->toDateString(), 'amount' => '120.50', 'tax' => '16.62', 'receipt_ref' => 'R-1']);
    }

    public function test_a_claim_is_validated(): void
    {
        [$svc, $c, , $site, $cat] = $this->world();
        $e = $this->claim($svc, $c, $site, $cat);
        $this->assertSame(12050, $e->amount_cents);
        $this->assertSame(1662, $e->tax_cents);
        $this->assertSame('KES', $e->currency);
        $this->assertSame('EXP-'.str_pad((string) $e->id, 5, '0', STR_PAD_LEFT), $e->number);
        foreach ([['description' => ''], ['amount' => '0'], ['amount' => 'x'], ['tax' => '999'], ['expense_date' => now()->addDay()->toDateString()], ['expense_date' => '2026-02-31'], ['expense_category_id' => 999]] as $bad) {
            try {
                $this->claim($svc, $c, $site, $cat, $bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        try {
            $svc->save($this->user('viewer'), null, ['site_id' => $site->id]);
            $this->fail('viewer claimed');
        } catch (ApiError $e2) {
            $this->assertSame('FORBIDDEN', $e2->errorCode);
        }
    }

    public function test_the_claim_moves_draft_submitted_approved_paid_and_pays_once(): void
    {
        [$svc, $c, $acct, $site, $cat, $bank] = $this->world();
        $e = $this->claim($svc, $c, $site, $cat);
        try {
            $svc->act($acct, $e, 'approve');
            $this->fail('approved a draft');
        } catch (ApiError $x) {
            $this->assertSame('BAD_STATE', $x->errorCode);
        }
        try {
            $svc->act($acct, $e, 'submit');
            $this->fail('someone else submitted');
        } catch (ApiError $x) {
            $this->assertSame('FORBIDDEN', $x->errorCode);
        }
        $svc->act($c, $e, 'submit');
        try {
            $svc->act($c, $e, 'approve');
            $this->fail('claimant lacks approval rights');
        } catch (ApiError $x) {
            $this->assertSame('FORBIDDEN', $x->errorCode);
        }
        $svc->act($acct, $e, 'approve');
        try {
            $svc->act($acct, $e, 'pay', null, $bank->id, '');
            $this->fail('no reference');
        } catch (ValidationException) {
            $this->assertSame(50000, $bank->balanceCents());
        }
        $svc->act($acct, $e, 'pay', null, $bank->id, 'PETTY-1');
        $this->assertSame(37950, $bank->balanceCents());
        $this->assertSame('paid', $e->refresh()->status);
        $this->assertSame($bank->id, $e->financial_account_id);
        try {
            $svc->act($acct, $e, 'pay', null, $bank->id, 'PETTY-1');
            $this->fail('paid twice');
        } catch (ApiError $x) {
            $this->assertSame('BAD_STATE', $x->errorCode);
            $this->assertSame(37950, $bank->balanceCents());
        }
        $this->assertDatabaseHas('audit_log', ['action' => 'expense.pay']);

        $svc->act($acct, $e, 'void', 'Paid twice by mistake');
        $this->assertSame(50000, $bank->balanceCents());
        $this->assertSame('voided', $e->refresh()->status);
    }

    public function test_nobody_decides_on_their_own_claim_and_rejection_needs_a_reason(): void
    {
        [$svc, , $acct, $site, $cat] = $this->world();
        $own = $this->claim($svc, $acct, $site, $cat);      // the accountant claims
        $svc->act($acct, $own, 'submit');
        try {
            $svc->act($acct, $own, 'approve');
            $this->fail('self approval');
        } catch (ApiError $x) {
            $this->assertSame('SELF_APPROVAL', $x->errorCode);
        }
        $other = $this->user('accountant');
        try {
            $svc->act($other, $own, 'reject', '');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertSame('submitted', $own->refresh()->status);
        }
        $svc->act($other, $own, 'reject', 'No receipt');
        $this->assertSame('rejected', $own->refresh()->status);
        $svc->act($acct, $own, 'reopen');
        $this->assertSame('draft', $own->refresh()->status);
        $svc->save($acct, $own, ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Mop, with receipt', 'expense_date' => now()->toDateString(), 'amount' => '120.50']);
        $svc->act($acct, $own, 'cancel', 'Not needed after all');
        $this->assertSame('cancelled', $own->refresh()->status);
    }

    public function test_paying_needs_money_and_the_same_currency(): void
    {
        [$svc, $c, $acct, $site, $cat] = $this->world();
        $fin = app(FinanceService::class);
        $poor = $fin->saveAccount($acct, null, ['name' => 'Empty', 'kind' => 'cash', 'currency' => 'KES', 'opening' => '10', 'is_active' => '1']);
        $usd = $fin->saveAccount($acct, null, ['name' => 'Dollars', 'kind' => 'bank', 'currency' => 'USD', 'opening' => '900', 'is_active' => '1']);
        $e = $this->claim($svc, $c, $site, $cat);
        $svc->act($c, $e, 'submit');
        $svc->act($acct, $e, 'approve');
        try {
            $svc->act($acct, $e, 'pay', null, $poor->id, 'R');
            $this->fail('not enough money');
        } catch (ApiError $x) {
            $this->assertSame('BELOW_ZERO', $x->errorCode);
            $this->assertSame('approved', $e->refresh()->status);
        }
        try {
            $svc->act($acct, $e, 'pay', null, $usd->id, 'R');
            $this->fail('wrong currency');
        } catch (ApiError $x) {
            $this->assertSame('CURRENCY_MISMATCH', $x->errorCode);
            $this->assertSame(90000, $usd->balanceCents());
        }
    }

    public function test_visibility_and_the_screens(): void
    {
        [$svc, $c, $acct, $site, $cat, $bank] = $this->world();
        $e = $this->claim($svc, $c, $site, $cat);
        $stranger = $this->user('manager');
        $this->actingAs($stranger)->get(route('expenses.show', $e))->assertOk();   // managers can view finance at their sites
        $limited = $this->user('accountant', ['all_sites' => false]);
        [$other] = $this->site('OTH');
        $limited->sites()->sync([$other->id]);
        $this->actingAs($limited)->get(route('expenses.show', $e))->assertForbidden();   // another site, not their own claim
        $this->actingAs($this->user('viewer'))->get(route('expenses.index'))->assertForbidden();

        $this->actingAs($c)->get(route('expenses.index'))->assertOk()->assertSee($e->number);
        $this->get(route('expenses.new'))->assertOk();
        $this->post(route('expenses.create'), ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Soap', 'expense_date' => now()->toDateString(), 'amount' => '10'])->assertRedirect();
        $this->post(route('expenses.act', [$e, 'submit']))->assertRedirect();
        $this->assertSame('submitted', $e->refresh()->status);
        $this->actingAs($acct)->get(route('expenses.index', ['scope' => 'all']))->assertOk()->assertSee('Mop and bucket');
        $this->post(route('expenses.act', [$e, 'approve']))->assertRedirect();
        $this->post(route('expenses.act', [$e, 'pay']), ['account' => $bank->id, 'reference' => 'P-9'])->assertRedirect();
        $this->assertSame('paid', $e->refresh()->status);
        $this->post(route('expenses.category'), ['name' => 'Fuel', 'is_active' => '1'])->assertRedirect();
        $this->assertSame(2, ExpenseCategory::count());
    }
}
