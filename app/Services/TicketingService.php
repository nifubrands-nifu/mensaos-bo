<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Entrance tickets for an event, sold at the counter and checked at the gate.
 *
 * A ticket type has a price, a capacity and an optional sales window (in the site's time). An order buys one or more tickets, takes the money
 * into a financial account as one entry (cash, M-Pesa, card or bank; free tickets take none) and gives each ticket a code that the QR carries.
 * At the gate a code admits once: a second scan says when it was used. Refunding an order voids its tickets and reverses the entry, but only
 * while none of them has been used. Selling needs bookings.manage; refunds need bookings.finance.
 */
class TicketingService
{
    public const METHODS = ['cash' => 'Cash', 'mpesa' => 'M-Pesa', 'card' => 'Card', 'bank' => 'Bank transfer'];

    /** no 0/O/1/I/L, so a code read aloud or typed by hand is not mistaken */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';

    private function fail(string $field, string $msg): never
    {
        BookingService::fail($field, $msg);
    }

    private function eventFor(User $by, Event|int $e, string $perm = 'bookings.manage'): Event
    {
        BookingService::need($by, $perm);
        $e = $e instanceof Event ? $e : Event::findOrFail($e);
        BookingService::scope($by, $e->site_id);

        return $e;
    }

    public function enable(User $by, Event $e, bool $on): Event
    {
        $e = $this->eventFor($by, $e);
        if (in_array($e->status, ['cancelled', 'invoiced'], true)) {
            throw new ApiError('A '.$e->status.' event cannot sell tickets.', 'BAD_STATE', 409);
        }
        if (! $on && Ticket::where('event_id', $e->id)->where('status', '!=', 'void')->exists()) {
            throw new ApiError('Tickets have been sold. Refund them before switching ticketing off.', 'BAD_STATE', 409);
        }
        $e->update(['is_ticketed' => $on]);
        Audit::record($on ? 'tickets.enable' : 'tickets.disable', 'event', $e->id, null, null, null, $e->site_id);

        return $e;
    }

    private function localTime(Event $e, mixed $v, string $field): ?Carbon
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        $tz = Site::whereKey($e->site_id)->value('timezone') ?: config('app.timezone');
        try {
            return Carbon::parse($v, $tz)->utc();
        } catch (\Throwable) {
            $this->fail($field, 'Enter a date and time.');
        }
    }

    public function saveType(User $by, Event $e, ?TicketType $t, array $in): TicketType
    {
        $e = $this->eventFor($by, $e);
        if (! $e->is_ticketed) {
            throw new ApiError('Switch ticketing on for this event first.', 'BAD_STATE', 409);
        }
        if ($t && $t->event_id !== $e->id) {
            throw new ApiError('That ticket type belongs to another event.', 'NOT_FOUND', 404);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name such as General or VIP.');
        }
        if (TicketType::where('event_id', $e->id)->where('name', $name)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->exists()) {
            $this->fail('name', 'This event already has a ticket called '.$name.'.');
        }
        $price = ($in['price'] ?? '') === '' ? 0 : BookingService::cents($in['price'], 'price', true);
        $cap = $in['capacity'] ?? null;
        if (! is_numeric($cap) || (int) $cap < 1 || (int) $cap > 100000) {
            $this->fail('capacity', 'Capacity is 1 to 100000.');
        }
        if ($t && (int) $cap < $this->sold($t)) {
            $this->fail('capacity', $this->sold($t).' are already sold, so the capacity cannot be lower.');
        }
        $max = ($in['per_order_max'] ?? '') === '' ? 10 : $in['per_order_max'];
        if (! is_numeric($max) || (int) $max < 1 || (int) $max > 100) {
            $this->fail('per_order_max', 'Tickets per order is 1 to 100.');
        }
        $from = $this->localTime($e, $in['sales_start'] ?? '', 'sales_start');
        $to = $this->localTime($e, $in['sales_end'] ?? '', 'sales_end');
        if ($from && $to && $to->lte($from)) {
            $this->fail('sales_end', 'Sales must end after they start.');
        }
        $kind = (string) ($in['kind'] ?? $t?->kind ?? 'entrance');
        if (! in_array($kind, ['entrance', 'voucher'], true)) {
            $this->fail('kind', 'Choose entrance fee or redeemable voucher.');
        }
        $voucher = 0;
        if ($kind === 'voucher') {
            if ($price < 1) {
                $this->fail('price', 'A voucher ticket needs a price.');
            }
            $voucher = ($in['voucher_value'] ?? '') === '' ? (array_key_exists('voucher_value', $in) || ! $t || $t->kind !== 'voucher' ? $price : (int) $t->voucher_cents) : BookingService::cents($in['voucher_value'], 'voucher_value', true);
            if ($voucher < 1 || $voucher > $price * 5) {
                $this->fail('voucher_value', 'The voucher value is more than zero and at most five times the price.');
            }
        }
        $items = array_key_exists('package_items', $in) && $in['package_items'] !== null ? $this->packageItems((string) $in['package_items']) : null;
        $overall = $this->capacityRoom($e, $t, (int) $cap);
        if ($overall !== null) {
            $this->fail('capacity', $overall);
        }
        $data = ['name' => $name, 'price_cents' => $price, 'capacity' => (int) $cap, 'per_order_max' => (int) $max, 'sales_start' => $from, 'sales_end' => $to,
            'kind' => $kind, 'voucher_cents' => $voucher, 'is_package' => $items !== null ? $items !== [] : (bool) ($t?->is_package), 'description' => array_key_exists('description', $in) ? (mb_substr(trim((string) $in['description']), 0, 255) ?: null) : $t?->description,
            'is_active' => ! array_key_exists('is_active', $in) || ! empty($in['is_active'])];
        if ($t && $price !== (int) $t->price_cents && $this->sold($t) > 0) {
            $this->fail('price', 'Tickets of this type are already sold. Add a new ticket type for the new price.');
        }
        $saved = $t ? tap($t)->update($data) : TicketType::create($data + ['event_id' => $e->id]);
        if ($items !== null) {
            \App\Models\TicketPackageItem::where('ticket_type_id', $saved->id)->delete();
            foreach ($items as $i => $row) {
                \App\Models\TicketPackageItem::create($row + ['ticket_type_id' => $saved->id, 'sort' => $i]);
            }
        }
        Audit::record($t ? 'tickets.type_update' : 'tickets.type_create', 'ticket_type', $saved->id, null, ['price_cents' => $price, 'capacity' => (int) $cap], null, $e->site_id);

        return $saved;
    }

    /**
     * The menu of a package, one line per row: "SKU | quantity | special price" (the price per portion, tax included; blank = the menu price).
     * Unknown menu items are refused so a package never promises something that cannot be costed or served.
     *
     * @return list<array{sku: string, name: string, size: ?string, qty: int, special_price_cents: int}>
     */
    public function packageItems(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $sku = strtoupper($parts[0] ?? '');
            $item = $sku === '' ? null : \App\Models\ConfigEntry::where('entity', 'item')->whereRaw('upper(code) = ?', [$sku])->where('is_active', true)->first();
            if (! $item) {
                $this->fail('package_items', 'Line '.($n + 1).': "'.$parts[0].'" is not an active menu item code.');
            }
            $qty = (int) ($parts[1] ?? 1);
            if ($qty < 1 || $qty > 50) {
                $this->fail('package_items', 'Line '.($n + 1).': the quantity is 1 to 50.');
            }
            $price = ($parts[2] ?? '') === '' ? 0 : BookingService::cents($parts[2], 'package_items', true);
            $out[] = ['sku' => $item->code, 'name' => mb_substr($item->name, 0, 120), 'size' => null, 'qty' => $qty, 'special_price_cents' => $price];
        }
        if (count($out) > 30) {
            $this->fail('package_items', 'A package has at most 30 lines.');
        }

        return $out;
    }

    /** The package as text again, for the edit box. */
    public function packageText(TicketType $t): string
    {
        return \App\Models\TicketPackageItem::where('ticket_type_id', $t->id)->orderBy('sort')->get()
            ->map(fn ($i) => $i->sku.' | '.$i->qty.' | '.($i->special_price_cents ? number_format($i->special_price_cents / 100, 2, '.', '') : ''))->implode("\n");
    }

    /**
     * What a package costs to make against what it is sold for: each line's recipe cost, the special price against the menu price, and the totals.
     *
     * @return array{lines: list<array<string, mixed>>, cost_cents: ?int, menu_cents: ?int, special_cents: int, price_cents: int, food_cost_pct: ?float, margin_cents: ?int, complete: bool}
     */
    public function packageCosting(TicketType $t, float $vatPct = 16.0): array
    {
        $costing = app(\App\Services\RecipeCostingService::class);
        $lines = [];
        $cost = 0.0;
        $menu = 0.0;
        $special = 0;
        $complete = true;
        foreach (\App\Models\TicketPackageItem::where('ticket_type_id', $t->id)->orderBy('sort')->get() as $i) {
            $sheet = $costing->sheet($i->sku, $i->size);
            $unit = $sheet['total_cents'] ?? null;
            $menuPrice = $sheet['price_cents'] ?? null;
            $complete = $complete && $unit !== null;
            $unit !== null && $cost += $unit * $i->qty;
            $menuPrice !== null && $menu += $menuPrice * $i->qty;
            $each = $i->special_price_cents ?: (int) round((float) $menuPrice);
            $special += $each * $i->qty;
            $lines[] = ['sku' => $i->sku, 'name' => $i->name, 'qty' => (int) $i->qty, 'cost_cents' => $unit === null ? null : (int) round($unit), 'menu_cents' => $menuPrice === null ? null : (int) round($menuPrice), 'special_cents' => $each];
        }
        $net = $t->price_cents / (1 + $vatPct / 100);

        return ['lines' => $lines, 'cost_cents' => $lines && $complete ? (int) round($cost) : null, 'menu_cents' => $lines ? (int) round($menu) : null, 'special_cents' => $special, 'price_cents' => (int) $t->price_cents,
            'food_cost_pct' => $lines && $complete && $net > 0 ? round($cost / $net * 100, 1) : null, 'margin_cents' => $lines && $complete ? (int) round($net - $cost) : null, 'complete' => $complete];
    }

    /** Tickets still available for the whole event: its own limit and the room's size, whichever is smaller. null = no overall limit set. */
    public function eventLeft(Event $e): ?int
    {
        $cap = $this->eventCap($e);

        return $cap === null ? null : max(0, $cap - Ticket::where('event_id', $e->id)->where('status', '!=', 'void')->count());
    }

    /** The most tickets the whole event may sell: the limit set on the event, never above what the room holds. */
    public function eventCap(Event $e): ?int
    {
        $v = \App\Models\Venue::find($e->venue_id);
        $room = $v ? max((int) $v->seated_capacity, (int) $v->standing_capacity) : null;
        $own = $e->ticket_capacity ? (int) $e->ticket_capacity : null;

        return $own !== null && $room ? min($own, $room) : ($own ?? ($room ?: null));
    }

    /** A message when giving this type that capacity would take the event past its overall limit; null when it fits. */
    private function capacityRoom(Event $e, ?TicketType $t, int $cap): ?string
    {
        $limit = $this->eventCap($e);
        if ($limit === null) {
            return null;
        }
        $others = (int) TicketType::where('event_id', $e->id)->where('is_active', true)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->sum('capacity');
        if ($others + $cap > $limit) {
            return 'The event can take '.$limit.' tickets in all ('.$others.' are already set aside for other ticket types), so this type can have at most '.max(0, $limit - $others).'.';
        }

        return null;
    }

    /** Set the whole-event ticket limit and where tickets are sold. */
    public function saveSettings(User $by, Event $e, array $in): Event
    {
        $e = $this->eventFor($by, $e);
        $cap = $in['ticket_capacity'] ?? '';
        if ($cap !== '' && $cap !== null && (! is_numeric($cap) || (int) $cap < 1 || (int) $cap > 100000)) {
            $this->fail('ticket_capacity', 'The most tickets for the event is 1 to 100000, or blank.');
        }
        $cap = ($cap === '' || $cap === null) ? null : (int) $cap;
        $channel = (string) ($in['sales_channel'] ?? 'both');
        if (! in_array($channel, ['online', 'both'], true)) {
            $this->fail('sales_channel', 'Choose online only, or online and at the counter.');
        }
        $sold = Ticket::where('event_id', $e->id)->where('status', '!=', 'void')->count();
        $room = \App\Models\Venue::find($e->venue_id);
        $roomMax = $room ? max((int) $room->seated_capacity, (int) $room->standing_capacity) : 0;
        if ($cap !== null && $roomMax && $cap > $roomMax) {
            $this->fail('ticket_capacity', 'The venue holds '.$roomMax.' guests, so the event cannot sell more than that.');
        }
        if ($cap !== null && $cap < $sold) {
            $this->fail('ticket_capacity', $sold.' tickets are already sold.');
        }
        $e->update(['ticket_capacity' => $cap, 'sales_channel' => $channel]);
        Audit::record('tickets.settings', 'event', $e->id, null, ['ticket_capacity' => $cap, 'sales_channel' => $channel], null, $e->site_id);

        return $e;
    }

    public function sold(TicketType $t): int
    {
        return Ticket::where('ticket_type_id', $t->id)->where('status', '!=', 'void')->count();
    }

    /**
     * Sell tickets at the counter.
     *
     * @param  array<string, mixed>  $in  buyer_name, phone, email, method, reference, financial_account_id, qty[type id => count], holders (optional list of names)
     */
    public function sell(User $by, Event $e, array $in, ?string $key = null): TicketOrder
    {
        return $this->sellCore($by, $this->eventFor($by, $e), $in, $key);
    }

    /** A sale rung up on a till: the money is the till's (it comes back through the shift), so no Back Office account is touched. */
    public function sellForPos(Site $site, array $in, ?string $key = null): TicketOrder
    {
        $e = Event::where('id', (int) ($in['event_id'] ?? 0))->where('site_id', $site->id)->first() ?? throw new ApiError('No such event for this site.', 'NOT_FOUND', 404);

        return $this->sellCore(null, $e, ['channel' => 'pos'] + $in, $key);
    }

    private function sellCore(?User $by, Event $e, array $in, ?string $key = null): TicketOrder
    {
        $key = $key ? mb_substr(trim($key), 0, 64) : null;
        if ($key && ($same = TicketOrder::where('request_key', $key)->first())) {
            return $same;
        }
        $qty = collect((array) ($in['qty'] ?? []))->map(fn ($n) => is_numeric($n) ? (int) $n : 0)->filter(fn ($n) => $n > 0)->all();
        if (! $qty) {
            $this->fail('qty', 'Choose at least one ticket.');
        }
        $buyer = trim((string) ($in['buyer_name'] ?? '')) ?: 'Walk-up guest';
        if (mb_strlen($buyer) > 100) {
            $this->fail('buyer_name', 'The name is too long.');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && ! preg_match('/^[0-9+() \-]{5,40}$/', $phone)) {
            $this->fail('phone', 'Enter a phone number.');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120)) {
            $this->fail('email', 'Enter a valid email address.');
        }
        $holders = array_values(array_filter(array_map(fn ($h) => mb_substr(trim((string) $h), 0, 100), (array) ($in['holders'] ?? [])), fn ($h) => $h !== ''));

        return DB::transaction(function () use ($by, $e, $in, $key, $qty, $buyer, $phone, $email, $holders) {
            $e = Event::lockForUpdate()->findOrFail($e->id);
            $this->releaseExpired($e->id);
            if (! $e->is_ticketed || ! in_array($e->status, ['quoted', 'confirmed'], true)) {
                throw new ApiError('Tickets can be sold for a ticketed event that is quoted or confirmed.', 'BAD_STATE', 409);
            }
            if ($e->ends_at->lt(now())) {
                throw new ApiError('This event has finished.', 'BAD_STATE', 409);
            }
            $channel = in_array(($in['channel'] ?? 'counter'), ['counter', 'pos'], true) ? ($in['channel'] ?? 'counter') : 'counter';
            if ($e->sales_channel === 'online') {
                throw new ApiError('This event sells tickets online only.', 'BAD_STATE', 409);
            }
            $types = TicketType::where('event_id', $e->id)->whereIn('id', array_keys($qty))->lockForUpdate()->get()->keyBy('id');
            $total = 0;
            $count = 0;
            $room = $this->eventLeft($e);
            if ($room !== null && array_sum($qty) > $room) {
                throw new ApiError($room > 0 ? "Only $room ticket(s) left for the whole event." : 'The event is sold out.', 'SOLD_OUT', 409);
            }
            foreach ($qty as $id => $n) {
                $t = $types->get($id) ?? $this->fail('qty', 'One of those tickets is not for this event.');
                if (! $t->is_active) {
                    $this->fail('qty', $t->name.' is not on sale.');
                }
                if (($t->sales_start && $t->sales_start->gt(now())) || ($t->sales_end && $t->sales_end->lt(now()))) {
                    $this->fail('qty', $t->name.' is outside its sales window.');
                }
                if ($n > $t->per_order_max) {
                    $this->fail('qty', 'At most '.$t->per_order_max.' '.$t->name.' tickets per order.');
                }
                $left = $t->capacity - $this->sold($t);
                if ($n > $left) {
                    throw new ApiError("Only $left {$t->name} ticket(s) left.", 'SOLD_OUT', 409);
                }
                $total += $n * $t->price_cents;
                $count += $n;
            }
            $method = $total === 0 ? 'free' : (string) ($in['method'] ?? 'cash');
            if ($total > 0 && ! isset(self::METHODS[$method])) {
                $this->fail('method', 'Choose how the guest paid.');
            }
            $ref = trim((string) ($in['reference'] ?? ''));
            if ($total > 0 && $channel !== 'pos' && $method !== 'cash' && ($ref === '' || mb_strlen($ref) > 80)) {
                $this->fail('reference', 'Enter the payment reference (M-Pesa code, card slip or transfer number).');
            }
            $fa = null;
            if ($total > 0 && $channel !== 'pos') {
                $fa = app(FinanceService::class)->lockAccountFor($by, (int) ($in['financial_account_id'] ?? 0));
                if ($fa->site_id !== $e->site_id) {
                    $this->fail('financial_account_id', 'Choose an account of this event\'s site.');
                }
            }
            $order = TicketOrder::create(['number' => 'TKO-PENDING-'.bin2hex(random_bytes(4)), 'event_id' => $e->id, 'site_id' => $e->site_id, 'buyer_name' => $buyer, 'phone' => $phone ?: null, 'email' => $email ?: null,
                'total_cents' => $total, 'method' => $method, 'reference' => $ref ?: null, 'financial_account_id' => $fa?->id, 'request_key' => $key, 'created_by' => $by?->id,
                'channel' => $channel, 'pos_ref' => mb_substr(trim((string) ($in['pos_ref'] ?? '')), 0, 60) ?: null]);
            $order->update(['number' => 'TKO-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT)]);
            $i = 0;
            foreach ($qty as $id => $n) {
                for ($k = 0; $k < $n; $k++) {
                    Ticket::create(['code' => $this->newCode(), 'ticket_order_id' => $order->id, 'event_id' => $e->id, 'ticket_type_id' => $id, 'holder_name' => $holders[$i] ?? $buyer, 'price_cents' => $types[$id]->price_cents]);
                    $i++;
                }
            }
            if ($fa) {
                $entry = app(FinanceService::class)->postEntry($fa, $total, 'ticket_sale', $by, ['ref_type' => 'ticket_order', 'ref_id' => $order->id, 'reference' => $ref ?: $order->number, 'reason' => "Tickets for {$e->number}"]);
                $order->update(['account_entry_id' => $entry->id]);
            }
            Audit::record('tickets.sell', 'ticket_order', $order->id, null, ['tickets' => $count, 'total_cents' => $total, 'method' => $method, 'channel' => $channel], null, $e->site_id);
            DB::afterCommit(fn () => app(TicketDelivery::class)->send($order->refresh()));

            return $order;
        });
    }

    /** Online orders that were not paid in time give their tickets back. Safe to call often. */
    public function releaseExpired(?int $eventId = null): int
    {
        $ids = TicketOrder::where('status', 'pending')->where('expires_at', '<', now())->when($eventId, fn ($q) => $q->where('event_id', $eventId))->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }
        Ticket::whereIn('ticket_order_id', $ids)->where('status', 'hold')->update(['status' => 'void']);

        $n = TicketOrder::whereIn('id', $ids)->where('status', 'pending')->update(['status' => 'expired', 'failure' => 'Not paid in time.']);
        foreach (TicketOrder::whereIn('id', $ids)->where('status', 'expired')->where('points_redeemed', '>', 0)->get() as $o) {
            app(TicketPaymentService::class)->returnPoints($o, 'Tickets not paid in time');   // points set aside for an order that was never paid come back
        }

        return $n;
    }

    /** Turn the public ticket page on or off for an event, and choose the account its online money is recorded in. */
    public function setOnline(User $by, Event $e, bool $on, ?int $accountId): Event
    {
        $e = $this->eventFor($by, $e);
        if ($on) {
            if (! $e->is_ticketed) {
                throw new ApiError('Switch ticketing on for this event first.', 'BAD_STATE', 409);
            }
            $fa = $accountId ? \App\Models\FinancialAccount::where('id', $accountId)->where('is_active', true)->first() : null;
            if (! $fa || $fa->site_id !== $e->site_id) {
                $this->fail('online_account_id', 'Choose the account of this event\'s site that online payments are recorded in.');
            }
            BookingService::scope($by, $fa->site_id);
        }
        $e->update(['online_sales' => $on, 'online_account_id' => $on ? $accountId : $e->online_account_id]);
        Audit::record($on ? 'tickets.online_on' : 'tickets.online_off', 'event', $e->id, null, ['account' => $accountId], null, $e->site_id);

        return $e;
    }

    /** List the event on the public events page (needs the online ticket page to be on, so people can buy). */
    public function setListing(User $by, Event $e, bool $public, ?string $summary): Event
    {
        $e = $this->eventFor($by, $e);
        if ($public && ! ($e->is_ticketed && $e->online_sales)) {
            throw new ApiError('Turn the online ticket page on first. Only events with tickets on sale online can be listed.', 'BAD_STATE', 409);
        }
        $e->update(['is_public' => $public, 'public_summary' => $summary !== null && trim($summary) !== '' ? mb_substr(trim($summary), 0, 300) : null]);
        Audit::record($public ? 'tickets.listed' : 'tickets.unlisted', 'event', $e->id, null, null, null, $e->site_id);

        return $e;
    }

    /** The picture shown with the event on the public list. */
    public function setCover(User $by, Event $e, string $bytes): void
    {
        $e = $this->eventFor($by, $e);
        app(GuestBrandService::class)->store($by, 'event', $e->id, $e->site_id, 'cover', $bytes);
    }

    public function removeCover(User $by, Event $e): void
    {
        $e = $this->eventFor($by, $e);
        \App\Models\BrandImage::where('owner_type', 'event')->where('owner_id', $e->id)->delete();
        Audit::record('tickets.cover_removed', 'event', $e->id, null, null, null, $e->site_id);
    }

    public function newCode(): string
    {
        for ($try = 0; $try < 8; $try++) {
            $c = '';
            for ($i = 0; $i < 10; $i++) {
                $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (! Ticket::where('code', $c)->exists()) {
                return $c;
            }
        }
        throw new ApiError('Could not make a ticket code. Try again.', 'RETRY', 503);
    }

    public static function normalise(string $raw): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', preg_replace('/^.*[?&\/]/', '', trim($raw))));
    }

    /**
     * Refund a whole order: the tickets are voided and the money goes back out of the account it came into.
     */
    public function refund(User $by, TicketOrder $o, string $reason): TicketOrder
    {
        $e = $this->eventFor($by, $o->event_id, 'bookings.finance');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            $this->fail('reason', 'Give a reason for the refund.');
        }

        return DB::transaction(function () use ($by, $o, $e, $reason) {
            $o = TicketOrder::lockForUpdate()->findOrFail($o->id);
            if (! in_array($o->status, ['paid', 'late_paid'], true)) {
                throw new ApiError('This order is already '.$o->status.'.', 'BAD_STATE', 409);
            }
            if (Ticket::where('ticket_order_id', $o->id)->where('status', 'used')->exists()) {
                throw new ApiError('Some of these tickets were already used at the gate, so the order cannot be refunded.', 'BAD_STATE', 409);
            }
            Ticket::where('ticket_order_id', $o->id)->update(['status' => 'void']);
            $refundEntry = null;
            if ($o->total_cents > 0 && $o->financial_account_id) {
                $fa = app(FinanceService::class)->lockAccountFor($by, $o->financial_account_id);
                $refundEntry = app(FinanceService::class)->postEntry($fa, -$o->total_cents, 'ticket_sale', $by, ['ref_type' => 'ticket_order', 'ref_id' => $o->id, 'reference' => $o->number, 'reason' => 'Refund of '.$o->number.': '.$reason]);
            }
            $was = $o->status;
            $o->update(['status' => 'refunded', 'refund_reason' => $reason, 'refunded_at' => now(), 'refund_entry_id' => $refundEntry?->id]);
            Audit::record('tickets.refund', 'ticket_order', $o->id, ['status' => $was], ['status' => 'refunded'], $reason, $e->site_id);
            app(TicketPaymentService::class)->returnPoints($o, 'Ticket order refunded');   // points used to pay for it go back to the member; points it earned are taken back by the next accrual

            return $o;
        });
    }

    /**
     * Check a code at the gate. Always answers (it never throws for a bad ticket) so the screen can show it plainly.
     *
     * @return array{result: string, message: string, ticket?: array<string, mixed>}  result: admitted | used | void | unknown | other_event | too_early | too_late
     */
    public function checkIn(User $by, Event|int $event, string $raw, bool $force = false): array
    {
        $e = $this->eventFor($by, $event);
        $code = self::normalise($raw);

        return DB::transaction(function () use ($by, $e, $code, $force) {
            $t = $code === '' ? null : Ticket::where('code', $code)->lockForUpdate()->first();
            if (! $t) {
                return ['result' => 'unknown', 'message' => 'No such ticket.'];
            }
            $info = fn (Ticket $x) => ['code' => $x->code, 'holder' => $x->holder_name, 'type' => TicketType::whereKey($x->ticket_type_id)->value('name'), 'kind' => TicketType::whereKey($x->ticket_type_id)->value('kind'), 'voucher_left_cents' => max(0, (int) $x->voucher_cents - (int) $x->voucher_used_cents), 'used_at' => $x->used_at?->toIso8601String(), 'event' => Event::whereKey($x->event_id)->value('name')];
            if ($t->event_id !== $e->id) {
                return ['result' => 'other_event', 'message' => 'This ticket is for '.Event::whereKey($t->event_id)->value('name').'.', 'ticket' => $info($t)];
            }
            if ($t->status === 'hold') {
                return ['result' => 'void', 'message' => 'This ticket is not paid for yet.', 'ticket' => $info($t)];
            }
            if ($t->status === 'void') {
                return ['result' => 'void', 'message' => 'This ticket was refunded or voided.', 'ticket' => $info($t)];
            }
            if ($t->status === 'used') {
                return ['result' => 'used', 'message' => 'Already used at '.$t->used_at?->copy()->setTimezone(Site::whereKey($e->site_id)->value('timezone') ?: config('app.timezone'))->format('H:i').'.', 'ticket' => $info($t)];
            }
            if (! $force && now()->lt($e->starts_at->copy()->subHours(6))) {
                return ['result' => 'too_early', 'message' => 'The event has not opened yet.', 'ticket' => $info($t)];
            }
            if (! $force && now()->gt($e->ends_at->copy()->addHours(6))) {
                return ['result' => 'too_late', 'message' => 'The event is over.', 'ticket' => $info($t)];
            }
            $t->update(['status' => 'used', 'used_at' => now(), 'used_by' => $by->id]);
            Audit::record('tickets.admit', 'ticket', $t->id, null, ['code' => $t->code], null, $e->site_id);

            return ['result' => 'admitted', 'message' => 'Welcome.', 'ticket' => $info($t->refresh())];
        });
    }

    /** What a voucher ticket still has to spend, for the till to look up. @return array<string, mixed>|null */
    public function voucherInfo(string $raw, ?int $siteId = null): ?array
    {
        $t = Ticket::where('code', self::normalise($raw))->first();
        if (! $t || $t->voucher_cents < 1) {
            return null;
        }
        $e = Event::find($t->event_id);
        if ($siteId !== null && $e && $e->site_id !== $siteId) {
            return null;
        }
        $left = $t->voucher_voided_at ? 0 : max(0, (int) $t->voucher_cents - (int) $t->voucher_used_cents);
        $state = $t->status === 'void' ? 'void' : ($t->voucher_voided_at ? 'cancelled' : ($t->status === 'hold' ? 'unpaid' : ($left < 1 ? 'spent' : ($e && $e->ends_at->copy()->addDays(1)->lt(now()) ? 'expired' : 'ok'))));

        return ['code' => $t->code, 'holder' => $t->holder_name, 'event' => $e?->name, 'value_cents' => (int) $t->voucher_cents, 'left_cents' => $left, 'state' => $state, 'admitted' => $t->status === 'used'];
    }

    /** Take some or all of a voucher's value off a bill. Safe to repeat with the same reference. @return array<string, mixed> */
    public function redeemVoucher(string $raw, int $cents, string $ref, ?int $siteId = null): array
    {
        return DB::transaction(function () use ($raw, $cents, $ref, $siteId) {
            $t = Ticket::where('code', self::normalise($raw))->lockForUpdate()->first();
            $info = $t ? $this->voucherInfo($t->code, $siteId) : null;
            if (! $t || ! $info) {
                throw new ApiError('No such voucher.', 'NOT_FOUND', 404);
            }
            if ($info['state'] !== 'ok') {
                throw new ApiError(['cancelled' => 'This voucher was cancelled.', 'void' => 'This ticket was refunded.', 'unpaid' => 'This ticket is not paid for.', 'spent' => 'This voucher is already spent.', 'expired' => 'This voucher has expired.'][$info['state']] ?? 'This voucher cannot be used.', 'BAD_STATE', 409);
            }
            $ref = mb_substr(trim($ref), 0, 60);
            if ($ref !== '' && $t->voucher_ref === $ref && $t->voucher_used_cents > 0) {
                return $info;
            }
            if ($cents < 1 || $cents > $info['left_cents']) {
                throw new ApiError('The voucher has '.number_format($info['left_cents'] / 100, 2).' left.', 'BAD_AMOUNT', 422);
            }
            $t->update(['voucher_used_cents' => $t->voucher_used_cents + $cents, 'voucher_used_at' => now(), 'voucher_ref' => $ref ?: null]);
            Audit::record('tickets.voucher', 'ticket', $t->id, null, ['cents' => $cents, 'ref' => $ref], null, Event::whereKey($t->event_id)->value('site_id'));

            return $this->voucherInfo($t->code) ?? $info;
        });
    }

    /** The till refunded a payment made with this voucher: its value is null and void, what was left too. Safe to repeat. */
    public function voidVoucher(string $raw, string $reason, ?int $siteId = null): array
    {
        return DB::transaction(function () use ($raw, $reason, $siteId) {
            $t = Ticket::where('code', self::normalise($raw))->lockForUpdate()->first();
            $info = $t ? $this->voucherInfo($t->code, $siteId) : null;
            if (! $t || ! $info) {
                throw new ApiError('No such voucher.', 'NOT_FOUND', 404);
            }
            if (! $t->voucher_voided_at) {
                $t->update(['voucher_voided_at' => now()]);
                Audit::record('tickets.voucher_void', 'ticket', $t->id, ['left_cents' => $info['left_cents']], ['left_cents' => 0], mb_substr($reason, 0, 200), Event::whereKey($t->event_id)->value('site_id'));
            }

            return $this->voucherInfo($t->code) ?? $info;
        });
    }

    /** A ticket scanned by mistake goes back to valid. */
    public function undo(User $by, Ticket $t): Ticket
    {
        $e = $this->eventFor($by, $t->event_id);
        if ($t->status !== 'used') {
            throw new ApiError('This ticket has not been used.', 'BAD_STATE', 409);
        }
        $t->update(['status' => 'valid', 'used_at' => null, 'used_by' => null]);
        Audit::record('tickets.undo', 'ticket', $t->id, ['status' => 'used'], ['status' => 'valid'], null, $e->site_id);

        return $t;
    }

    /** @return array{types: list<array<string, mixed>>, sold: int, admitted: int, revenue_cents: int, capacity: int} */
    public function summary(Event $e): array
    {
        $types = TicketType::where('event_id', $e->id)->orderBy('id')->get();
        $live = Ticket::where('event_id', $e->id)->where('status', '!=', 'void')->get()->groupBy('ticket_type_id');
        $rows = $types->map(function (TicketType $t) use ($live) {
            $all = $live->get($t->id) ?? collect();
            $paid = $all->where('status', '!=', 'hold');

            return ['type' => $t, 'sold' => $paid->count(), 'held' => $all->count() - $paid->count(), 'admitted' => $paid->where('status', 'used')->count(), 'revenue_cents' => (int) $paid->sum('price_cents'), 'left' => $t->capacity - $all->count()];
        })->all();

        return ['types' => $rows, 'sold' => array_sum(array_column($rows, 'sold')), 'admitted' => array_sum(array_column($rows, 'admitted')), 'revenue_cents' => array_sum(array_column($rows, 'revenue_cents')), 'capacity' => (int) $types->where('is_active', true)->sum('capacity')];
    }
}
