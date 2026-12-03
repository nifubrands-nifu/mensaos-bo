<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Event;
use App\Models\EventInvoice;
use App\Models\EventLedger;
use App\Models\FinancialAccount;
use App\Models\Reservation;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Site;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\ChartService;
use App\Services\CorporateAccountService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\FinanceService;
use App\Services\LedgerReportService;
use App\Services\PostingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 15b: venues, reservations, events with quotations, deposits and invoices, their ledger postings and the POS feed. */
class BookingsTest extends TestCase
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

    private ?FinancialAccount $bankAcct = null;

    private function venue(Site $site, string $name = 'Grand Hall', int $seats = 100): Venue
    {
        return Venue::where('site_id', $site->id)->where('name', $name)->first() ?? app(BookingService::class)->saveVenue($this->user('manager'), null, ['site_id' => $site->id, 'name' => $name, 'kind' => 'hall', 'seated_capacity' => $seats, 'standing_capacity' => $seats + 50]);
    }

    private function customer(?string $name = null, string $type = 'person'): Customer
    {
        static $n = 0;
        $name ??= 'Guest '.(++$n);

        return app(CustomerService::class)->save($this->user('manager'), null, ['type' => $type, 'display_name' => $name]);
    }

    private function day(int $plus = 10): string
    {
        return now()->addDays($plus)->toDateString();
    }

    private function bank(): FinancialAccount
    {
        return $this->bankAcct ??= app(FinanceService::class)->saveAccount($this->user('accountant'), null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
    }

    private function res(Site $site, array $over = []): array
    {
        return $over + ['site_id' => $site->id, 'guest_name' => 'Walk Guest', 'party_size' => 4, 'date' => $this->day(), 'time' => '19:00'];
    }

    private function eventIn(Site $site, Venue $v, Customer $c, array $over = []): Event
    {
        return app(EventService::class)->create($this->user('manager'), $over + ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => 'Wedding of A and B', 'kind' => 'wedding',
            'date' => $this->day(20), 'start_time' => '12:00', 'end_time' => '18:00', 'guests_expected' => 100]);
    }

    /** An event with a buffet for each guest: 50.00 x 100 + 16% VAT = 5,800.00; deposit 30% = 1,740.00 */
    private function quoted(Site $site, ?Venue $v = null, ?Customer $c = null, array $over = []): Event
    {
        $m = $this->user('manager');
        $e = $this->eventIn($site, $v ?? $this->venue($site), $c ?? $this->customer(), $over);
        app(EventService::class)->addLine($m, $e, ['kind' => 'menu', 'description' => 'Buffet', 'per_guest' => '1', 'unit_price' => '50']);
        app(EventService::class)->issueQuote($m, $e);

        return $e->refresh();
    }

    private function confirmed(Site $site, ?Venue $v = null, ?Customer $c = null, array $over = []): Event
    {
        $e = $this->quoted($site, $v, $c, $over);
        app(EventService::class)->receive($this->user('accountant'), $e, 'deposit', '1740', $this->bank()->id, 'DEP-1');

        return app(EventService::class)->confirm($this->user('manager'), $e);
    }

    private function started(Event $e): void
    {
        Event::whereKey($e->id)->update(['starts_at' => now()->subHours(5), 'ends_at' => now()->subHour()]);
    }

    // ------------------------------------------------------------ set-up

    public function test_venues_packages_and_rules_are_validated_and_permissioned(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(BookingService::class);
        $ok = ['site_id' => $site->id, 'name' => 'Terrace', 'kind' => 'outdoor', 'seated_capacity' => 40];
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveVenue($this->user('accountant'), null, $ok)));
        foreach ([['name' => ''], ['kind' => 'cave'], ['seated_capacity' => 0], ['seated_capacity' => 'x'], ['standing_capacity' => 10], ['site_id' => 0]] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->saveVenue($this->user('manager'), null, $bad + $ok)), json_encode($bad));
        }
        $v = $svc->saveVenue($this->user('manager'), null, $ok);
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveVenue($this->user('manager'), null, $ok)));                // one name per site
        $scoped = $this->user('manager', ['all_sites' => false]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveVenue($scoped, null, ['name' => 'Other'] + $ok)));
        $svc->saveVenue($this->user('manager'), $v, ['seated_capacity' => 60] + $ok);
        $this->assertSame(60, $v->refresh()->seated_capacity);
        $this->assertDatabaseHas('audit_log', ['action' => 'venue.update']);
        $svc->create($this->user('manager'), $this->res($site, ['venue_id' => $v->id]));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->saveVenue($this->user('manager'), $v, ['is_active' => false] + $ok)));   // it has bookings
        $p = $svc->savePackage($this->user('manager'), null, ['name' => 'Buffet', 'unit_price' => '50', 'tax_rate' => '16', 'per_guest' => true]);
        $this->assertSame(1600, $p->tax_bp);
        $this->assertSame('INVALID', $this->code(fn () => $svc->savePackage($this->user('manager'), null, ['name' => 'Buffet', 'unit_price' => '5'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->savePackage($this->user('manager'), null, ['name' => 'Free', 'unit_price' => '-5'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->savePackage($this->user('manager'), null, ['name' => 'Taxy', 'unit_price' => '5', 'tax_rate' => '90'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveSettings($this->user('manager'), ['bq_deposit_pct' => 150])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveSettings($this->user('accountant'), ['bq_deposit_pct' => 10])));
        $svc->saveSettings($this->user('manager'), ['bq_deposit_pct' => 40]);
        $this->assertSame(40, BookingService::setting('bq_deposit_pct'));
        $this->assertSame(1600, BookingService::setting('bq_tax_bp'));
    }

    // ------------------------------------------------------------ reservations

    public function test_a_reservation_is_booked_in_site_time_and_checks_the_room(): void
    {
        [$site] = $this->site('NBO', 'Africa/Nairobi');
        $v = $this->venue($site, 'Dining', 10);
        $svc = app(BookingService::class);
        $m = $this->user('manager');
        $r = $svc->create($m, $this->res($site, ['venue_id' => $v->id, 'party_size' => 6]));
        $this->assertSame('RSV-NBO-000001', $r->number);
        $this->assertSame($this->day().' 16:00', $r->starts_at->utc()->format('Y-m-d H:i'));                                      // 19:00 in Nairobi
        $this->assertSame('confirmed', $r->status);
        $this->assertSame(90, $r->duration_min);
        $full = $this->code(fn () => $svc->create($m, $this->res($site, ['venue_id' => $v->id, 'party_size' => 6])));
        $this->assertSame('FULL', $full);                                                                                          // 4 seats left
        $svc->create($m, $this->res($site, ['venue_id' => $v->id, 'party_size' => 4]));
        $this->assertSame('FULL', $this->code(fn () => $svc->create($m, $this->res($site, ['venue_id' => $v->id, 'party_size' => 1]))));
        $svc->create($m, $this->res($site, ['venue_id' => $v->id, 'party_size' => 6, 'time' => '21:00']));                      // after the first stays end
        $this->assertSame(3, Reservation::count());
        foreach ([['guest_name' => ''], ['party_size' => 0], ['party_size' => 9999], ['date' => 'tomorrow'], ['time' => '25:00'], ['date' => '2020-01-01'], ['phone' => 'abc'], ['duration_min' => 5], ['venue_id' => 9999], ['customer' => 'NOPE']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->create($m, $bad + $this->res($site))), json_encode($bad));
        }
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->create($this->user('accountant'), $this->res($site))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->create($this->user('viewer'), $this->res($site))));
        $scoped = $this->user('manager', ['all_sites' => false]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->create($scoped, $this->res($site))));
        $a = $svc->create($m, $this->res($site, ['key' => 'rsv-key-1', 'guest_name' => 'Once']));                                 // a double click makes one
        $b = $svc->create($m, $this->res($site, ['key' => 'rsv-key-1', 'guest_name' => 'Once']));
        $this->assertSame($a->id, $b->id);
        $c = $this->customer('Linked Guest');
        $linked = $svc->create($m, $this->res($site, ['guest_name' => '', 'customer' => $c->number]));
        $this->assertSame($c->id, $linked->customer_id);
        $this->assertSame('Linked Guest', $linked->guest_name);
    }

    public function test_a_big_party_waits_for_approval_and_a_reservation_follows_its_states(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(BookingService::class);
        $m = $this->user('manager');
        $big = $svc->create($m, $this->res($site, ['party_size' => 12]));
        $this->assertSame('requested', $big->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $big, 'seated')));                                     // not approved yet
        $svc->move($m, $big, 'confirmed');
        $r = $svc->create($m, $this->res($site, ['party_size' => 2]));
        $this->assertSame('INVALID', $this->code(fn () => $svc->move($m, $r, 'cancelled', ' ')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $r, 'no_show')));                                       // too early
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $r, 'completed')));
        $svc->move($m, $r, 'seated', null, 'T12');
        $this->assertSame('T12', $r->refresh()->table_label);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $r, 'cancelled', 'Changed mind')));                      // seated guests are not cancelled
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->update($m, $r, $this->res($site))));
        $svc->move($m, $r, 'completed');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $r, 'seated')));
        $x = $svc->create($m, $this->res($site, ['party_size' => 2]));
        $svc->move($m, $x, 'cancelled', 'Guest called');
        $this->assertSame('Guest called', $x->refresh()->cancel_reason);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->move($m, $x, 'confirmed')));
        Reservation::whereKey($big->id)->update(['starts_at' => now()->subHour()]);
        $svc->move($m, $big->refresh(), 'no_show');
        $this->assertSame('no_show', $big->refresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'reservation.no_show']);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->move($this->user('viewer'), $x, 'confirmed')));
        // changing a party to a big one asks for approval again
        $y = $svc->create($m, $this->res($site, ['party_size' => 2]));
        $y = $svc->update($m, $y, $this->res($site, ['party_size' => 15, 'time' => '20:00']));
        $this->assertSame('requested', $y->status);
        $this->assertSame($this->day().' 20:00', $y->starts_at->utc()->format('Y-m-d H:i'));
    }

    public function test_the_till_seats_a_reservation_once(): void
    {
        [$site, $token] = $this->site('AAA');
        [$other] = $this->site('BBB');
        $m = $this->user('manager');
        $r = app(BookingService::class)->create($m, $this->res($site));
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => $r->number])->assertStatus(401);
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => $r->number, 'table' => 'T4'], $this->bearer($token))->assertOk()->assertJson(['status' => 'seated', 'repeat' => false]);
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => $r->number, 'table' => 'T9'], $this->bearer($token))->assertOk()->assertJson(['status' => 'seated', 'repeat' => true]);
        $this->assertSame('T4', $r->refresh()->table_label);
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => 'RSV-AAA-999999'], $this->bearer($token))->assertStatus(404);
        $o = app(BookingService::class)->create($m, $this->res($other));
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => $o->number], $this->bearer($token))->assertStatus(404);   // another site's reservation
        $c = app(BookingService::class)->create($m, $this->res($site, ['guest_name' => 'Gone']));
        app(BookingService::class)->move($m, $c, 'cancelled', 'x');
        $this->postJson('/api/v1/sync/reservations/seat', ['number' => $c->number], $this->bearer($token))->assertStatus(409);
    }

    // ------------------------------------------------------------ events

    public function test_an_event_needs_a_venue_customer_and_sensible_times(): void
    {
        [$site] = $this->site('AAA');
        $v = $this->venue($site);
        $c = $this->customer();
        $svc = app(EventService::class);
        $m = $this->user('manager');
        $ok = ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => 'Gala', 'kind' => 'corporate', 'date' => $this->day(20), 'start_time' => '18:00', 'end_time' => '23:00', 'guests_expected' => 80];
        foreach ([['name' => ''], ['kind' => 'rave'], ['venue_id' => 999], ['customer' => ''], ['customer' => 'NOPE'], ['guests_expected' => 0], ['guests_expected' => 500], ['guests_guaranteed' => 500], ['date' => '2020-01-01'], ['start_time' => 'late'], ['bill_to_account' => '1'], ['notes' => str_repeat('x', 501)]] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->create($m, $bad + $ok)), json_encode($bad));
        }
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->create($this->user('accountant'), $ok)));
        $e = $svc->create($m, $ok);
        $this->assertSame('EVT-AAA-000001', $e->number);
        $this->assertSame('enquiry', $e->status);
        $over = $svc->create($m, ['end_time' => '02:00', 'name' => 'Late night'] + $ok);                                          // ends the next morning
        $this->assertSame(8 * 60, (int) (($over->ends_at->timestamp - $over->starts_at->timestamp) / 60));
        $same = $svc->create($m, ['key' => 'evt-key-1'] + $ok);
        $this->assertSame($same->id, $svc->create($m, ['key' => 'evt-key-1'] + $ok)->id);
        $erased = $this->customer('Gone Person');
        $erased->update(['erased_at' => now()]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->create($m, ['customer' => $erased->number] + $ok)));
    }

    public function test_totals_use_the_head_count_for_per_guest_lines_and_round_the_vat(): void
    {
        $t = EventService::totals([
            ['description' => 'Buffet', 'qty' => 1, 'per_guest' => true, 'unit_price_cents' => 5000, 'tax_bp' => 1600],
            ['description' => 'Hall hire', 'qty' => 1, 'per_guest' => false, 'unit_price_cents' => 12345, 'tax_bp' => 1600],
            ['description' => 'Cake', 'qty' => 2.5, 'per_guest' => false, 'unit_price_cents' => 333, 'tax_bp' => 0],
        ], 80);
        $this->assertSame(400000, $t['lines'][0]['net_cents']);
        $this->assertSame(64000, $t['lines'][0]['tax_cents']);
        $this->assertSame(1975, $t['lines'][1]['tax_cents']);                                                                       // 12345 x 16% = 1975.2
        $this->assertSame(833, $t['lines'][2]['net_cents']);                                                                        // 832.5 rounds up
        $this->assertSame(400000 + 12345 + 833, $t['subtotal']);
        $this->assertSame($t['subtotal'] + 64000 + 1975, $t['total']);
    }

    public function test_the_quotation_is_kept_as_issued_and_a_change_withdraws_it(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(EventService::class);
        $e = $this->eventIn($site, $this->venue($site), $this->customer());
        $this->assertSame('INVALID', $this->code(fn () => $svc->issueQuote($m, $e)));                                               // nothing to quote
        foreach ([['description' => ''], ['unit_price' => 'abc'], ['qty' => 0], ['tax_rate' => '99'], ['kind' => 'magic']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->addLine($m, $e, $bad + ['description' => 'Cake', 'unit_price' => '10'])), json_encode($bad));
        }
        $p = app(BookingService::class)->savePackage($m, null, ['name' => 'Gold menu', 'unit_price' => '60', 'tax_rate' => '16', 'per_guest' => true, 'description' => '3 courses']);
        $svc->addPackage($m, $e, $p->id);
        $line = $svc->addLine($m, $e, ['kind' => 'venue', 'description' => 'Hall hire', 'unit_price' => '1000']);
        $q = $svc->issueQuote($m, $e);
        $this->assertSame(1, $q->version);
        $this->assertSame(100 * 6000 + 100000 + (int) round(100 * 6000 * .16) + (int) round(100000 * .16), $q->total_cents);
        $this->assertSame((int) round($q->total_cents * .30), $e->refresh()->deposit_required_cents);
        $this->assertSame('quoted', $e->status);
        $svc->updateLine($m, $line, ['kind' => 'venue', 'description' => 'Hall hire', 'unit_price' => '900']);                       // the offer on the table no longer matches
        $this->assertSame('enquiry', $e->refresh()->status);
        $this->assertSame('superseded', $q->refresh()->status);
        $this->assertSame(0, $e->deposit_required_cents);
        $q2 = $svc->issueQuote($m, $e);
        $this->assertSame(2, $q2->version);
        $this->assertSame($q->total_cents, 100 * 6000 + 100000 + (int) round(100 * 6000 * .16) + (int) round(100000 * .16));       // version 1 is still what was offered
        $svc->removeLine($m, $line);
        $this->assertSame('enquiry', $e->refresh()->status);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->addLine($this->user('accountant'), $e, ['description' => 'x', 'unit_price' => '1'])));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->complete($m, $e, 50)));
    }

    public function test_a_quoted_venue_is_held_and_two_events_cannot_share_it(): void
    {
        [$site] = $this->site('AAA');
        $v = $this->venue($site);
        $a = $this->quoted($site, $v);
        $m = $this->user('manager');
        $svc = app(EventService::class);
        $b = $this->eventIn($site, $v, $this->customer('Other Person'), ['start_time' => '15:00', 'end_time' => '18:30']);
        $svc->addLine($m, $b, ['description' => 'Buffet', 'unit_price' => '10']);
        $this->assertSame('VENUE_BUSY', $this->code(fn () => $svc->issueQuote($m, $b)));                                            // held by the first
        $later = $this->eventIn($site, $v, $this->customer('Third Person'), ['start_time' => '19:00', 'end_time' => '23:00']);
        $svc->addLine($m, $later, ['description' => 'Buffet', 'unit_price' => '10']);
        $svc->issueQuote($m, $later);                                                                                               // starts after the first ends
        $svc->cancel($m, $a, 'Customer withdrew');
        $svc->issueQuote($m, $b);                                                                                                   // the hold is released
        $this->assertSame('quoted', $b->refresh()->status);
        // a table reservation in the venue at that time also blocks
        $other = $this->venue($site, 'Garden', 30);
        app(BookingService::class)->create($m, $this->res($site, ['venue_id' => $other->id, 'date' => $this->day(30), 'time' => '13:00']));
        $c = $this->eventIn($site, $other, $this->customer('Fourth Person'), ['date' => $this->day(30), 'start_time' => '12:30', 'end_time' => '15:00', 'guests_expected' => 20]);
        $svc->addLine($m, $c, ['description' => 'Buffet', 'unit_price' => '10']);
        $this->assertSame('VENUE_BUSY', $this->code(fn () => $svc->issueQuote($m, $c)));
        // and a reservation cannot be placed into a held venue
        $this->assertSame('VENUE_BUSY', $this->code(fn () => app(BookingService::class)->create($m, $this->res($site, ['venue_id' => $v->id, 'date' => $this->day(20), 'time' => '20:00']))));
    }

    public function test_confirming_needs_the_deposit_unless_it_is_waived_with_a_reason(): void
    {
        [$site] = $this->site('AAA');
        $e = $this->quoted($site);
        $svc = app(EventService::class);
        $m = $this->user('manager');
        $acc = $this->user('accountant');
        $bank = $this->bank();
        $this->assertSame('DEPOSIT_DUE', $this->code(fn () => $svc->confirm($m, $e)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->receive($m, $e, 'deposit', '100', $bank->id, 'X')));          // the manager role here handles bookings, not the bank
        $row = $svc->receive($acc, $e, 'deposit', '1000', $bank->id, 'DEP-1', 'pay-key-1');
        $this->assertSame($row->id, $svc->receive($acc, $e, 'deposit', '1000', $bank->id, 'DEP-1', 'pay-key-1')->id);            // double click: one payment
        $this->assertSame(100000, $svc->held($e));
        $this->assertSame(100000, $bank->refresh()->balanceCents());
        $this->assertSame('DEPOSIT_DUE', $this->code(fn () => $svc->confirm($m, $e)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->confirm($this->user('accountant'), $e, 'Trusted client')));     // accountants cannot confirm
        foreach ([['deposit', '0'], ['deposit', '-5'], ['gift', '5'], ['deposit', '99999']] as [$k, $a]) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->receive($acc, $e, $k, $a, $bank->id, 'X')), "$k $a");
        }
        $this->assertSame('INVALID', $this->code(fn () => $svc->receive($acc, $e, 'deposit', '5', $bank->id, ' ')));
        $e2 = $svc->confirm($this->user('owner'), $e, 'Long-standing client');                                                    // the owner may waive
        $this->assertSame('confirmed', $e2->status);
        $this->assertSame('Long-standing client', $e2->deposit_waived_reason);
        $this->assertSame('accepted', $svc->currentQuote($e)->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->confirm($m, $e)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->addLine($m, $e, ['description' => 'Late extra', 'unit_price' => '5'])));   // the contract is fixed
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->update($m, $e, ['name' => 'x', 'venue_id' => $e->venue_id, 'date' => $this->day(20), 'start_time' => '12:00', 'end_time' => '18:00', 'guests_expected' => 100])));
        $this->assertDatabaseHas('audit_log', ['action' => 'event.confirm', 'reason' => 'Long-standing client']);
    }

    public function test_an_expired_quotation_cannot_be_accepted(): void
    {
        [$site] = $this->site('AAA');
        $e = $this->quoted($site);
        \App\Models\EventQuote::where('event_id', $e->id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->assertSame('EXPIRED', $this->code(fn () => app(EventService::class)->confirm($this->user('owner'), $e, 'Please')));
        $this->assertSame('INVALID', $this->code(fn () => app(EventService::class)->issueQuote($this->user('manager'), $e, 0)));
        app(EventService::class)->issueQuote($this->user('manager'), $e, 7);
        $this->assertSame('OK', $this->code(fn () => app(EventService::class)->confirm($this->user('owner'), $e->refresh(), 'Please')));
    }

    public function test_a_confirmed_event_can_move_and_grow_but_not_shrink_silently(): void
    {
        [$site] = $this->site('AAA');
        $v = $this->venue($site);
        $e = $this->confirmed($site, $v);
        $m = $this->user('manager');
        $svc = app(EventService::class);
        $when = ['venue_id' => $v->id, 'date' => $this->day(21), 'start_time' => '13:00', 'end_time' => '17:00'];
        $this->assertSame('INVALID', $this->code(fn () => $svc->reschedule($m, $e, $when, ' ')));
        $svc->reschedule($m, $e, $when, 'Church booking moved');
        $this->assertSame($this->day(21).' 13:00', $e->refresh()->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertDatabaseHas('audit_log', ['action' => 'event.reschedule', 'reason' => 'Church booking moved']);
        $b = $this->quoted($site, $v, $this->customer('Second'), ['date' => $this->day(22)]);
        $this->assertSame('VENUE_BUSY', $this->code(fn () => $svc->reschedule($m, $e, ['date' => $this->day(22)] + $when, 'Try')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->amend($m, $e, ['guests_guaranteed' => 90])));                      // down: needs a new quotation
        $svc->amend($m, $e, ['guests_guaranteed' => 120, 'dietary_notes' => '5 vegan']);
        $this->assertSame(120, $e->refresh()->guests_guaranteed);
        $this->assertSame('5 vegan', $e->dietary_notes);
        $this->assertSame('INVALID', $this->code(fn () => $svc->amend($m, $e, ['guests_guaranteed' => 999])));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->amend($m, $b, ['notes' => 'x'])));                               // only confirmed events
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reschedule($m, $b, $when, 'x')));
    }

    public function test_completing_needs_the_day_to_have_come_and_a_head_count(): void
    {
        [$site] = $this->site('AAA');
        $e = $this->confirmed($site);
        $svc = app(EventService::class);
        $m = $this->user('manager');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->complete($m, $e, 90)));                                          // not started
        $this->started($e);
        $this->assertSame('INVALID', $this->code(fn () => $svc->complete($m, $e, 0)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->complete($m, $e, 'many')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->complete($this->user('viewer'), $e, 90)));
        $svc->complete($m, $e, 112);
        $this->assertSame(112, $e->refresh()->guests_final);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->complete($m, $e, 90)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->cancel($m, $e, 'Too late')));
    }

    // ------------------------------------------------------------ money

    public function test_cancelling_with_money_held_says_where_it_goes(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(EventService::class);
        $m = $this->user('manager');
        $acc = $this->user('accountant');
        $bank = $this->bank();
        $e = $this->confirmed($site);                                                                                              // 1,740.00 held
        $this->assertSame('INVALID', $this->code(fn () => $svc->cancel($m, $e, ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->cancel($this->user('owner'), $e, 'Postponed')));                    // money held: choose
        $this->assertSame('INVALID', $this->code(fn () => $svc->cancel($this->user('owner'), $e, 'Postponed', 'refund')));          // and from where
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->cancel($this->user('manager', ['role' => 'configurator']), $e, 'x', 'refund', $bank->id)));
        $svc->receive($acc, $e, 'payment', '100', $bank->id, 'PAY-2');
        $before = $bank->refresh()->balanceCents();
        $svc->cancel($this->user('owner'), $e, 'Postponed', 'refund', $bank->id);
        $this->assertSame(0, $svc->held($e));
        $this->assertSame($before - 184000, $bank->refresh()->balanceCents());
        $this->assertSame('cancelled', $e->refresh()->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->receive($acc, $e, 'payment', '5', $bank->id, 'X')));
        $f = $this->confirmed($site, null, null, ['date' => $this->day(40)]);
        $svc->cancel($this->user('owner'), $f, 'Late cancellation', 'forfeit');
        $this->assertSame(0, $svc->held($f));
        $this->assertSame(1, EventLedger::where('event_id', $f->id)->where('type', 'forfeit')->count());
        $enq = $this->eventIn($site, $this->venue($site, 'Annex'), $this->customer('Nobody'));
        $svc->cancel($m, $enq, 'Went elsewhere');                                                                                  // no money: no choice needed
        $this->assertSame('cancelled', $enq->refresh()->status);
    }

    public function test_a_payment_can_be_reversed_once_and_money_cannot_go_below_zero(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(EventService::class);
        $acc = $this->user('accountant');
        $bank = $this->bank();
        $e = $this->quoted($site);
        $row = $svc->receive($acc, $e, 'deposit', '500', $bank->id, 'DEP-1');
        $this->assertSame('INVALID', $this->code(fn () => $svc->reverse($acc, $row->id, '')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->reverse($this->user('manager', ['role' => 'configurator']), $row->id, 'Wrong')));
        $rev = $svc->reverse($acc, $row->id, 'Cheque bounced');
        $this->assertSame(-50000, $rev->amount_cents);
        $this->assertSame(0, $bank->refresh()->balanceCents());
        $this->assertSame(0, $svc->held($e));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverse($acc, $row->id, 'again')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reverse($acc, $rev->id, 'undo the undo')));
        $this->assertSame('NOT_FOUND', $this->code(fn () => $svc->reverse($acc, 99999, 'x')));
        $a = $svc->receive($acc, $e, 'deposit', '500', $bank->id, 'DEP-2');
        $svc->refund($acc, $e, '200', $bank->id, 'Overpaid');
        $this->assertSame(30000, $svc->held($e));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->refund($acc, $e, '300.01', $bank->id, 'Too much')));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->reverse($acc, $a->id, 'Wrong')));                              // 300 left; reversing 500 would go under
        $this->assertSame('INVALID', $this->code(fn () => $svc->refund($acc, $e, '10', $bank->id, '')));
    }

    public function test_the_invoice_applies_the_deposit_and_needs_the_balance_settled(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(EventService::class);
        $m = $this->user('manager');
        $acc = $this->user('accountant');
        $bank = $this->bank();
        $e = $this->confirmed($site);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->invoice($acc, $e)));                                             // not completed
        $this->started($e);
        $svc->complete($m, $e, 112);                                                                                                // 12 more than the 100 guaranteed
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->invoice($m, $e)));                                                // the manager does not handle the money here
        $this->assertSame('BALANCE_DUE', $this->code(fn () => $svc->invoice($acc, $e)));
        // 112 x 50 = 5,600 + 16% = 6,496.00; held 1,740.00
        $svc->receive($acc, $e, 'payment', '4756', $bank->id, 'PAY-1');
        $inv = $svc->invoice($acc, $e);
        $this->assertSame(112, $inv->guests_billed);
        $this->assertSame(560000, $inv->subtotal_cents);
        $this->assertSame(89600, $inv->tax_cents);
        $this->assertSame(649600, $inv->total_cents);
        $this->assertSame(649600, $inv->deposits_applied_cents);
        $this->assertSame(0, $inv->charged_to_account_cents);
        $this->assertSame('EIN-AAA-000001', $inv->number);
        $this->assertSame('invoiced', $e->refresh()->status);
        $this->assertSame(0, $svc->held($e));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->invoice($acc, $e)));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->refund($acc, $e, '1', $bank->id, 'x')));
        $this->assertSame(1, EventInvoice::count());
        // guaranteed numbers bill even when fewer come
        $f = $this->confirmed($site, null, null, ['date' => $this->day(50)]);
        $this->started($f);
        $svc->complete($m, $f, 60);
        $svc->receive($acc, $f, 'payment', '4060', $bank->id, 'PAY-2');                                                             // 5,800.00 in all
        $this->assertSame(100, $svc->invoice($acc, $f)->guests_billed);
    }

    public function test_the_balance_can_go_to_the_corporate_account_within_its_limit(): void
    {
        [$site] = $this->site('AAA');
        $svc = app(EventService::class);
        $acc = $this->user('accountant');
        $co = $this->customer('Acme Ltd', 'company');
        $account = app(CorporateAccountService::class)->save($acc, null, ['customer_id' => $co->id, 'credit_limit' => '5000', 'offline_limit' => '0', 'terms_days' => 30]);
        $e = $this->quoted($site, null, $co, ['bill_to_account' => '1']);
        $this->assertSame($account->id, $e->corporate_account_id);
        $bank = $this->bank();
        $svc->receive($acc, $e, 'deposit', '1740', $bank->id, 'DEP');
        $svc->confirm($this->user('manager'), $e);
        $this->started($e);
        $svc->complete($this->user('manager'), $e, 100);
        // balance 5,800 - 1,740 = 4,060 within the 5,000 limit
        $inv = $svc->invoice($acc, $e);
        $this->assertSame(406000, $inv->charged_to_account_cents);
        $this->assertSame(406000, app(CorporateAccountService::class)->balance($account));
        $row = CustomerLedger::where('corporate_account_id', $account->id)->first();
        $this->assertSame('event', $row->ref_type);
        $this->assertSame($inv->number, $row->reference);
        // a second event would take it over the limit
        $x = $this->quoted($site, $this->venue($site, 'Other hall'), $co, ['bill_to_account' => '1', 'date' => $this->day(30)]);
        $svc->receive($acc, $x, 'deposit', '100', $bank->id, 'DEP-X');
        $svc->confirm($this->user('owner'), $x, 'Account client');
        $this->started($x);
        $svc->complete($this->user('manager'), $x, 100);
        $this->assertSame('LIMIT', $this->code(fn () => $svc->invoice($acc, $x)));
        app(CorporateAccountService::class)->setStatus($acc, $account, 'on_hold', 'Late payer');
        $this->assertSame('LIMIT', $this->code(fn () => $svc->invoice($acc, $x)));
        $p = $this->customer('No Account Co', 'company');
        $this->assertSame('INVALID', $this->code(fn () => $this->eventIn($site, $this->venue($site, 'Third hall'), $p, ['bill_to_account' => '1'])));
    }

    // ------------------------------------------------------------ the ledger

    public function test_events_post_to_the_ledger_and_the_checks_agree(): void
    {
        [$site] = $this->site('AAA');
        $o = $this->user('owner');
        $acc = $this->user('accountant');
        $svc = app(EventService::class);
        $bal = fn (string $key) => app(ChartService::class)->balanceCents(ChartService::byKey($key));
        $bank = $this->bank();
        $e = $this->confirmed($site);                                                                                              // 1,740.00 held
        $r = app(PostingService::class)->sync($o);
        $this->assertSame([], $r['errors']);
        $this->assertSame(174000, $bal('event_deposits'));
        $this->started($e);
        $svc->complete($this->user('manager'), $e, 100);
        $svc->receive($acc, $e, 'payment', '4060', $bank->id, 'PAY');
        $svc->invoice($acc, $e);
        app(PostingService::class)->sync($o);
        $this->assertSame(0, $bal('event_deposits'));                                                                              // all of it earned
        $this->assertSame(500000, $bal('event_revenue'));
        $this->assertSame(80000, $bal('vat_out'));
        $this->assertSame(0, app(PostingService::class)->sync($o)['posted']);                                                       // nothing twice
        // a kept deposit becomes income
        $f = $this->confirmed($site, null, null, ['date' => $this->day(40)]);
        $svc->cancel($o, $f, 'Late cancellation', 'forfeit');
        app(PostingService::class)->sync($o);
        $this->assertSame(174000, $bal('breakage'));
        $this->assertSame(0, $bal('event_deposits'));
        // an account-billed event posts its receivable, and the customer account check still agrees
        $co = $this->customer('Acme Ltd', 'company');
        app(CorporateAccountService::class)->save($acc, null, ['customer_id' => $co->id, 'credit_limit' => '9000', 'offline_limit' => '0', 'terms_days' => 30]);
        $g = $this->quoted($site, $this->venue($site, 'Other hall'), $co, ['bill_to_account' => '1', 'date' => $this->day(45)]);
        $svc->receive($acc, $g, 'deposit', '1740', $bank->id, 'DEP-G');
        $svc->confirm($this->user('manager'), $g);
        $this->started($g);
        $svc->complete($this->user('manager'), $g, 100);
        $svc->invoice($acc, $g);
        $r = app(PostingService::class)->sync($o);
        $this->assertSame([], $r['errors']);
        $this->assertSame(406000, $bal('customer_receivable'));
        $this->assertSame(1000000, $bal('event_revenue'));
        $checks = collect(app(LedgerReportService::class)->checks($o)['checks']);
        $this->assertSame(0, $checks->firstWhere('label', 'Event deposits against event ledgers')['diff']);
        $this->assertSame(0, $checks->firstWhere('label', 'Customer accounts against the account ledgers')['diff']);
        $this->assertSame(0, $bal('suspense'));
        // a reversed payment is reversed in the books
        $h = $this->quoted($site, $this->venue($site, 'Third hall'), $this->customer('Third'), ['date' => $this->day(50)]);
        $row = $svc->receive($acc, $h, 'deposit', '100', $bank->id, 'DEP-H');
        app(PostingService::class)->sync($o);
        $this->assertSame(10000, $bal('event_deposits'));
        $svc->reverse($acc, $row->id, 'Bounced');
        app(PostingService::class)->sync($o);
        $this->assertSame(0, $bal('event_deposits'));
    }

    // ------------------------------------------------------------ the POS

    public function test_the_pos_feed_is_minimal_and_conditional(): void
    {
        [$site, $token] = $this->site('AAA', 'Africa/Nairobi');
        [$other] = $this->site('BBB');
        $v = $this->venue($site);
        $m = $this->user('manager');
        $e = $this->confirmed($site, $v, null, ['date' => $this->day(3)]);
        $this->quoted($other);                                                                                                      // another site's: not in this feed
        $draft = $this->eventIn($site, $v, $this->customer('Draft Person'), ['date' => $this->day(5)]);                           // an enquiry is not
        app(BookingService::class)->create($m, $this->res($site, ['date' => now()->setTimezone('Africa/Nairobi')->addDay()->toDateString(), 'time' => '12:00', 'phone' => '0712345678', 'notes' => 'Window']));
        $this->getJson('/api/v1/sync/bookings')->assertStatus(401);
        $r = $this->getJson('/api/v1/sync/bookings', $this->bearer($token))->assertOk();
        $this->assertSame('banquet', $r->json('order_type'));
        $this->assertCount(1, $r->json('events'));
        $this->assertSame($e->number, $r->json('events.0.number'));
        $this->assertSame(100, $r->json('events.0.guests'));
        $this->assertCount(1, $r->json('reservations'));
        $this->assertSame('0712345678', $r->json('reservations.0.phone'));                                                          // the host may need to ring a late guest; no email, no money
        $this->assertStringNotContainsString('@', (string) json_encode($r->json('reservations')));
        $this->assertStringNotContainsString('email', $r->getContent());                                                          // deposit state is carried, never the email
        $same = $this->getJson('/api/v1/sync/bookings?have='.$r->json('checksum'), $this->bearer($token))->assertOk();
        $this->assertTrue($same->json('up_to_date'));
        app(EventService::class)->amend($m, $e, ['dietary_notes' => 'Halal only']);
        $changed = $this->getJson('/api/v1/sync/bookings?have='.$r->json('checksum'), $this->bearer($token))->assertOk();
        $this->assertFalse($changed->json('up_to_date'));
        $this->assertSame('Halal only', $changed->json('events.0.dietary_notes'));
    }

    public function test_an_order_can_say_which_event_it_belongs_to(): void
    {
        [$site, $token] = $this->site('AAA');
        [$other] = $this->site('BBB');
        $e = $this->confirmed($site);
        $theirs = $this->confirmed($other, null, null, ['date' => $this->day(25)]);
        $enq = $this->eventIn($site, $this->venue($site, 'Annex'), $this->customer('Enq'), ['date' => $this->day(26)]);
        $ev = fn (int $order, string $number) => ['event_id' => 'order.closed:'.$order, 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => ['order_id' => $order, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000, 'event' => $number]];
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [$ev(1, $e->number), $ev(2, $theirs->number), $ev(3, $enq->number), $ev(4, 'EVT-AAA-999999')]], $this->bearer($token))->assertOk();
        $this->assertSame($e->id, Sale::where('pos_order_id', 1)->value('event_id'));
        $this->assertNull(Sale::where('pos_order_id', 2)->value('event_id'));                                                       // another site's event
        $this->assertNull(Sale::where('pos_order_id', 3)->value('event_id'));                                                       // not confirmed yet
        $this->assertNull(Sale::where('pos_order_id', 4)->value('event_id'));
        $this->assertSame(4, Sale::count());
    }

    // ------------------------------------------------------------ customers and screens

    public function test_a_customer_with_an_open_event_or_booking_cannot_be_erased(): void
    {
        [$site] = $this->site('AAA');
        $o = $this->user('owner');
        $c = $this->customer('Event Person');
        $e = $this->eventIn($site, $this->venue($site), $c);
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->erase($o, $c, 'Request')));
        app(EventService::class)->cancel($this->user('manager'), $e, 'Dropped');
        $r = app(BookingService::class)->create($this->user('manager'), $this->res($site, ['customer' => $c->number]));
        $this->assertSame('BAD_STATE', $this->code(fn () => app(CustomerService::class)->erase($o, $c, 'Request')));
        app(BookingService::class)->move($this->user('manager'), $r, 'cancelled', 'Changed');
        $this->assertSame('OK', $this->code(fn () => app(CustomerService::class)->erase($o, $c, 'Request')));
    }

    public function test_the_calendar_shows_day_week_and_month_with_filters(): void
    {
        [$site] = $this->site('AAA');
        $v = $this->venue($site);
        $m = $this->user('manager');
        $date = $this->day(2);
        $this->quoted($site, $v, null, ['name' => 'Calendar Probe Wedding', 'kind' => 'wedding', 'date' => $date, 'start_time' => '10:00', 'end_time' => '13:00']);
        foreach (['day', 'week', 'month'] as $view) {
            $this->actingAs($m)->get(route('bq.calendar', ['view' => $view, 'date' => $date]))->assertOk()->assertSee('Calendar Probe Wedding')->assertSee('Create Event')->assertSee('Daily');
        }
        // the kind filter hides it, the matching kind keeps it
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'week', 'date' => $date, 'f' => 1, 'kind' => ['corporate']]))->assertOk()->assertDontSee('Calendar Probe Wedding');
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'week', 'date' => $date, 'f' => 1, 'kind' => ['wedding']]))->assertOk()->assertSee('Calendar Probe Wedding');
        // status filter
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'week', 'date' => $date, 'f' => 1, 'status' => ['completed']]))->assertOk()->assertDontSee('Calendar Probe Wedding');
        // bad input falls back instead of failing
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'nonsense', 'date' => 'not-a-date']))->assertOk();
        // reservations can be switched off (the form sends f=1 and leaves the box out)
        $day = $this->day();
        app(BookingService::class)->create($m, $this->res($site, ['venue_id' => $v->id, 'guest_name' => 'Zebra Party', 'date' => $day]));
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'month', 'date' => $day]))->assertSee('Zebra Party');
        $this->actingAs($m)->get(route('bq.calendar', ['view' => 'month', 'date' => $day, 'f' => 1]))->assertDontSee('Zebra Party');
        // a viewer without bookings access is refused; a site-scoped user sees nothing of other sites
        $this->actingAs($this->user('viewer'))->get(route('bq.calendar'))->assertStatus(403);
    }

    public function test_the_screens_render_and_are_guarded(): void
    {
        [$site] = $this->site('AAA');
        $v = $this->venue($site);
        $m = $this->user('manager');
        $e = $this->quoted($site, $v);
        $r = app(BookingService::class)->create($m, $this->res($site, ['venue_id' => $v->id]));
        foreach (['bq.calendar', 'bq.reservations', 'bq.events', 'bq.event.new', 'bq.setup'] as $name) {
            $this->actingAs($m)->get(route($name))->assertOk();
        }
        $this->actingAs($m)->get(route('bq.calendar', ['month' => 'garbage']))->assertOk();
        $this->actingAs($m)->get(route('bq.reservation', $r))->assertOk()->assertSee($r->number);
        $this->actingAs($m)->get(route('bq.event', $e))->assertOk()->assertSee('Buffet')->assertSee('Issue a new quotation');
        $this->actingAs($m)->get(route('bq.event.edit', $e))->assertOk();
        $this->assertStringContainsString('text/csv', $this->actingAs($m)->get(route('bq.events', ['csv' => 1]))->assertOk()->headers->get('Content-Type'));
        $this->actingAs($m)->get(route('bq.reservations', ['csv' => 1]))->assertOk();
        $this->actingAs($this->user('viewer'))->get(route('bq.calendar'))->assertStatus(403);
        $this->actingAs($this->user('viewer'))->get(route('bq.event', $e))->assertStatus(403);
        $scoped = $this->user('manager', ['all_sites' => false]);
        $this->actingAs($scoped)->get(route('bq.event', $e))->assertStatus(403);
        $this->actingAs($scoped)->get(route('bq.reservation', $r))->assertStatus(403);
        $this->actingAs($scoped)->get(route('bq.events'))->assertOk()->assertDontSee($e->number);
        // a rule failure comes back on the form
        $this->actingAs($m)->from(route('bq.reservations'))->post(route('bq.reservation.store'), ['site_id' => $site->id, 'guest_name' => '', 'party_size' => 2, 'date' => $this->day(), 'time' => '19:00'])->assertRedirect(route('bq.reservations'))->assertSessionHasErrors('form');
        $this->actingAs($m)->post(route('bq.event.quote', $e))->assertRedirect();
        $this->actingAs($this->user('accountant'))->post(route('bq.event.quote', $e))->assertSessionHasErrors('form');               // the service refuses
        $acc = $this->user('accountant');
        $bank = $this->bank();
        $this->actingAs($acc)->post(route('bq.event.receive', $e), ['kind' => 'deposit', 'amount' => '1740', 'financial_account_id' => $bank->id, 'reference' => 'DEP', 'key' => 'ui-key-1'])->assertSessionHas('ok');
        $this->actingAs($m)->post(route('bq.event.confirm', $e))->assertSessionHas('ok');
        $this->started($e);
        $this->actingAs($m)->post(route('bq.event.complete', $e), ['guests_final' => 100])->assertSessionHas('ok');
        $this->actingAs($acc)->post(route('bq.event.receive', $e), ['kind' => 'payment', 'amount' => '4060', 'financial_account_id' => $bank->id, 'reference' => 'PAY'])->assertSessionHas('ok');
        $this->actingAs($acc)->post(route('bq.event.invoice', $e))->assertSessionHas('ok');
        $this->actingAs($acc)->get(route('bq.invoice', $e))->assertOk()->assertSee('EIN-AAA-000001');
        $this->actingAs($m)->get(route('bq.event', $e))->assertOk()->assertSee('Invoice EIN-AAA-000001');
    }
}
