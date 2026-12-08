<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Models\Venue;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Online table reservations. Guests choose a day, a party size and one of the offered times; the offer is worked out from the site's
 * opening hours and the seats ("covers") it will seat at one time, minus live reservations. The last check happens again under a lock
 * when the booking is made, so two guests cannot take the last seats. Everything the guest can do is by a secret link (hash stored).
 */
class OnlineBookingService
{
    public const DEFAULTS = ['enabled' => false, 'auto_confirm' => true, 'opens' => '12:00', 'closes' => '22:00', 'closed_weekdays' => [], 'blackout_dates' => [],
        'slot_minutes' => 15, 'duration_min' => 90, 'max_party' => 8, 'min_notice_min' => 60, 'max_days_ahead' => 30, 'covers' => 40, 'cancel_cutoff_min' => 120, 'welcome' => '', 'choose_tables' => true,
        'channels' => ['email' => true, 'sms' => true, 'whatsapp' => false], 'country_code' => '+254', 'reminder_hours' => 24, 'deposit_instructions' => '', 'templates' => [], 'whatsapp_templates' => []];

    public static function settings(Site|int $site): array
    {
        $id = $site instanceof Site ? $site->id : $site;
        $v = Setting::get('online_booking.'.$id);

        return array_replace(self::DEFAULTS, is_array($v) ? $v : []);
    }

    public function saveSettings(User $by, Site $site, array $in): array
    {
        BookingService::need($by, 'bookings.setup');
        BookingService::scope($by, $site->id);
        $err = [];
        $time = function ($k, $label) use ($in, &$err) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($in[$k] ?? ''))) {
                return (string) $in[$k];
            }
            $err[$k] = "$label must be a time like 18:30.";

            return '00:00';
        };
        $int = function ($k, $label, $min, $max) use ($in, &$err) {
            $v = $in[$k] ?? null;
            if (! is_numeric($v) || (string) (int) $v !== (string) $v || $v < $min || $v > $max) {
                $err[$k] = "$label must be a whole number from $min to $max.";

                return $min;
            }

            return (int) $v;
        };
        $new = ['enabled' => filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN), 'auto_confirm' => filter_var($in['auto_confirm'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'opens' => $time('opens', 'Opening time'), 'closes' => $time('closes', 'Last seating'),
            'slot_minutes' => $int('slot_minutes', 'Time step', 5, 120), 'duration_min' => $int('duration_min', 'Stay', 30, 480), 'max_party' => $int('max_party', 'Largest party online', 1, 50),
            'min_notice_min' => $int('min_notice_min', 'Notice', 0, 1440), 'max_days_ahead' => $int('max_days_ahead', 'Days ahead', 1, 365), 'covers' => $int('covers', 'Seats at one time', 1, 2000),
            'cancel_cutoff_min' => $int('cancel_cutoff_min', 'Guest may cancel until', 0, 1440), 'welcome' => mb_substr(trim((string) ($in['welcome'] ?? '')), 0, 300), 'choose_tables' => filter_var($in['choose_tables'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'closed_weekdays' => array_values(array_unique(array_filter(array_map('intval', (array) ($in['closed_weekdays'] ?? [])), fn ($d) => $d >= 0 && $d <= 6))),
            'blackout_dates' => array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($in['blackout_dates'] ?? '')) ?: []), fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))))];
        $cc = trim((string) ($in['country_code'] ?? '+254'));
        if (! preg_match('/^\+\d{1,4}$/', $cc)) {
            $err['country_code'] = 'Use a country code like +254.';
        }
        $templates = [];
        foreach (array_keys(GuestMessageService::KINDS) as $k) {
            $t = trim((string) ($in['templates'][$k] ?? ''));
            if (mb_strlen($t) > 600) {
                $err['templates.'.$k] = 'A message can be up to 600 characters.';
            }
            if (preg_match_all('/\{([a-z_]+)\}/', $t, $m) && ($bad = array_diff($m[1], GuestMessageService::PLACEHOLDERS))) {
                $err['templates.'.$k] = 'Unknown placeholder {'.reset($bad).'}. Allowed: '.implode(', ', array_map(fn ($p) => '{'.$p.'}', GuestMessageService::PLACEHOLDERS)).'.';
            }
            $templates[$k] = $t;
        }
        $wa = [];
        foreach (array_keys(GuestMessageService::KINDS) as $k) {
            $n = trim((string) ($in['whatsapp_templates'][$k] ?? ''));
            if ($n !== '' && ! preg_match('/^[a-z0-9_]{1,80}$/', $n)) {
                $err['whatsapp_templates.'.$k] = 'A WhatsApp template name uses lower-case letters, digits and underscores.';
            }
            $wa[$k] = $n;
        }
        $new += ['channels' => ['email' => filter_var($in['channels']['email'] ?? false, FILTER_VALIDATE_BOOLEAN), 'sms' => filter_var($in['channels']['sms'] ?? false, FILTER_VALIDATE_BOOLEAN), 'whatsapp' => filter_var($in['channels']['whatsapp'] ?? false, FILTER_VALIDATE_BOOLEAN)],
            'country_code' => $cc, 'reminder_hours' => $int('reminder_hours', 'Reminder', 0, 168), 'deposit_instructions' => mb_substr(trim((string) ($in['deposit_instructions'] ?? '')), 0, 300), 'templates' => $templates, 'whatsapp_templates' => $wa];
        if (! $err && $new['opens'] >= $new['closes']) {
            $err['closes'] = 'The last seating must be after the opening time.';
        }
        if ($err) {
            throw ValidationException::withMessages($err);
        }
        $before = self::settings($site);
        Setting::put('online_booking.'.$site->id, $new);
        Audit::record('online_booking.settings', 'site', $site->id, $before, $new, null, $site->id);

        return $new;
    }

    /** Times a party could be offered on a date (site-local YYYY-MM-DD). @return array{open: bool, reason: ?string, slots: list<array{time: string, free: int}>} */
    public function slots(Site $site, string $date, int $party, ?int $venueId = null): array
    {
        $s = self::settings($site);
        $none = fn (string $why) => ['open' => false, 'reason' => $why, 'slots' => []];
        if (! $s['enabled']) {
            return $none('Online booking is not available.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
            return $none('Choose a date.');
        }
        if ($party < 1) {
            return $none('Choose the number of guests.');
        }
        if ($party > $s['max_party']) {
            return $none('For parties of more than '.$s['max_party'].' please call us.');
        }
        $tz = $site->timezone ?: 'UTC';
        $day = Carbon::createFromFormat('Y-m-d H:i', $date.' 00:00', $tz);
        $today = now($tz)->startOfDay();
        if ($day->lt($today) || $day->gt($today->copy()->addDays($s['max_days_ahead']))) {
            return $none('That date is not open for booking.');
        }
        if (in_array($day->dayOfWeek, $s['closed_weekdays'], true) || in_array($date, $s['blackout_dates'], true)) {
            return $none('We are closed on that day.');
        }
        $open = Carbon::createFromFormat('Y-m-d H:i', "$date {$s['opens']}", $tz);
        $last = Carbon::createFromFormat('Y-m-d H:i', "$date {$s['closes']}", $tz);
        $earliest = now($tz)->addMinutes($s['min_notice_min']);
        $live = Reservation::where('site_id', $site->id)->whereIn('status', BookingService::ACTIVE)
            ->where('starts_at', '<', $last->copy()->utc()->addMinutes($s['duration_min']))->where('starts_at', '>', $open->copy()->utc()->subMinutes(480))->get(['starts_at', 'duration_min', 'party_size', 'venue_id']);
        $venue = null;
        if ($venueId) {
            $venue = Venue::where('id', $venueId)->where('site_id', $site->id)->where('is_active', true)->where('online_bookable', true)->first();
            if (! $venue) {
                return $none('Choose one of the areas offered.');
            }
            if ($party > $venue->seated_capacity) {
                return $none('That area is too small for a party of '.$party.'.');
            }
        }
        $cap = $venue ? $venue->seated_capacity : $s['covers'];
        $live = $venue ? $live->where('venue_id', $venue->id) : $live;
        $out = [];
        for ($t = $open->copy(); $t->lte($last); $t->addMinutes($s['slot_minutes'])) {
            if ($t->lt($earliest)) {
                continue;
            }
            if ($venue && app(BookingService::class)->eventsIn($venue->id, $t->copy()->utc(), $t->copy()->utc()->addMinutes($s['duration_min']))->isNotEmpty()) {
                continue;                                                          // the area is taken by an event
            }
            $free = $cap - $this->used($live, $t->copy()->utc(), $t->copy()->utc()->addMinutes($s['duration_min']));
            if ($free >= $party) {
                $out[] = ['time' => $t->format('H:i'), 'free' => $free];
            }
        }

        return ['open' => true, 'reason' => $out ? null : 'Nothing is free for that party on that day. Try another day or call us.', 'slots' => $out];
    }

    private function used($live, Carbon $from, Carbon $to): int
    {
        return (int) $live->filter(fn ($r) => $r->starts_at < $to && $r->starts_at->copy()->addMinutes($r->duration_min) > $from)->sum('party_size');
    }

    /** @return array{reservation: Reservation, token: string|null} token is shown once; a repeat of the same request key returns the same reservation with no token */
    public function book(Site $site, array $in): array
    {
        $s = self::settings($site);
        if (! $s['enabled']) {
            throw new ApiError('Online booking is not available.', 'CLOSED', 403);
        }
        $err = [];
        $name = trim((string) ($in['guest_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $err['guest_name'] = 'Enter your name.';
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if (! preg_match('/^[0-9+() \-]{7,40}$/', $phone)) {
            $err['phone'] = 'Enter a phone number we can reach you on.';
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && (mb_strlen($email) > 120 || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $err['email'] = 'That email address does not look right.';
        }
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 255) {
            $err['notes'] = 'Notes can be up to 255 characters.';
        }
        $party = (int) ($in['party_size'] ?? 0);
        $venueId = ($in['venue_id'] ?? '') === '' ? null : (int) $in['venue_id'];
        $tableIds = array_values(array_unique(array_filter(array_map('intval', (array) ($in['table_ids'] ?? [])), fn ($i) => $i > 0)));
        if ($tableIds && ! $venueId) {
            $err['table_ids'] = 'Choose an area first, then pick your table.';
        }
        $chosen = array_values(array_intersect(array_keys(GuestMessageService::CHANNELS), array_map('strval', (array) ($in['notify'] ?? []))));
        $chosen = array_values(array_filter($chosen, fn ($c) => ! empty($s['channels'][$c])));
        if (in_array('email', $chosen, true) && $email === '') {
            $err['email'] = 'Enter your email address to be sent an email.';
        }
        if (array_intersect(['sms', 'whatsapp'], $chosen) && GuestMessageService::phone($phone, $s['country_code']) === null) {
            $err['phone'] = 'Enter your phone number with its area code to be sent a message.';
        }
        $key = preg_match('/^[A-Za-z0-9_-]{16,60}$/', (string) ($in['key'] ?? '')) ? 'web:'.$site->id.':'.$in['key'] : null;
        if ($err) {
            throw ValidationException::withMessages($err);
        }
        if ($key && ($same = Reservation::where('request_key', $key)->first())) {
            return ['reservation' => $same, 'token' => null];
        }
        $date = (string) ($in['date'] ?? '');
        $time = (string) ($in['time'] ?? '');

        return DB::transaction(function () use ($site, $s, $date, $time, $party, $name, $phone, $email, $notes, $key, $venueId, $chosen, $tableIds) {
            Site::whereKey($site->id)->lockForUpdate()->first();                                          // one booking at a time per site while we count
            $offer = collect($this->slots($site, $date, $party, $venueId)['slots'])->firstWhere('time', $time);
            if (! $offer) {
                throw new ApiError('Sorry, that time has just been taken. Please choose another.', 'SLOT_TAKEN', 409);
            }
            $at = BookingService::when($site->id, $date, $time);
            $picked = $tableIds ? $this->pickTables($site, (int) $venueId, $tableIds, $party, $at, (int) $s['duration_min']) : collect();
            $status = $s['auto_confirm'] ? 'confirmed' : 'requested';
            $deposit = app(ReservationDeposits::class)->askFor($site, $at, $party, $venueId, $status === 'confirmed', $picked->pluck('id')->all());
            $r = Reservation::create(['site_id' => $site->id, 'number' => DocumentNumbers::next('RSV', $site->id), 'guest_name' => $name, 'phone' => $phone, 'email' => $email ?: null,
                'party_size' => $party, 'starts_at' => $at, 'duration_min' => $s['duration_min'], 'status' => $status, 'notes' => $notes ?: null, 'venue_id' => $venueId,
                'source' => 'online', 'request_key' => $key, 'notify' => $chosen ?: null,
                'table_id' => $picked->first()?->id, 'table_label' => $picked->isNotEmpty() ? $picked->pluck('label')->implode(' + ') : null] + $deposit);
            if ($picked->isNotEmpty()) {
                $r->tables()->sync($picked->pluck('id')->all());
            }
            $token = self::tokenFor($r);
            $r->update(['manage_token_hash' => hash('sha256', $token)]);
            Audit::record('reservation.create', 'reservation', $r->id, null, ['number' => $r->number, 'status' => $r->status, 'party' => $party, 'source' => 'online', 'starts_at' => $at->toIso8601String(),
                'deposit_cents' => $r->deposit_cents], null, $site->id, null);
            app(GuestMessageService::class)->queue($r, $status === 'confirmed' ? 'confirmation' : 'requested');       // a deposit, if asked, is in the same message

            return ['reservation' => $r, 'token' => $token];
        });
    }

    /** The deposit a booking would need (for the form to show before booking). @return array{deposit: bool, cents: int, text: ?string, pay_within_hours: ?int} */
    /**
     * The floor plan a guest sees as soon as a date is picked. With an area chosen it holds that area's tables ("tables"); with none it holds
     * every area that has tables ("venues"), so the guest can look around before choosing. Until a time is picked the layout is shown
     * without availability (`free` is null); once a time is picked each table is marked free or taken for the whole stay.
     *
     * @return array{enabled: bool, time_chosen: bool, tables: list<array<string, mixed>>, venues: list<array<string, mixed>>}
     */
    public function floor(Site $site, int $venueId, string $date, string $time): array
    {
        $none = ['enabled' => false, 'time_chosen' => false, 'tables' => [], 'venues' => []];
        if (! self::settings($site)['choose_tables'] || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $none;
        }
        $timed = (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time);
        $areas = \App\Models\Venue::where('site_id', $site->id)->where('is_active', true)->where('online_bookable', true)
            ->when($venueId > 0, fn ($q) => $q->where('id', $venueId))->orderBy('name')->get(['id', 'name']);
        if ($venueId > 0 && $areas->isEmpty()) {
            return $none;
        }
        $minutes = (int) self::settings($site)['duration_min'];
        $at = $timed ? BookingService::when($site->id, $date, $time) : null;
        $venues = [];
        foreach ($areas as $venue) {
            $busy = $at ? app(FloorPlanService::class)->busy($venue->id, $at, $minutes) : [];
            $tables = \App\Models\VenueTable::where('venue_id', $venue->id)->where('is_active', true)->where('online_bookable', true)->orderBy('label')->get()
                ->map(fn ($t) => ['deposit_cents' => (int) $t->deposit_cents, 'id' => $t->id, 'label' => $t->label, 'seats' => (int) $t->seats, 'shape' => $t->shape, 'x' => (float) $t->x, 'y' => (float) $t->y, 'free' => $at ? ! isset($busy[$t->id]) : null])->all();
            if ($tables) {
                $venues[] = ['id' => $venue->id, 'name' => $venue->name, 'deposit_cents' => (int) $venue->deposit_cents, 'tables' => $tables];
            }
        }
        if (! $venues) {
            return $none;
        }

        return ['enabled' => true, 'time_chosen' => $timed, 'tables' => $venueId > 0 ? $venues[0]['tables'] : [], 'venues' => $venues];
    }

    /** The tables a guest chose, checked again under the lock: in the area, free for the whole stay, and together big enough for the party. */
    private function pickTables(Site $site, int $venueId, array $ids, int $party, Carbon $at, int $minutes): \Illuminate\Support\Collection
    {
        $venue = \App\Models\Venue::where('id', $venueId)->where('site_id', $site->id)->where('is_active', true)->where('online_bookable', true)->first();
        $tables = $venue ? \App\Models\VenueTable::where('venue_id', $venue->id)->where('is_active', true)->where('online_bookable', true)->whereIn('id', $ids)->orderBy('label')->get() : collect();
        if (! $venue || ! self::settings($site)['choose_tables'] || $tables->count() !== count($ids)) {
            throw ValidationException::withMessages(['table_ids' => 'Those tables cannot be chosen online. Please pick again.']);
        }
        $busy = app(FloorPlanService::class)->busy($venue->id, $at, $minutes);
        if ($taken = $tables->first(fn ($t) => isset($busy[$t->id]))) {
            throw new ApiError("Sorry, table {$taken->label} has just been taken. Please choose another.", 'TABLE_TAKEN', 409);
        }
        if ($tables->sum('seats') < $party) {
            throw ValidationException::withMessages(['table_ids' => 'The tables you chose seat '.$tables->sum('seats').'; your party is '.$party.'. Add another table.']);
        }

        return $tables;
    }

    public function quote(Site $site, string $date, string $time, int $party, ?int $venueId, array $tableIds = []): array
    {
        $none = ['deposit' => false, 'cents' => 0, 'text' => null, 'pay_within_hours' => null];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) || $party < 1 || $party > 500) {
            return $none;
        }
        try {
            $at = BookingService::when($site->id, $date, $time);
        } catch (\Throwable) {
            return $none;
        }
        $f = app(ReservationDeposits::class)->askFor($site, $at, $party, $venueId, false, $tableIds);
        if (! $f) {
            return $none;
        }
        $t = $f['deposit_terms'];
        $refund = match ($t['policy']) {
            'always' => 'Fully refundable.',
            'never' => 'Not refundable.',
            default => 'Refundable if you cancel at least '.$t['refund_hours'].' hours before.',
        };

        return ['deposit' => true, 'cents' => $f['deposit_cents'], 'text' => 'A deposit of '.number_format($f['deposit_cents'] / 100, 2).' is needed to keep this table. '.$refund, 'pay_within_hours' => $t['hold_hours']];
    }

    /** The secret in a guest's link. Derived from the app key so reminders can carry the same link; only its hash is stored to check it. */
    public static function tokenFor(Reservation $r): string
    {
        return substr(hash_hmac('sha256', 'rsv|'.$r->id.'|'.$r->number, (string) config('app.key')), 0, 32);
    }

    public static function manageUrl(Site $site, Reservation $r): string
    {
        return route('book.manage', [$site->code, $r->number, self::tokenFor($r)]);
    }

    public function find(Site $site, string $number, string $token): Reservation
    {
        $r = Reservation::where('site_id', $site->id)->where('number', $number)->first();
        if (! $r || ! $r->manage_token_hash || ! hash_equals($r->manage_token_hash, hash('sha256', $token))) {
            throw new ApiError('We could not find that reservation.', 'NOT_FOUND', 404);
        }

        return $r;
    }

    public function cancelByGuest(Site $site, Reservation $r): Reservation
    {
        $s = self::settings($site);
        if (! in_array($r->status, ['requested', 'confirmed'], true)) {
            throw new ApiError('This reservation can no longer be cancelled online. Please call us.', 'BAD_STATE', 409);
        }
        if ($r->starts_at->lt(now()->addMinutes($s['cancel_cutoff_min']))) {
            throw new ApiError('It is too close to your booking time to cancel online. Please call us.', 'TOO_LATE', 409);
        }

        return app(BookingService::class)->cancelBy($r, 'Cancelled online by the guest');
    }
}
