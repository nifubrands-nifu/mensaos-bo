<?php

namespace Tests\Feature;

use App\Models\ArAllocation;
use App\Models\CorporateAccount;
use App\Models\Setting;
use App\Services\ArReportService;
use App\Services\ArService;
use App\Services\ChartService;
use App\Services\CorporateAccountService;
use App\Services\CustomerService;
use App\Services\FinanceReportService;
use App\Services\FinanceService;
use App\Services\TaxService;
use App\Support\ApiError;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Customer invoices on credit accounts: issue, credit approval, receipts and matching, credit notes, recurring invoices, reminders. */
class ArInvoicingTest extends TestCase
{
    private function account(string $limit = '5000', ?string $email = null): CorporateAccount
    {
        $c = app(CustomerService::class)->save($this->user('manager'), null, ['type' => 'company', 'display_name' => 'Acme Ltd '.random_int(1, 99999)]);

        return app(CorporateAccountService::class)->save($this->user('accountant'), null, ['customer_id' => $c->id, 'credit_limit' => $limit, 'offline_limit' => '0', 'terms_days' => 30, 'billing_email' => $email]);
    }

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

    private function lines(string $unit = '100.00', string $qty = '2'): array
    {
        return [['description' => 'Catering', 'qty' => $qty, 'unit' => $unit, 'tax_pct' => '16']];
    }

    private function bank()
    {
        return app(FinanceService::class)->saveAccount($this->user('accountant'), null, ['name' => 'Bank '.random_int(1, 99999), 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
    }

    public function test_issue_charges_the_account_and_posts_revenue_and_vat(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $inv = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines()]));
        $this->assertSame('issued', $inv->status);
        $this->assertSame(20000, (int) $inv->subtotal_cents);
        $this->assertSame(3200, (int) $inv->tax_cents);
        $this->assertSame(23200, app(CorporateAccountService::class)->balance($a));
        $this->assertSame(23200, app(ChartService::class)->balanceCents(ChartService::byKey('customer_receivable')));
        $this->assertSame(3200, app(ChartService::class)->balanceCents(ChartService::byKey('vat_out')));
        $this->assertSame(20000, app(ChartService::class)->balanceCents(ChartService::byKey('sales')));
        app(\App\Services\PostingService::class)->sync($acc);                                   // the account sync must not post it a second time
        $this->assertSame(23200, app(ChartService::class)->balanceCents(ChartService::byKey('customer_receivable')));
    }

    public function test_over_the_limit_waits_for_a_second_person_to_approve(): void
    {
        app(TaxService::class)->seed();
        $svc = app(ArService::class);
        $author = $this->user('accountant');
        $a = $this->account('100');
        $inv = $svc->issue($author, $svc->create($author, $a, ['lines' => $this->lines()]));
        $this->assertSame('pending', $inv->status);
        $this->assertSame(0, app(CorporateAccountService::class)->balance($a));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->decide($author, $inv, true, null)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->decide($this->user('accountant'), $inv, false, '')));
        $ok = $svc->decide($this->user('accountant'), $inv->fresh(), true, 'Agreed with the owner');
        $this->assertSame('issued', $ok->status);
        $this->assertSame(23200, app(CorporateAccountService::class)->balance($a));
    }

    public function test_receipts_match_oldest_first_and_extra_stays_on_account_until_the_next_invoice(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $bank = $this->bank();
        $i1 = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '1'), 'issue_date' => now()->subDays(40)->toDateString()]));   // 116.00
        $i2 = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('200.00', '1')]));                                                          // 232.00
        $r = $svc->receive($acc, $a, '150.00', $bank->id, 'SLIP-1');
        $this->assertSame(15000, $r['matched']);
        $this->assertSame(0, $r['on_account']);
        $this->assertSame(0, $i1->fresh()->outstanding());                                  // the oldest is paid in full
        $this->assertSame(19800, $i2->fresh()->outstanding());                              // 232.00 less 34.00
        $dep = $svc->receive($acc, $a, '500.00', $bank->id, 'DEP-1', []);                   // a deposit: matched to nothing
        $this->assertSame(0, $dep['matched']);
        $this->assertSame(50000, $dep['on_account']);
        $i3 = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '1')]));
        $this->assertSame(0, $i3->outstanding());                                           // the deposit was applied when it was issued
        $this->assertSame(0, $i2->fresh()->outstanding());
        $this->assertSame(18600, $svc->unallocated(\App\Models\CustomerLedger::find($dep['entry']->id)));   // 500.00 less 198.00 and 116.00
    }

    public function test_cannot_match_more_than_the_payment_or_the_invoice(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $inv = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '1')]));
        $r = $svc->receive($acc, $a, '50.00', $this->bank()->id, 'P1', []);
        $this->assertSame(5000, $svc->allocate($acc, $r['entry'], $inv, 999999));
        $this->assertSame(0, $svc->allocate($acc, $r['entry'], $inv->fresh(), 100));
        $al = ArAllocation::first();
        $svc->unallocate($acc, $al);
        $this->assertSame(11600, $inv->fresh()->outstanding());
        $this->assertSame(5000, $svc->unallocated($r['entry']->fresh()));
    }

    public function test_credit_note_lowers_the_balance_vat_and_revenue_and_is_capped(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $inv = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '2')]));    // 232.00
        $cn = $svc->creditNote($acc, $inv, [['description' => 'One portion', 'qty' => '1', 'unit' => '100.00', 'tax_pct' => '16']], 'Short delivery');
        $this->assertSame(11600, (int) $cn->total_cents);
        $this->assertSame(11600, app(CorporateAccountService::class)->balance($a));
        $this->assertSame(11600, $inv->fresh()->outstanding());
        $this->assertSame(1600, app(ChartService::class)->balanceCents(ChartService::byKey('vat_out')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->creditNote($acc, $inv->fresh(), $this->lines('100.00', '2'), 'Too much')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->void($acc, $inv->fresh(), 'Mistake')));      // a credit note is matched to it
    }

    public function test_void_reverses_the_charge_and_the_journal(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $inv = $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines()]));
        $svc->void($acc, $inv, 'Wrong customer');
        $this->assertSame('void', $inv->fresh()->status);
        $this->assertSame(0, app(CorporateAccountService::class)->balance($a));
        $this->assertSame(0, app(ChartService::class)->balanceCents(ChartService::byKey('customer_receivable')));
        $this->assertSame(0, app(ChartService::class)->balanceCents(ChartService::byKey('sales')));
    }

    public function test_recurring_invoices_issue_once_per_date(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $r = $svc->saveRecurring($acc, $a, ['title' => 'Monthly lunches', 'frequency' => 'monthly', 'next_date' => now()->subMonths(2)->toDateString(), 'lines' => $this->lines('100.00', '1')]);
        $x = $svc->runRecurring($acc);
        $this->assertSame(3, $x['made']);                                                  // two months ago, last month, this month
        $this->assertSame(0, $svc->runRecurring($acc)['made']);
        $this->assertSame(3, \App\Models\ArInvoice::where('recurring_id', $r->id)->count());
        $this->assertGreaterThan(now()->toDateString(), $r->fresh()->next_date->toDateString());
    }

    public function test_reminders_go_out_by_stage_and_only_once(): void
    {
        Mail::fake();
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account('5000', 'ap@acme.test');
        $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '1'), 'issue_date' => now()->subDays(60)->toDateString()]));   // due 30 days ago
        $this->assertSame(1, $svc->sendReminders()['sent']);
        $this->assertSame(1, $svc->sendReminders()['sent']);                               // the next stage (one per run)
        $this->assertSame(1, $svc->sendReminders()['sent']);
        $this->assertSame(0, $svc->sendReminders()['sent']);                               // all three stages done
        Mail::assertSentCount(3);
        $b = $this->account('5000');                                                        // no billing email
        $svc->issue($acc, $svc->create($acc, $b, ['lines' => $this->lines('10.00', '1'), 'issue_date' => now()->subDays(60)->toDateString()]));
        $this->assertSame(1, $svc->sendReminders()['no_email']);
    }

    public function test_receivable_reports_run_and_agree_with_the_invoices(): void
    {
        app(TaxService::class)->seed();
        $acc = $this->user('accountant');
        $svc = app(ArService::class);
        $a = $this->account();
        $svc->issue($acc, $svc->create($acc, $a, ['lines' => $this->lines('100.00', '1'), 'issue_date' => now()->subDays(45)->toDateString()]));
        $svc->receive($acc, $a, '300.00', $this->bank()->id, 'DEP', []);                  // a deposit made after the invoice stays unmatched
        foreach (array_keys(ArReportService::TYPES) as $type) {
            $res = app(FinanceReportService::class)->run($acc, $type, []);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
        $ageing = app(FinanceReportService::class)->run($acc, 'ar_invoice_ageing', []);
        $this->assertSame(11600, array_sum(array_column($ageing['rows'], 'total')));
        $un = app(FinanceReportService::class)->run($acc, 'unapplied_receipts', []);
        $this->assertSame(30000, $un['rows'][0]['unapplied']);
    }
}
