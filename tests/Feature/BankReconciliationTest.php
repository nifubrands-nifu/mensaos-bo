<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\BankStatementLine;
use App\Models\FinancialAccount;
use App\Services\BankReconciliationService;
use App\Services\FinanceService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12i: bank statement import and matching against account entries. */
class BankReconciliationTest extends TestCase
{
    private function world(): array
    {
        $acct = $this->user('accountant');
        $fin = app(FinanceService::class);
        $bank = $fin->saveAccount($acct, null, ['name' => 'Main bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '1000']);

        return [app(BankReconciliationService::class), $fin, $acct, $bank];
    }

    private function csv(string ...$rows): string
    {
        return "date,description,reference,amount,balance\n".implode("\n", $rows);
    }

    public function test_import_validates_and_is_safe_to_repeat(): void
    {
        [$svc, , $a, $bank] = $this->world();
        $d = now()->toDateString();
        $bad = $svc->import($a, $bank->id, $this->csv("2026-13-01,x,,5,", "$d,ok,R1,0,", "$d,ok,R1,abc,", "$d,fine,R2,10,"), null, false);
        $this->assertCount(3, $bad['errors']);
        $this->assertSame(1, $bad['new']);
        try {
            $svc->import($a, $bank->id, $this->csv("2026-13-01,x,,5,"), null, true);
            $this->fail('imported with errors');
        } catch (ValidationException) {
            $this->assertSame(0, BankStatementLine::count());
        }
        try {
            $svc->import($a, $bank->id, "foo,bar\n1,2", null, false);
            $this->fail('bad header');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $text = $this->csv("$d,Deposit,R1,100.00,1100.00", "$d,Deposit,R1,100.00,1200.00");   // two identical lines are both real
        $svc->import($a, $bank->id, $text, 'a.csv', true);
        $this->assertSame(2, BankStatementLine::count());
        try {
            $svc->import($a, $bank->id, $text, 'a.csv', true);
            $this->fail('re-import');
        } catch (ValidationException) {
            $this->assertSame(2, BankStatementLine::count());
        }
    }

    public function test_one_candidate_matches_and_ambiguity_is_left_for_a_person(): void
    {
        [$svc, $fin, $a, $bank] = $this->world();
        $d = now()->toDateString();
        $e1 = $fin->record($a, $bank->id, 'deposit', '100', 'SLIP-1', null);
        $fin->record($a, $bank->id, 'deposit', '40', 'SLIP-2', null);
        $fin->record($a, $bank->id, 'deposit', '40', 'SLIP-3', null);
        $res = $svc->import($a, $bank->id, $this->csv("$d,Cash in,SLIP-1,100.00,1100", "$d,Cash in,,40.00,1140", "$d,Cash in,SLIP-3,40.00,1180", "$d,Mystery,,7.00,1187"), null, true);
        $this->assertSame(2, $res['matched']);     // SLIP-1 by amount, SLIP-3 by reference; the blank 40 had two candidates so it waits for a person
        $l = BankStatementLine::where('description', 'Mystery')->first();
        $this->assertSame('unmatched', $l->status);
        $this->assertSame($e1->id, BankStatementLine::where('reference', 'SLIP-1')->first()->account_entry_id);
        $this->assertSame(BankStatementLine::whereNotNull('account_entry_id')->count(), BankStatementLine::distinct('account_entry_id')->count('account_entry_id'));
    }

    public function test_unmatched_lines_are_resolved_with_reasons_and_undone(): void
    {
        [$svc, $fin, $a, $bank] = $this->world();
        $d = now()->toDateString();
        $svc->import($a, $bank->id, $this->csv("$d,Bank charges,,-15.00,985", "$d,Interest,,2.50,987.50", "$d,Stray,,9.00,996.50"), null, true);
        $fee = BankStatementLine::where('description', 'Bank charges')->first();
        try {
            $svc->post($a, $fee->id, ' ');
            $this->fail('reason');
        } catch (ValidationException) {
            $this->assertSame('unmatched', $fee->refresh()->status);
        }
        $svc->post($a, $fee->id, 'Bank charges');
        $this->assertSame(98500, $bank->balanceCents());
        $this->assertSame('created', $fee->refresh()->status);
        $this->assertSame('withdrawal', AccountEntry::find($fee->account_entry_id)->type);
        try {
            $svc->post($a, $fee->id, 'again');
            $this->fail('twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertSame(98500, $bank->balanceCents());
        }
        $stray = BankStatementLine::where('description', 'Stray')->first();
        try {
            $svc->ignore($a, $stray->id, '');
            $this->fail('reason');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->ignore($a, $stray->id, 'Belongs to another company');
        $svc->reopen($a, $stray->id, 'Looked again');
        $this->assertSame('unmatched', $stray->refresh()->status);
        try {
            $svc->reopen($a, $fee->id, 'x');
            $this->fail('created lines are undone in the account');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $this->assertDatabaseHas('audit_log', ['action' => 'bank.post']);
    }

    public function test_manual_link_checks_amount_account_and_reuse(): void
    {
        [$svc, $fin, $a, $bank] = $this->world();
        $d = now()->toDateString();
        $other = $fin->saveAccount($a, null, ['name' => 'Other bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0']);
        $e = $fin->record($a, $bank->id, 'deposit', '30', 'A', null);
        $foreign = $fin->record($a, $other->id, 'deposit', '20', 'B', null);
        $svc->import($a, $bank->id, $this->csv("$d,One,,20.00,", "$d,Two,,31.00,", "$d,Three,,20.00,"), null, true);
        $one = BankStatementLine::where('description', 'One')->first();
        $two = BankStatementLine::where('description', 'Two')->first();
        foreach ([[$two, $e, 'AMOUNT_DIFFERS'], [$one, $foreign, 'BAD_STATE']] as [$line, $entry, $code]) {
            try {
                $svc->link($a, $line->id, $entry->id);
                $this->fail('linked');
            } catch (ApiError $x) {
                $this->assertSame($code, $x->errorCode);
            }
        }
        $e2 = $fin->record($a, $bank->id, 'deposit', '20', 'C', null);
        $svc->link($a, $one->id, $e2->id);
        try {
            $svc->link($a, BankStatementLine::where('description', 'Three')->first()->id, $e2->id);
            $this->fail('reused');
        } catch (ApiError $x) {
            $this->assertSame('ALREADY_MATCHED', $x->errorCode);
        }
    }

    public function test_summary_explains_the_difference_and_permissions_and_scope_hold(): void
    {
        [$svc, $fin, $a, $bank] = $this->world();
        $d = now()->toDateString();
        $fin->record($a, $bank->id, 'deposit', '100', 'S1', null);
        $fin->record($a, $bank->id, 'deposit', '60', 'S2', null);        // in the books, not yet at the bank
        $svc->import($a, $bank->id, $this->csv("$d,Deposit,S1,100.00,1100.00", "$d,Fee,,-5.00,1095.00"), null, true);
        $s = $svc->summary($bank);
        $this->assertSame(116000, $s['book']);
        $this->assertSame(6000, $s['entries_not_on_statement']);
        $this->assertSame(-500, $s['lines_not_in_books']);
        $this->assertSame(0, $s['unexplained']);
        $viewer = $this->user('viewer');
        foreach ([fn () => $svc->import($viewer, $bank->id, $this->csv("$d,x,,1,"), null, true), fn () => $svc->matchAll($viewer, $bank->id)] as $try) {
            try {
                $try();
                $this->fail('allowed');
            } catch (ApiError $e) {
                $this->assertSame('FORBIDDEN', $e->errorCode);
            }
        }
        $line = BankStatementLine::where('description', 'Fee')->first();
        $this->expectException(ApiError::class);   // a manager may manage but not approve
        $svc->ignore($this->user('manager'), $line->id, 'no');
    }

    public function test_cash_accounts_have_no_statements_and_screens_work(): void
    {
        [$svc, $fin, $a, $bank] = $this->world();
        $cash = $fin->saveAccount($a, null, ['name' => 'Till float', 'kind' => 'cash', 'currency' => 'KES']);
        try {
            $svc->import($a, $cash->id, $this->csv('2026-01-01,x,,1,'), null, false);
            $this->fail('cash');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $d = now()->toDateString();
        $this->actingAs($a);
        $this->get(route('bank.index'))->assertOk()->assertSee('Main bank');
        $this->post(route('bank.import', $bank), ['statement' => $this->csv("$d,Interest,,3.00,"), 'do' => 'preview'])->assertRedirect();
        $this->post(route('bank.import', $bank), ['statement' => $this->csv("$d,Interest,,3.00,"), 'do' => 'import'])->assertRedirect(route('bank.show', $bank));
        $this->get(route('bank.show', $bank))->assertOk()->assertSee('Interest');
        $line = BankStatementLine::firstOrFail();
        $this->post(route('bank.post', $line), ['reason' => ''])->assertSessionHasErrors('form');
        $this->post(route('bank.post', $line), ['reason' => 'Interest'])->assertRedirect();
        $this->assertSame(100300, FinancialAccount::find($bank->id)->balanceCents());
        $this->get(route('bank.show', [$bank, 'status' => 'all']))->assertOk();
    }
}
