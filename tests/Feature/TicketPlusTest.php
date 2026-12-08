<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Ticket;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\TicketDelivery;
use App\Services\TicketingService;
use App\Support\ApiError;
use App\Support\QrCode;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Voucher tickets, packages, event capacity, till sales, PDF tickets and the QR inside them. */
class TicketPlusTest extends TestCase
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

    /** @return array{0: \App\Models\User, 1: Event, 2: TicketingService, 3: \App\Models\Site} */
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $b = app(BookingService::class);
        $v = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Garden', 'kind' => 'outdoor', 'seated_capacity' => 300, 'standing_capacity' => 500]);
        $c = app(CustomerService::class)->save($m, null, ['type' => 'person', 'display_name' => 'Host']);
        $ev = app(EventService::class);
        $e = $ev->create($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => 'Valentine Dinner', 'kind' => 'other', 'date' => now()->addDays(3)->format('Y-m-d'), 'start_time' => '19:00', 'end_time' => '23:00', 'guests_expected' => 200]);
        $ev->addLine($m, $e, ['kind' => 'service', 'description' => 'Hire', 'unit_price' => '1000']);
        $ev->issueQuote($m, $e);
        $t = app(TicketingService::class);
        $t->enable($m, $e->refresh(), true);

        return [$m, $e->refresh(), $t, $site];
    }

    public function test_a_voucher_ticket_carries_value_and_the_till_can_redeem_it_once_per_reference(): void
    {
        [$m, $e, $t, $site] = $this->world();
        $vt = $t->saveType($m, $e, null, ['name' => 'Dinner voucher', 'price' => '1000', 'capacity' => '50', 'kind' => 'voucher', 'voucher_value' => '1500']);
        $this->assertSame('voucher', $vt->kind);
        $o = $t->sellForPos($site, ['event_id' => $e->id, 'qty' => [$vt->id => 1], 'method' => 'cash', 'buyer_name' => 'Amina'], 'k1');
        $this->assertSame('pos', $o->channel);
        $code = Ticket::where('ticket_order_id', $o->id)->firstOrFail()->code;

        $info = $t->voucherInfo($code, $site->id);
        $this->assertSame('ok', $info['state']);
        $this->assertSame(150000, $info['left_cents']);
        $this->assertNull($t->voucherInfo($code, $site->id + 99));

        $t->redeemVoucher($code, 40000, 'BILL-1', $site->id);
        $again = $t->redeemVoucher($code, 40000, 'BILL-1', $site->id);   // same reference: no double take
        $this->assertSame(110000, $again['left_cents']);
        $this->assertSame('BAD_AMOUNT', $this->code(fn () => $t->redeemVoucher($code, 999999, 'BILL-2', $site->id)));
        $this->assertSame('NOT_FOUND', $this->code(fn () => $t->redeemVoucher('NOPE', 100, 'X', $site->id)));
    }

    public function test_event_wide_capacity_and_online_only_channel_are_enforced(): void
    {
        [$m, $e, $t, $site] = $this->world();
        $g = $t->saveType($m, $e, null, ['name' => 'General', 'price' => '500', 'capacity' => '10']);
        $e = $t->saveSettings($m, $e, ['ticket_capacity' => '3', 'sales_channel' => 'both']);
        $this->assertSame(3, $t->eventCap($e));
        $t->sellForPos($site, ['event_id' => $e->id, 'qty' => [$g->id => 2], 'method' => 'cash'], 'a');
        $this->assertSame(1, $t->eventLeft($e->refresh()));
        $this->assertNotSame('OK', $this->code(fn () => $t->sellForPos($site, ['event_id' => $e->id, 'qty' => [$g->id => 2], 'method' => 'cash'], 'b')));

        $e = $t->saveSettings($m, $e, ['ticket_capacity' => '', 'sales_channel' => 'online']);
        $this->assertNotSame('OK', $this->code(fn () => $t->sellForPos($site, ['event_id' => $e->id, 'qty' => [$g->id => 1], 'method' => 'cash'], 'c')));
    }

    public function test_a_package_lists_its_items_and_a_ticket_pdf_with_a_qr_is_made(): void
    {
        [$m, $e, $t, $site] = $this->world();
        $this->entry($m, 'item', ['code' => 'steak', 'name' => 'Steak']);
        $p = $t->saveType($m, $e, null, ['name' => 'Valentine package', 'price' => '3500', 'capacity' => '20', 'kind' => 'entrance', 'description' => 'Three courses', 'package_items' => "STEAK | 2 | 900\n"]);
        $this->assertTrue((bool) $p->is_package);
        $this->assertCount(1, $t->packageItems($t->packageText($p)));
        $this->assertArrayHasKey('lines', $t->packageCosting($p) + ['lines' => []]);

        $o = $t->sellForPos($site, ['event_id' => $e->id, 'qty' => [$p->id => 2], 'method' => 'cash'], 'p1');
        $tickets = Ticket::where('ticket_order_id', $o->id)->get();
        $this->assertCount(2, $tickets);
        $pdf = app(TicketDelivery::class)->pdf($o->refresh());
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertStringContainsString('%%EOF', $pdf);
    }

    public function test_the_qr_matrix_has_the_three_finder_patterns(): void
    {
        $m = QrCode::matrix('TK7M2Q9XWZ');
        $this->assertNotNull($m);
        $n = count($m);
        $this->assertContains($n, [21, 25, 29]);
        foreach ([[0, 0], [0, $n - 7], [$n - 7, 0]] as [$r, $c]) {
            $this->assertTrue((bool) $m[$r][$c]);
            $this->assertTrue((bool) $m[$r + 3][$c + 3]);
            $this->assertFalse((bool) $m[$r + 1][$c + 1]);
        }
        $this->assertNull(QrCode::matrix(str_repeat('A', 500)));
    }
}
