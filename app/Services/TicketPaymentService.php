<?php

namespace App\Services;

use App\Mail\ReservationMail;
use App\Models\Event;
use App\Models\MpesaTransaction;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Buying entrance tickets on the public page. An order starts unpaid ("pending") and holds its tickets for a few minutes, so two buyers cannot
 * take the last ticket. The buyer pays with M-Pesa (an STK push to their phone, through the same M-Pesa setup the tills use) or by card (Pesapal's
 * payment page). When the money is confirmed the tickets become valid, the money is recorded in the event's online account and the buyer is emailed
 * a link to their tickets. If the hold ran out first, the tickets are given back if any are left; otherwise the order is marked late_paid so a person refunds it.
 */
class TicketPaymentService
{
    public const HOLD_MINUTES = ['mpesa' => 10, 'pesapal' => 30];

    public function __construct(private readonly TicketingService $tickets, private readonly MpesaService $mpesa, private readonly PesapalService $pesapal) {}

    /** @return array<string, string> the ways this site can take money online right now */
    public function methods(): array
    {
        return array_filter(['mpesa' => $this->mpesa->stkReady() ? 'M-Pesa' : null, 'card' => $this->pesapal->ready() ? 'Card' : null]);
    }

    /** An event can be bought online while it is switched on, not over and quoted or confirmed. */
    public function open(Event $e): bool
    {
        return $e->is_ticketed && $e->online_sales && $e->online_account_id && in_array($e->status, ['quoted', 'confirmed'], true) && $e->ends_at->gt(now());
    }

    /**
     * Place an order and start its payment.
     *
     * @param  array<string, mixed>  $in  qty[type id => count], buyer_name, email, phone, method (mpesa|card), key, redeem_points (a signed-in member only)
     * @return array{order: TicketOrder, next: string, url: ?string}  next: paid (free order) | wait (M-Pesa prompt sent) | redirect (go to url)
     */
    public function place(Site $site, Event $e, array $in, callable $statusUrl, ?\App\Models\Customer $member = null): array
    {
        if ($e->site_id !== $site->id || ! $this->open($e)) {
            throw new ApiError('Tickets for this event are not on sale online.', 'BAD_STATE', 409);
        }
        $key = ($k = trim((string) ($in['key'] ?? ''))) !== '' ? 'on-'.mb_substr($k, 0, 58) : null;
        if ($key && ($same = TicketOrder::where('request_key', $key)->first())) {
            return ['order' => $same, 'next' => $same->status === 'paid' ? 'paid' : 'wait', 'url' => null];
        }
        $qty = collect((array) ($in['qty'] ?? []))->map(fn ($n) => is_numeric($n) ? (int) $n : 0)->filter(fn ($n) => $n > 0)->all();
        if (! $qty) {
            BookingService::fail('qty', 'Choose at least one ticket.');
        }
        $name = trim((string) ($in['buyer_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            BookingService::fail('buyer_name', 'Enter your name.');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
            BookingService::fail('email', 'Enter an email address: your tickets are sent there.');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && ! preg_match('/^[0-9+() \-]{5,40}$/', $phone)) {
            BookingService::fail('phone', 'Enter a phone number.');
        }
        $method = (string) ($in['method'] ?? '');
        // whoever owns the phone number earns the points; spending points needs the member to have signed in
        $guest = $member ?? $this->guestByPhone($phone);
        $order = DB::transaction(function () use ($site, $e, $qty, $name, $email, $phone, &$method, $key, $member, $guest, $in) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            $this->tickets->releaseExpired($e->id);
            $types = TicketType::where('event_id', $e->id)->whereIn('id', array_keys($qty))->lockForUpdate()->get()->keyBy('id');
            $total = 0;
            foreach ($qty as $id => $n) {
                $t = $types->get($id) ?? BookingService::fail('qty', 'One of those tickets is not for this event.');
                if (! $t->is_active || ($t->sales_start && $t->sales_start->gt(now())) || ($t->sales_end && $t->sales_end->lt(now()))) {
                    BookingService::fail('qty', $t->name.' is not on sale right now.');
                }
                if ($n > $t->per_order_max) {
                    BookingService::fail('qty', 'At most '.$t->per_order_max.' '.$t->name.' tickets per order.');
                }
                $left = $t->capacity - $this->tickets->sold($t);
                if ($n > $left) {
                    throw new ApiError($left > 0 ? "Only $left {$t->name} ticket(s) left." : "{$t->name} is sold out.", 'SOLD_OUT', 409);
                }
                $total += $n * $t->price_cents;
            }
            $room = $this->tickets->eventLeft($e);
            if ($room !== null && array_sum($qty) > $room) {
                throw new ApiError($room > 0 ? "Only $room ticket(s) left for the whole event." : 'The event is sold out.', 'SOLD_OUT', 409);
            }
            $points = 0;
            $discount = 0;
            $want = (int) ($in['redeem_points'] ?? 0);
            if ($want > 0 && $total > 0) {
                $member !== null || BookingService::fail('redeem_points', 'Sign in to use your points.');
                $acct = \App\Models\LoyaltyAccount::where('customer_id', $member->id)->where('status', 'active')->first() ?? BookingService::fail('redeem_points', 'You have no active rewards account.');
                $loy = app(\App\Services\LoyaltyService::class);
                $rule = $loy->ruleOn(now()->toDateString());
                $per = (int) ($rule?->redeem_value_cents ?? 0);
                $max = $per > 0 ? min($loy->balance($acct), intdiv($total, $per)) : 0;
                ($per > 0 && $want <= $max && $want >= (int) ($rule->min_redeem_points ?? 0)) || BookingService::fail('redeem_points', $max > 0 ? 'You can use up to '.$max.' points on this order.' : 'You cannot use points on this order.');
                $points = $want;
                $discount = $points * $per;
                $total -= $discount;
            }
            if ($total > 0) {
                if (! array_key_exists($method, $this->methods())) {
                    BookingService::fail('method', 'Choose how to pay.');
                }
                if ($method === 'mpesa' && MpesaService::msisdn($phone) === null) {
                    BookingService::fail('phone', 'Enter your Safaricom number such as 0712 345 678: the payment request goes to that phone.');
                }
            } else {
                $method = 'free';
            }
            $o = TicketOrder::create(['number' => 'TKO-PENDING-'.bin2hex(random_bytes(4)), 'event_id' => $e->id, 'site_id' => $e->site_id, 'buyer_name' => $name, 'phone' => $phone ?: null, 'email' => $email,
                'total_cents' => $total, 'customer_id' => $guest?->id, 'points_redeemed' => $points, 'discount_cents' => $discount, 'method' => $method === 'card' ? 'card' : $method, 'status' => 'pending', 'channel' => 'online', 'public_token' => bin2hex(random_bytes(20)), 'request_key' => $key,
                'provider' => $total === 0 ? null : ($method === 'card' ? 'pesapal' : 'mpesa'), 'expires_at' => now()->addMinutes(self::HOLD_MINUTES[$method === 'card' ? 'pesapal' : 'mpesa'])]);
            $o->update(['number' => 'TKO-'.str_pad((string) $o->id, 6, '0', STR_PAD_LEFT)]);
            if ($points > 0) {   // the points are spent now, so they cannot pay for a second order; they come back if this order is not paid
                app(\App\Services\LoyaltyService::class)->redeem($acct, $points, $o->number, 'tk-'.$o->number, $site);
            }
            foreach ($qty as $id => $n) {
                for ($i = 0; $i < $n; $i++) {
                    Ticket::create(['code' => $this->tickets->newCode(), 'ticket_order_id' => $o->id, 'event_id' => $e->id, 'ticket_type_id' => $id, 'holder_name' => $name, 'price_cents' => $types[$id]->price_cents, 'status' => 'hold']);
                }
            }

            return $o;
        });

        if ($order->total_cents === 0) {
            $this->settle($order, 'free', $order->number, 0);

            return ['order' => $order->refresh(), 'next' => 'paid', 'url' => null];
        }
        try {
            if ($method === 'mpesa') {
                $r = $this->mpesa->stkPush($phone, $order->total_cents, $order->number, 'Tickets '.$order->number);
                $order->update(['provider_ref' => $r['checkout_request_id']]);

                return ['order' => $order, 'next' => 'wait', 'url' => null];
            }
            $r = $this->pesapal->submit(['reference' => $order->number, 'amount_cents' => $order->total_cents, 'currency' => $site->currency ?: 'KES', 'description' => mb_substr('Tickets: '.$e->name, 0, 100),
                'callback_url' => $statusUrl($order), 'name' => $name, 'email' => $email, 'phone' => $phone ?: null]);
            $order->update(['provider_ref' => $r['tracking_id']]);

            return ['order' => $order, 'next' => 'redirect', 'url' => $r['redirect_url']];
        } catch (ApiError $e2) {
            $this->fail($order, $e2->getMessage());
            throw $e2;
        }
    }

    /** The buyer did not get as far as paying: give the tickets back. */
    /** The points an unpaid order had set aside go back to the member, once. */
    public function returnPoints(TicketOrder $o, string $reason): void
    {
        if ((int) $o->points_redeemed < 1) {
            return;
        }
        try {
            app(\App\Services\LoyaltyService::class)->reverseRedeemByKey(Site::findOrFail($o->site_id), 'tk-'.$o->number, $reason);
        } catch (\Throwable $e) {
            // already given back, or the account is gone
        }
    }

    /** The rewards member who owns this phone number, so tickets bought with it earn points; null when nobody does. */
    private function guestByPhone(string $phone): ?\App\Models\Customer
    {
        if (trim($phone) === '') {
            return null;
        }
        try {
            $c = app(\App\Services\CustomerService::class)->findByPhone($phone);

            return $c && \App\Models\LoyaltyAccount::where('customer_id', $c->id)->where('status', 'active')->exists() ? $c : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function fail(TicketOrder $o, string $why): void
    {
        DB::transaction(function () use ($o, $why) {
            $o = TicketOrder::lockForUpdate()->findOrFail($o->id);
            if ($o->status !== 'pending') {
                return;
            }
            Ticket::where('ticket_order_id', $o->id)->where('status', 'hold')->update(['status' => 'void']);
            $o->update(['status' => 'failed', 'failure' => mb_substr($why, 0, 200)]);
            $this->returnPoints($o, 'Tickets not paid');
        });
    }

    /**
     * Money for an order is confirmed. Once only: asking again changes nothing.
     */
    public function settle(TicketOrder $order, string $provider, string $reference, int $paidCents): TicketOrder
    {
        $again = false;
        $settled = DB::transaction(function () use ($order, $reference, $paidCents, $provider, &$again) {
            $o = TicketOrder::lockForUpdate()->findOrFail($order->id);
            if (in_array($o->status, ['paid', 'late_paid', 'refunded'], true)) {
                $again = true;

                return $o;
            }
            if ($provider !== 'free' && $paidCents < $o->total_cents) {
                $o->update(['failure' => 'Paid '.number_format($paidCents / 100, 2).' of '.number_format($o->total_cents / 100, 2).': check with the buyer.']);

                return $o;
            }
            $e = Event::lockForUpdate()->findOrFail($o->event_id);
            $status = 'paid';
            if ($o->status !== 'pending') {                               // the hold ran out (or the attempt was marked failed) before the money arrived
                if ($this->revive($o, $e)) {
                    $o->failure = null;
                } else {
                    $status = 'late_paid';
                }
            } else {
                Ticket::where('ticket_order_id', $o->id)->where('status', 'hold')->update(['status' => 'valid']);
            }
            $entryId = null;
            if ($o->total_cents > 0 && $e->online_account_id) {
                $fa = app(FinanceService::class)->lockForSystem((int) $e->online_account_id);
                $entryId = app(FinanceService::class)->postEntry($fa, $o->total_cents, 'ticket_sale', null, ['ref_type' => 'ticket_order', 'ref_id' => $o->id, 'reference' => $reference ?: $o->number, 'reason' => "Online tickets for {$e->number}"])->id;
            }
            $o->update(['status' => $status, 'paid_at' => now(), 'reference' => mb_substr($reference, 0, 80) ?: null, 'financial_account_id' => $e->online_account_id, 'account_entry_id' => $entryId,
                'failure' => $status === 'late_paid' ? 'Paid after the hold ran out and the tickets are gone: refund the buyer.' : null]);
            Audit::record('tickets.online_paid', 'ticket_order', $o->id, null, ['total_cents' => $o->total_cents, 'provider' => $provider, 'status' => $status], null, $o->site_id);

            return $o;
        });
        if (! $again && $settled->status === 'paid') {
            $settled->email && $this->email($settled);
            app(TicketDelivery::class)->send($settled);
        }

        return $settled;
    }

    /** Take the tickets back after a late payment, if the event still has room. */
    private function revive(TicketOrder $o, Event $e): bool
    {
        $need = Ticket::where('ticket_order_id', $o->id)->where('status', 'void')->get()->groupBy('ticket_type_id');
        foreach ($need as $typeId => $rows) {
            $t = TicketType::lockForUpdate()->find($typeId);
            if (! $t || $rows->count() > $t->capacity - $this->tickets->sold($t) || $e->status === 'cancelled') {
                return false;
            }
        }
        Ticket::where('ticket_order_id', $o->id)->where('status', 'void')->update(['status' => 'valid']);

        return true;
    }

    private function email(TicketOrder $o): void
    {
        try {
            $e = Event::find($o->event_id);
            $site = Site::find($o->site_id);
            $url = route('tk.order', [$site->code, $o->public_token]);
            Mail::to($o->email)->send(new ReservationMail('Your tickets: '.$e->name, "Thank you, {$o->buyer_name}. Your payment for {$o->number} is confirmed.\n\nYour tickets (with QR codes to show at the entrance):\n$url\n\nKeep this link: anyone with it can use your tickets.", $site->name));
        } catch (Throwable $x) {
            report($x);   // the buyer can still open the page they were sent to
        }
    }

    // ------------------------------------------------------------ results from the payment providers

    /** An M-Pesa STK result was recorded: settle or fail the order it belongs to. */
    public function onStk(?MpesaTransaction $t): void
    {
        if (! $t || ! $t->checkout_request_id) {
            return;
        }
        $o = TicketOrder::where('provider', 'mpesa')->where('provider_ref', $t->checkout_request_id)->first();
        if (! $o) {
            return;
        }
        if ($t->status === 'failed') {
            $this->fail($o, $t->failure ?: 'The M-Pesa payment was not completed.');

            return;
        }
        $o = $this->settle($o, 'mpesa', (string) $t->trans_id, (int) $t->amount_cents);
        if (in_array($o->status, ['paid', 'late_paid'], true) && $t->trans_id) {
            try {
                $this->mpesa->claim(Site::findOrFail($o->site_id), $t->trans_id, $o->number);   // so the M-Pesa page shows it as matched
            } catch (Throwable $x) {
                report($x);
            }
        }
    }

    /** Pesapal's notification or the buyer's return: read the real result from Pesapal and act on it. */
    public function checkCard(TicketOrder $o): TicketOrder
    {
        if ($o->provider !== 'pesapal' || ! $o->provider_ref || ! in_array($o->status, ['pending', 'expired', 'failed'], true)) {
            return $o;
        }
        $st = $this->pesapal->status($o->provider_ref);
        if (! $st || ($st['merchant_reference'] !== '' && $st['merchant_reference'] !== $o->number)) {
            return $o;
        }
        if ($st['state'] === 'paid') {
            if ($st['currency'] !== strtoupper((string) (Site::whereKey($o->site_id)->value('currency') ?: 'KES'))) {
                $o->update(['failure' => 'Paid in '.$st['currency'].': check with the buyer.']);

                return $o;
            }

            return $this->settle($o, 'pesapal', $st['reference'], $st['amount_cents']);
        }
        if ($st['state'] === 'failed') {
            $this->fail($o, 'The card payment did not go through.');
        }

        return $o->refresh();
    }

    /** For the status page while an order waits: M-Pesa callbacks can be lost, so after a short wait Safaricom is asked once in a while. */
    public function refresh(TicketOrder $o): TicketOrder
    {
        $this->tickets->releaseExpired($o->event_id);
        $o->refresh();
        if ($o->status !== 'pending') {
            return $o;
        }
        if ($o->provider === 'pesapal') {
            return Cache::add('tk.check.'.$o->id, 1, 5) ? $this->checkCard($o) : $o;
        }
        if ($o->provider === 'mpesa' && $o->provider_ref && $o->created_at->lt(now()->subSeconds(25)) && Cache::add('tk.query.'.$o->id, 1, 15)) {
            $q = $this->mpesa->stkQuery($o->provider_ref);
            if ($q && ! $q['ok']) {
                $this->fail($o, $q['message']);
            } elseif ($q && $q['ok']) {
                $this->settle($o, 'mpesa', 'STK '.$o->provider_ref, $o->total_cents);   // Safaricom says it was paid but the receipt only comes with the callback
            }
        }

        return $o->refresh();
    }
}
