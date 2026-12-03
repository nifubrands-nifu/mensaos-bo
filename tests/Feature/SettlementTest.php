<?php

namespace Tests\Feature;

use App\Models\ProviderTransaction;
use App\Models\SalePayment;
use App\Models\SettlementImport;
use App\Services\ReconciliationService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12g: provider settlement statements matched against POS payments. */
class SettlementTest extends TestCase
{
    private function pay($site, int $id, int $cents, string $at, ?string $ref = null, string $method = 'card'): SalePayment
    {
        return SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => $id, 'pos_order_id' => $id, 'method' => $method, 'tender_label' => ucfirst($method), 'amount_cents' => $cents, 'paid_at' => Carbon::parse($at), 'reference' => $ref]);
    }

    private function world(): array
    {
        $a = $this->user('accountant');
        [$site] = $this->site('REC');
        $this->pay($site, 1, 2500, '2026-11-01 12:30', 'ORD-77');          // has a reference
        $this->pay($site, 2, 1000, '2026-11-01 13:00');                    // matched by amount and time
        $this->pay($site, 3, 4000, '2026-11-01 14:00');                    // two payments of this amount make a line ambiguous
        $this->pay($site, 4, 4000, '2026-11-01 15:00');
        $this->pay($site, 5, 900, '2026-11-01 16:00', null, 'cash');       // not a card payment
        $this->pay($site, 6, 700, '2026-11-01 17:00');                     // the provider never reports this one

        return [app(ReconciliationService::class), $a, $site];
    }

    private const STATEMENT = "provider_ref,kind,gross,fee,settled_on,authorized_at,pos_reference\n"
        ."ch_1,sale,25.00,0.80,2026-11-03,2026-11-01 12:31,ORD-77\n"      // by reference
        ."ch_2,sale,10.00,0.30,2026-11-03,2026-11-01 13:02,\n"            // by amount and time
        ."ch_3,sale,40.00,1.20,2026-11-03,2026-11-01 14:30,\n"            // ambiguous
        ."ch_4,sale,12.34,0.40,2026-11-03,2026-11-01 14:30,\n"            // nothing like it in the POS
        ."ch_5,chargeback,10.00,0,2026-11-04,,\n";                        // needs a person

    private function importAll($svc, $a, $site): void
    {
        $svc->import($a, $site->id, 'Stripe', 'card', self::STATEMENT, 's.csv', true);
    }

    public function test_a_statement_is_previewed_then_imported_and_matched(): void
    {
        [$svc, $a, $site] = $this->world();
        $p = $svc->import($a, $site->id, 'Stripe', 'card', self::STATEMENT, 's.csv', false);
        $this->assertSame(5, $p['new']);
        $this->assertSame(0, SettlementImport::count());           // a preview saves nothing

        $r = $svc->import($a, $site->id, 'Stripe', 'card', self::STATEMENT, 's.csv', true);
        $this->assertSame(2, $r['matched']);
        $this->assertSame(3, $r['exceptions']);
        $tx = ProviderTransaction::all()->keyBy('provider_ref');
        $this->assertSame('reference', $tx['ch_1']->match_basis);
        $this->assertSame('matched', $tx['ch_1']->status);
        $this->assertSame('amount_time', $tx['ch_2']->match_basis);
        $this->assertSame(970, $tx['ch_2']->net_cents);            // 10.00 less 0.30
        $this->assertStringContainsString('2 POS payments', $tx['ch_3']->exception_reason);
        $this->assertNull($tx['ch_3']->sale_payment_id);
        $this->assertStringContainsString('No POS payment found', $tx['ch_4']->exception_reason);
        $this->assertStringContainsString('link it by hand', $tx['ch_5']->exception_reason);
        $this->assertDatabaseHas('audit_log', ['action' => 'settlement.import']);
        $t = $svc->totals(SettlementImport::first());
        $this->assertSame(2, $t['matched']);
        $this->assertSame(3, $t['exceptions']);
        $this->assertSame(2500 + 1000 + 4000 + 1234 - 1000, $t['gross']);   // the chargeback is taken off
    }

    public function test_importing_again_is_safe_and_changed_figures_are_reported_not_overwritten(): void
    {
        [$svc, $a, $site] = $this->world();
        $this->importAll($svc, $a, $site);
        $again = $svc->import($a, $site->id, 'Stripe', 'card', self::STATEMENT, 's.csv', false);
        $this->assertSame(0, $again['new']);
        $this->assertSame(5, $again['duplicates']);
        try {
            $svc->import($a, $site->id, 'Stripe', 'card', self::STATEMENT, 's.csv', true);
            $this->fail('imported nothing new');
        } catch (ValidationException) {
            $this->assertSame(1, SettlementImport::count());
            $this->assertSame(5, ProviderTransaction::count());
        }
        $changed = str_replace('ch_2,sale,10.00,0.30', 'ch_2,sale,11.00,0.30', self::STATEMENT).'ch_6,sale,5.00,0.10,2026-11-03,2026-11-01 18:00,'."\n";
        $r = $svc->import($a, $site->id, 'Stripe', 'card', $changed, null, true);
        $this->assertSame(1, $r['new']);
        $this->assertCount(1, $r['conflicts']);
        $this->assertSame(1000, ProviderTransaction::where('provider_ref', 'ch_2')->value('gross_cents'));   // left as it was
    }

    public function test_bad_lines_are_reported_with_their_line_numbers(): void
    {
        [$svc, $a, $site] = $this->world();
        $csv = "provider_ref,kind,gross,fee,settled_on\n"
            .",sale,5,0,2026-11-01\n"           // 2: no reference
            ."a,swap,5,0,2026-11-01\n"          // 3: bad kind
            ."b,sale,abc,0,2026-11-01\n"        // 4: bad amount
            ."c,sale,5,9,2026-11-01\n"          // 5: fee above gross
            ."d,sale,5,0,2026-13-45\n"          // 6: bad date
            ."e,sale,5,0,2026-11-01\n"          // 7: fine
            ."e,sale,6,0,2026-11-01\n";         // 8: repeated in the file
        $p = $svc->import($a, $site->id, 'Stripe', 'card', $csv, null, false);
        $this->assertSame(1, $p['new']);
        $this->assertSame([2, 3, 4, 5, 6, 8], array_column($p['errors'], 'line'));
        foreach (["provider_ref\n1", "gross,fee\n5,1", ''] as $bad) {
            try {
                $svc->import($a, $site->id, 'Stripe', 'card', $bad, null, false);
                $this->fail('accepted a bad header');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_a_reference_match_with_a_different_amount_is_an_exception_with_the_variance(): void
    {
        [$svc, $a, $site] = $this->world();
        $svc->import($a, $site->id, 'Stripe', 'card', "provider_ref,gross,pos_reference\nch_9,26.00,ORD-77\n", null, true);
        $t = ProviderTransaction::firstOrFail();
        $this->assertSame('exception', $t->status);
        $this->assertSame(100, $t->variance_cents);
        $this->assertStringContainsString('Amount differs', $t->exception_reason);
        $this->assertNotNull($t->sale_payment_id);
    }

    public function test_linking_accepting_and_matching_again_are_each_a_decision(): void
    {
        [$svc, $a, $site] = $this->world();
        $this->importAll($svc, $a, $site);
        $tx = ProviderTransaction::all()->keyBy('provider_ref');

        $svc->linkManually($a, $tx['ch_3'], SalePayment::where('pos_payment_id', 3)->value('id'));
        $this->assertSame('matched', $tx['ch_3']->refresh()->status);
        $this->assertSame('manual', $tx['ch_3']->match_basis);
        try {
            $svc->linkManually($a, $tx['ch_4'], SalePayment::where('pos_payment_id', 3)->value('id'));
            $this->fail('payment matched twice');
        } catch (ApiError $e) {
            $this->assertSame('ALREADY_MATCHED', $e->errorCode);
        }
        $svc->linkManually($a, $tx['ch_4'], SalePayment::where('pos_payment_id', 6)->value('id'));   // 12.34 against 7.00
        $this->assertSame('exception', $tx['ch_4']->refresh()->status);
        $this->assertSame(534, $tx['ch_4']->variance_cents);

        try {
            $svc->accept($this->user('manager'), $tx['ch_4'], 'Fee error');
            $this->fail('manager accepted');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        try {
            $svc->accept($a, $tx['ch_4'], '');
            $this->fail('no note');
        } catch (ValidationException) {
            $this->assertSame('exception', $tx['ch_4']->refresh()->status);
        }
        $svc->accept($a, $tx['ch_4'], 'Provider charged a handling amount; agreed by phone');
        $this->assertSame('accepted', $tx['ch_4']->refresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'settlement.accept']);
        try {
            $svc->accept($a, $tx['ch_4'], 'again');
            $this->fail('accepted twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
    }

    public function test_late_pos_data_is_picked_up_by_matching_again(): void
    {
        [$svc, $a, $site] = $this->world();
        $this->importAll($svc, $a, $site);
        $imp = SettlementImport::firstOrFail();
        $this->pay($site, 7, 1234, '2026-11-01 14:25');                    // the POS record arrives late
        $r = $svc->rematch($a, $imp);
        $this->assertSame(1, $r['matched']);
        $this->assertSame('matched', ProviderTransaction::where('provider_ref', 'ch_4')->value('status'));
    }

    public function test_pos_payments_the_provider_never_reported_are_listed(): void
    {
        [$svc, $a, $site] = $this->world();
        $this->importAll($svc, $a, $site);
        $ids = collect($svc->missingFromProvider($a, $site->id, 'card', '2026-11-01', '2026-11-01'))->pluck('id')->all();
        $this->assertContains(SalePayment::where('pos_payment_id', 6)->value('id'), $ids);
        $this->assertNotContains(SalePayment::where('pos_payment_id', 1)->value('id'), $ids);   // matched
        $this->assertNotContains(SalePayment::where('pos_payment_id', 5)->value('id'), $ids);   // cash, not card
    }

    public function test_permissions_and_site_scope(): void
    {
        [$svc, $a, $site] = $this->world();
        try {
            $svc->import($this->user('viewer'), $site->id, 'Stripe', 'card', self::STATEMENT, null, false);
            $this->fail('viewer imported');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        [$other] = $this->site('OTH');
        $limited = $this->user('accountant', ['all_sites' => false]);
        $limited->sites()->sync([$other->id]);
        try {
            $svc->import($limited, $site->id, 'Stripe', 'card', self::STATEMENT, null, false);
            $this->fail('crossed sites');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $this->importAll($svc, $a, $site);
        $this->actingAs($limited)->get(route('settlements.show', SettlementImport::first()))->assertForbidden();
    }

    public function test_the_screens_work(): void
    {
        [$svc, $a, $site] = $this->world();
        $this->actingAs($a)->get(route('settlements.index'))->assertOk();
        $this->post(route('settlements.import'), ['site' => $site->id, 'provider' => 'Stripe', 'pos_tender' => 'card', 'statement' => self::STATEMENT, 'do' => 'preview'])->assertRedirect(route('settlements.index'));
        $this->assertSame(0, SettlementImport::count());
        $this->post(route('settlements.import'), ['site' => $site->id, 'provider' => 'Stripe', 'pos_tender' => 'card', 'statement' => self::STATEMENT, 'do' => 'import'])->assertRedirect();
        $imp = SettlementImport::firstOrFail();
        $this->get(route('settlements.show', $imp))->assertOk()->assertSee('ch_3')->assertSee('Need a look');
        $this->get(route('settlements.missing', ['site' => $site->id, 'from' => '2026-11-01', 'to' => '2026-11-01']))->assertOk();
        $tx = ProviderTransaction::where('provider_ref', 'ch_5')->firstOrFail();
        $this->post(route('settlements.accept', $tx), ['note' => 'Customer was refunded elsewhere'])->assertRedirect();
        $this->assertSame('accepted', $tx->refresh()->status);
        $this->post(route('settlements.rematch', $imp))->assertRedirect();
        $this->actingAs($this->user('viewer'))->get(route('settlements.index'))->assertForbidden();
    }
}
