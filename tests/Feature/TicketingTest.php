<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\Customer;
use App\Models\Event;
use App\Models\FinancialAccount;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\FinanceService;
use App\Services\PostingService;
use App\Services\TicketingService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Entrance tickets: types, counter sales, the money, the gate and refunds. */
class TicketingTest extends TestCase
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

    /** @return array{0: \App\Models\User, 1: Event, 2: FinancialAccount, 3: TicketingService} */
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $b = app(BookingService::class);
        $v = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Garden', 'kind' => 'outdoor', 'seated_capacity' => 300, 'standing_capacity' => 500]);
        $c = app(CustomerService::class)->save($m, null, ['type' => 'person', 'display_name' => 'Host']);
        $ev = app(EventService::class);
        $e = $ev->create($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => 'Jazz Night', 'kind' => 'other', 'date' => now()->addDays(3)->format('Y-m-d'), 'start_time' => '19:00', 'end_time' => '23:00', 'guests_expected' => 200]);
        $ev->addLine($m, $e, ['kind' => 'service', 'description' => 'Hire', 'unit_price' => '1000']);
        $ev->issueQuote($m, $e);
        $acct = app(FinanceService::class)->saveAccount($this->user('accountant'), null, ['site_id' => $site->id, 'name' => 'Door cash', 'kind' => 'cash', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);

        return [$m, $e->refresh(), $acct, app(TicketingService::class)];
    }

    public function test_types_need_ticketing_on_and_cannot_change_price_after_a_sale(): void
    {
        [$m, $e, $acct, $t] = $this->world();
        $this->assertSame('BAD_STATE', $this->code(fn () => $t->saveType($m, $e, null, ['name' => 'General', 'price' => '500', 'capacity' => 100])));
        $t->enable($m, $e, true);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $t->enable($this->user('viewer'), $e, false)));
        $g = $t->saveType($m, $e->refresh(), null, ['name' => 'General', 'price' => '500', 'capacity' => '100', 'per_order_max' => '4']);
        $this->assertSame(50000, $g->price_cents);
        $this->assertSame('INVALID', $this->code(fn () => $t->saveType($m, $e, null, ['name' => 'General', 'price' => '10', 'capacity' => 5])));      // duplicate name
        $this->assertSame('INVALID', $this->code(fn () => $t->saveType($m, $e, null, ['name' => 'Bad', 'price' => '10', 'capacity' => 0])));

        $t->sell($m, $e, ['qty' => [$g->id => 2], 'method' => 'cash', 'financial_account_id' => $acct->id]);
        $this->assertSame('INVALID', $this->code(fn () => $t->saveType($m, $e, $g, ['name' => 'General', 'price' => '600', 'capacity' => 100])));       // price is locked once sold
        $this->assertSame('INVALID', $this->code(fn () => $t->saveType($m, $e, $g, ['name' => 'General', 'price' => '500', 'capacity' => 1])));         // below what is sold
        $this->assertSame('BAD_STATE', $this->code(fn () => $t->enable($m, $e, false)));
    }

    public function test_a_sale_takes_the_money_once_and_enforces_capacity_limits_and_windows(): void
    {
        [$m, $e, $acct, $t] = $this->world();
        $t->enable($m, $e, true);
        $g = $t->saveType($m, $e->refresh(), null, ['name' => 'General', 'price' => '500', 'capacity' => '3', 'per_order_max' => '2']);
        $vip = $t->saveType($m, $e, null, ['name' => 'VIP', 'price' => '1500', 'capacity' => '10']);
        $free = $t->saveType($m, $e, null, ['name' => 'Press', 'price' => '0', 'capacity' => '5']);

        $o = $t->sell($m, $e, ['buyer_name' => 'Amina', 'qty' => [$g->id => 2, $vip->id => 1], 'method' => 'mpesa', 'reference' => 'QWE123', 'financial_account_id' => $acct->id], 'key-1');
        $this->assertSame(250000, $o->total_cents);
        $this->assertSame(3, Ticket::where('ticket_order_id', $o->id)->count());
        $this->assertSame(10, strlen(Ticket::first()->code));
        $entry = AccountEntry::findOrFail($o->account_entry_id);
        $this->assertSame(250000, (int) $entry->amount_cents);
        $this->assertSame('ticket_sale', $entry->type);
        $again = $t->sell($m, $e, ['qty' => [$g->id => 2], 'method' => 'cash', 'financial_account_id' => $acct->id], 'key-1');                  // a repeat of the same key
        $this->assertSame($o->id, $again->id);
        $this->assertSame(1, TicketOrder::count());

        $this->assertSame('SOLD_OUT', $this->code(fn () => $t->sell($m, $e, ['qty' => [$g->id => 2], 'method' => 'cash', 'financial_account_id' => $acct->id])));   // only 1 General left
        $this->assertSame('INVALID', $this->code(fn () => $t->sell($m, $e, ['qty' => [$g->id => 3], 'method' => 'cash', 'financial_account_id' => $acct->id])));   // more than per order
        $this->assertSame('INVALID', $this->code(fn () => $t->sell($m, $e, ['qty' => [$vip->id => 1], 'method' => 'mpesa', 'financial_account_id' => $acct->id])));  // M-Pesa needs a reference
        $this->assertSame('INVALID', $this->code(fn () => $t->sell($m, $e, ['qty' => [], 'method' => 'cash'])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $t->sell($this->user('viewer'), $e, ['qty' => [$vip->id => 1], 'method' => 'cash', 'financial_account_id' => $acct->id])));

        $f = $t->sell($m, $e, ['qty' => [$free->id => 2]]);                                                                                          // free: no money, no account
        $this->assertSame(0, $f->total_cents);
        $this->assertNull($f->account_entry_id);
        $this->assertSame(1, AccountEntry::where('type', 'ticket_sale')->count());

        $closed = $t->saveType($m, $e, null, ['name' => 'Early bird', 'price' => '100', 'capacity' => 5, 'sales_end' => now()->subDay()->format('Y-m-d\TH:i')]);
        $this->assertSame('INVALID', $this->code(fn () => $t->sell($m, $e, ['qty' => [$closed->id => 1], 'method' => 'cash', 'financial_account_id' => $acct->id])));
        $s = $t->summary($e);
        $this->assertSame(5, $s['sold']);
        $this->assertSame(250000, $s['revenue_cents']);
    }

    public function test_the_gate_admits_once_and_explains_every_other_answer(): void
    {
        [$m, $e, $acct, $t] = $this->world();
        $t->enable($m, $e, true);
        $g = $t->saveType($m, $e->refresh(), null, ['name' => 'General', 'price' => '500', 'capacity' => '50']);
        $o = $t->sell($m, $e, ['buyer_name' => 'Amina', 'qty' => [$g->id => 2], 'method' => 'cash', 'financial_account_id' => $acct->id]);
        [$a, $b] = Ticket::where('ticket_order_id', $o->id)->orderBy('id')->get()->all();

        $this->assertSame('too_early', $t->checkIn($m, $e, $a->code)['result']);                                    // three days ahead
        $this->assertSame('admitted', $t->checkIn($m, $e, ' '.strtolower(substr($a->code, 0, 5)).'-'.substr($a->code, 5), true)['result']);   // typed lower case with a dash
        $again = $t->checkIn($m, $e, $a->code, true);
        $this->assertSame('used', $again['result']);
        $this->assertSame('unknown', $t->checkIn($m, $e, 'ZZZZZZZZZZ', true)['result']);
        $this->assertSame('unknown', $t->checkIn($m, $e, '', true)['result']);

        $other = Event::create(array_merge($e->only(['site_id', 'venue_id', 'customer_id', 'starts_at', 'ends_at', 'guests_expected']), ['number' => 'EVT-X', 'name' => 'Other', 'status' => 'confirmed', 'is_ticketed' => true]));
        $this->assertSame('other_event', $t->checkIn($m, $other, $b->code, true)['result']);

        $this->assertSame('BAD_STATE', $this->code(fn () => $t->refund($this->user('owner'), $o, 'Changed my mind')));              // one was used
        $t->undo($m, $a->refresh());
        $refunded = $t->refund($this->user('owner'), $o->refresh(), 'Changed my mind');
        $this->assertSame('refunded', $refunded->status);
        $this->assertSame('void', $t->checkIn($m, $e, $b->code, true)['result']);
        $this->assertSame(0, $t->summary($e)['sold']);
        $this->assertSame(0, AccountEntry::where('type', 'ticket_sale')->sum('amount_cents'));                      // the sale and its reversal net to nothing
        $this->assertSame('BAD_STATE', $this->code(fn () => $t->refund($this->user('owner'), $o, 'Again')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $t->refund($this->user('viewer'), $o, 'x')));
    }

    public function test_the_screens_render_and_the_gate_answers_json(): void
    {
        [$m, $e, $acct, $t] = $this->world();
        $this->actingAs($m)->get(route('bq.tickets', $e))->assertOk()->assertSee('Turn ticketing on');
        $this->actingAs($m)->post(route('bq.tickets.enable', $e), ['on' => 1])->assertRedirect();
        $this->actingAs($m)->post(route('bq.tickets.type', $e), ['name' => 'General', 'price' => '250', 'capacity' => 40])->assertRedirect();
        $g = \App\Models\TicketType::firstOrFail();
        $this->actingAs($m)->post(route('bq.tickets.sell', $e), ['qty' => [$g->id => 2], 'method' => 'cash', 'financial_account_id' => $acct->id, 'buyer_name' => 'Zed'])->assertRedirect();
        $o = TicketOrder::firstOrFail();
        $this->actingAs($m)->get(route('bq.tickets.print', $o))->assertOk()->assertSee(Ticket::first()->code);
        $this->actingAs($m)->get(route('bq.tickets', $e))->assertOk()->assertSee($o->number);
        $this->actingAs($m)->get(route('bq.gate', $e))->assertOk()->assertSee('Scan or type');
        $this->actingAs($m)->get(route('bq.events'))->assertOk()->assertSee('ticketed');
        $this->actingAs($m)->postJson(route('bq.gate.scan', $e), ['code' => Ticket::first()->code, 'force' => 1])->assertOk()->assertJsonPath('result', 'admitted')->assertJsonPath('admitted', 1);
        $this->actingAs($m)->postJson(route('bq.gate.scan', $e), ['code' => Ticket::first()->code, 'force' => 1])->assertOk()->assertJsonPath('result', 'used');
        $this->assertSame(403, $this->actingAs($this->user('viewer'))->postJson(route('bq.gate.scan', $e), ['code' => 'X'])->status());
        $this->actingAs($m)->post(route('bq.tickets.refund', $o), ['reason' => 'x'])->assertSessionHasErrors();       // one is used
    }

    public function test_a_site_with_no_account_can_make_one_from_the_sell_online_card(): void
    {
        [$m, $e, $acct, $t] = $this->world();
        $t->enable($m, $e, true);
        FinancialAccount::query()->update(['is_active' => false]);
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('bq.tickets', $e))->assertOk()->assertSee('No account yet for this site')->assertSee('ticket sales" account', false);
        $this->actingAs($o)->post(route('bq.tickets.account', $e))->assertRedirect();
        $a = FinancialAccount::where('site_id', $e->site_id)->where('is_active', true)->first();
        $this->assertNotNull($a);
        $this->assertStringContainsString('ticket sales', $a->name);
        $this->actingAs($o)->get(route('bq.tickets', $e))->assertOk()->assertDontSee('No account yet for this site');
        $t->setOnline($o, $e->refresh(), true, $a->id);
        $this->assertTrue((bool) $e->refresh()->online_sales);
    }
}
