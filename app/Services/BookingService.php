<?php

namespace App\Services;

use App\Models\BqPackage;
use App\Models\Customer;
use App\Models\Event;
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
 * Venues, packages, settings and table reservations. A reservation moves only along TRANSITIONS; capacity is checked under a lock on the venue,
 * so two people booking the last seats cannot both succeed. Times are stored in UTC and entered in the site's timezone.
 */
class BookingService
{
    public const KINDS = ['room' => 'Room', 'hall' => 'Hall', 'outdoor' => 'Outdoor', 'dining' => 'Dining area'];

    public const STATUSES = ['requested' => 'Requested', 'confirmed' => 'Confirmed', 'seated' => 'Seated', 'completed' => 'Completed', 'cancelled' => 'Cancelled', 'no_show' => 'No-show'];

    public const TRANSITIONS = ['requested' => ['confirmed', 'cancelled'], 'confirmed' => ['seated', 'cancelled', 'no_show'], 'seated' => ['completed']];

    public const ACTIVE = ['requested', 'confirmed', 'seated'];

    public const DEFAULTS = ['bq_deposit_pct' => 30, 'bq_tax_bp' => 1600, 'bq_quote_days' => 14, 'bq_group_threshold' => 10, 'bq_max_party' => 200, 'bq_duration_min' => 90];

    public static function setting(string $key): int
    {
        $v = Setting::get($key);

        return is_numeric($v) ? (int) $v : self::DEFAULTS[$key];
    }

    public static function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public static function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    public static function scope(User $u, int $siteId): void
    {
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** A date and time typed in the site's timezone, as a UTC moment. */
    public static function when(int $siteId, mixed $date, mixed $time, string $field = 'date'): Carbon
    {
        $tz = Site::whereKey($siteId)->value('timezone') ?: config('app.timezone');
        $date = trim((string) $date);
        $time = trim((string) $time);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time)) {
            self::fail($field, 'Enter the date and time.');
        }
        try {
            $c = Carbon::createFromFormat('!Y-m-d H:i', $date.' '.$time, $tz);
            $errors = Carbon::getLastErrors();
        } catch (\Throwable) {
            $c = false;
            $errors = [];
        }
        if (! $c || ! empty($errors['warning_count']) || ! empty($errors['error_count'])) {
            self::fail($field, 'Enter the date and time.');
        }

        return $c->utc();
    }

    /** Find a customer by number, card number or id; erased customers are not offered. */
    public static function customer(mixed $ref, bool $required): ?Customer
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            $required && self::fail('customer', 'Choose the customer.');

            return null;
        }
        $c = Customer::where('number', $ref)->orWhere('card_number', $ref)->when(ctype_digit($ref), fn ($q) => $q->orWhere('id', (int) $ref))->first();
        if (! $c || $c->erased_at || ($c->status ?? 'active') !== 'active') {
            self::fail('customer', 'That customer was not found or is not active.');
        }

        return $c;
    }

    // ------------------------------------------------------------ venues, packages, settings

    public function saveVenue(User $by, ?Venue $v, array $in): Venue
    {
        self::need($by, 'bookings.setup');
        $siteId = (int) ($v?->site_id ?? $in['site_id'] ?? 0);
        if (! $siteId || ! Site::whereKey($siteId)->exists()) {
            self::fail('site_id', 'Choose the site.');
        }
        self::scope($by, $siteId);
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            self::fail('name', 'Give the venue a name (up to 80 characters).');
        }
        $kind = $in['kind'] ?? 'room';
        if (! isset(self::KINDS[$kind])) {
            self::fail('kind', 'Choose the kind of venue.');
        }
        $seated = $in['seated_capacity'] ?? null;
        if (! is_numeric($seated) || (int) $seated < 1 || (int) $seated > 5000) {
            self::fail('seated_capacity', 'Enter how many can be seated (1 to 5000).');
        }
        $standing = ($in['standing_capacity'] ?? '') === '' ? null : $in['standing_capacity'];
        if ($standing !== null && (! is_numeric($standing) || (int) $standing < (int) $seated || (int) $standing > 20000)) {
            self::fail('standing_capacity', 'Standing capacity cannot be below the seated capacity.');
        }
        if (Venue::where('site_id', $siteId)->where('name', $name)->when($v, fn ($q) => $q->where('id', '!=', $v->id))->exists()) {
            self::fail('name', 'This site already has a venue with that name.');
        }
        $active = array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true;
        if ($v && $v->is_active && ! $active && $this->futureUse($v)) {
            throw new ApiError('This venue has upcoming events or reservations. Move or cancel them first.', 'BAD_STATE', 409);
        }
        $data = ['name' => $name, 'kind' => $kind, 'seated_capacity' => (int) $seated, 'standing_capacity' => $standing === null ? null : (int) $standing, 'is_active' => $active, 'online_bookable' => array_key_exists('online_bookable', $in) ? (bool) $in['online_bookable'] : (bool) ($v?->online_bookable ?? false), 'notes' => trim((string) ($in['notes'] ?? '')) ?: null];

        return DB::transaction(function () use ($by, $v, $siteId, $data) {
            $before = $v?->only(array_keys($data));
            $v = $v ? tap($v)->update($data) : Venue::create($data + ['site_id' => $siteId]);
            Audit::record($before ? 'venue.update' : 'venue.create', 'venue', $v->id, $before, $data, null, $siteId);

            return $v;
        });
    }

    private function futureUse(Venue $v): bool
    {
        return Event::where('venue_id', $v->id)->whereIn('status', ['enquiry', 'quoted', 'confirmed'])->where('ends_at', '>', now())->exists()
            || Reservation::where('venue_id', $v->id)->whereIn('status', self::ACTIVE)->where('starts_at', '>', now()->subHours(6))->exists();
    }

    public function savePackage(User $by, ?BqPackage $p, array $in): BqPackage
    {
        self::need($by, 'bookings.setup');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            self::fail('name', 'Give the package a name.');
        }
        $kind = $in['kind'] ?? 'menu';
        if (! in_array($kind, ['menu', 'venue', 'service', 'other'], true)) {
            self::fail('kind', 'Choose the kind.');
        }
        $price = self::cents($in['unit_price'] ?? '', 'unit_price', true);
        $bp = self::taxBp($in['tax_rate'] ?? self::setting('bq_tax_bp') / 100);
        if (BqPackage::where('name', $name)->when($p, fn ($q) => $q->where('id', '!=', $p->id))->exists()) {
            self::fail('name', 'There is already a package with that name.');
        }
        $data = ['name' => $name, 'kind' => $kind, 'description' => trim((string) ($in['description'] ?? '')) ?: null, 'unit_price_cents' => $price, 'per_guest' => ! empty($in['per_guest']), 'tax_bp' => $bp, 'is_active' => array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true];

        return DB::transaction(function () use ($p, $data) {
            $before = $p?->only(array_keys($data));
            $p = $p ? tap($p)->update($data) : BqPackage::create($data);
            Audit::record($before ? 'package.update' : 'package.create', 'bq_package', $p->id, $before, $data);

            return $p;
        });
    }

    /** Settings: deposit percent, VAT rate, quote validity, the party size above which a reservation waits for approval. */
    public function saveSettings(User $by, array $in): array
    {
        self::need($by, 'bookings.setup');
        $rules = ['bq_deposit_pct' => [0, 100, 'Deposit percent'], 'bq_quote_days' => [1, 90, 'Quote validity in days'], 'bq_group_threshold' => [1, 500, 'Group size needing approval'], 'bq_max_party' => [1, 1000, 'Largest party'], 'bq_duration_min' => [15, 480, 'Standard stay in minutes']];
        $new = [];
        foreach ($rules as $k => [$min, $max, $label]) {
            $v = $in[$k] ?? self::setting($k);
            if (! is_numeric($v) || (int) $v < $min || (int) $v > $max || (string) (int) $v !== (string) (int) $v) {
                self::fail($k, "$label must be between $min and $max.");
            }
            $new[$k] = (int) $v;
        }
        $new['bq_tax_bp'] = self::taxBp($in['bq_tax_rate'] ?? self::setting('bq_tax_bp') / 100);
        $before = [];
        foreach ($new as $k => $v) {
            $before[$k] = self::setting($k);
        }
        DB::transaction(function () use ($new, $before) {
            foreach ($new as $k => $v) {
                Setting::put($k, $v);
            }
            Audit::record('bookings.settings', 'setting', 'bookings', $before, $new);
        });

        return $new;
    }

    public static function taxBp(mixed $pct): int
    {
        $s = trim((string) $pct);
        if (! preg_match('/^\d{1,2}(\.\d{1,2})?$/', $s) || (float) $s > 50) {
            self::fail('tax_rate', 'Enter the VAT rate as a percentage, 0 to 50.');
        }

        return (int) round((float) $s * 100);
    }

    public static function cents(mixed $v, string $field, bool $allowZero = false): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s)) {
            self::fail($field, 'Enter an amount with up to two decimals.');
        }
        $c = (int) round((float) $s * 100);
        if ($c === 0 && ! $allowZero) {
            self::fail($field, 'Enter an amount above zero.');
        }

        return $c;
    }

    // ------------------------------------------------------------ clashes

    /** Seats taken in a venue during a window by live reservations. */
    public function seatsTaken(int $venueId, Carbon $from, Carbon $to, ?int $exceptReservation = null): int
    {
        $n = 0;
        foreach (Reservation::where('venue_id', $venueId)->whereIn('status', self::ACTIVE)->where('starts_at', '<', $to)->where('starts_at', '>', $from->copy()->subMinutes(480))->when($exceptReservation, fn ($q) => $q->where('id', '!=', $exceptReservation))->get() as $r) {
            if ($r->starts_at->copy()->addMinutes($r->duration_min) > $from) {
                $n += $r->party_size;
            }
        }

        return $n;
    }

    /** Held (quoted) or confirmed events that overlap a window in a venue. */
    public function eventsIn(int $venueId, Carbon $from, Carbon $to, ?int $exceptEvent = null)
    {
        return Event::where('venue_id', $venueId)->whereIn('status', ['quoted', 'confirmed', 'completed'])->where('starts_at', '<', $to)->where('ends_at', '>', $from)->when($exceptEvent, fn ($q) => $q->where('id', '!=', $exceptEvent))->get();
    }

    // ------------------------------------------------------------ reservations

    public function create(User $by, array $in): Reservation
    {
        self::need($by, 'bookings.manage');
        $siteId = (int) ($in['site_id'] ?? 0);
        if (! $siteId || ! Site::whereKey($siteId)->exists()) {
            self::fail('site_id', 'Choose the site.');
        }
        self::scope($by, $siteId);
        $key = trim((string) ($in['key'] ?? '')) ?: null;
        if ($key && ($same = Reservation::where('request_key', $key)->first())) {
            return $same;                                                                        // the form was sent twice
        }
        $d = $this->validated($siteId, $in);

        return DB::transaction(function () use ($by, $siteId, $d, $key) {
            $venue = $d['venue_id'] ? Venue::lockForUpdate()->find($d['venue_id']) : null;
            $this->checkRoom($venue, $d['starts_at'], $d['duration_min'], $d['party_size'], null);
            $status = $d['party_size'] > self::setting('bq_group_threshold') ? 'requested' : 'confirmed';
            $r = Reservation::create($d + ['site_id' => $siteId, 'number' => DocumentNumbers::next('RSV', $siteId), 'status' => $status, 'request_key' => $key, 'created_by' => $by->id]);
            Audit::record('reservation.create', 'reservation', $r->id, null, ['number' => $r->number, 'status' => $status, 'party' => $r->party_size, 'starts_at' => $r->starts_at->toIso8601String()], null, $siteId);

            return $r;
        });
    }

    public function update(User $by, Reservation $r, array $in): Reservation
    {
        self::need($by, 'bookings.manage');
        self::scope($by, $r->site_id);
        $d = $this->validated($r->site_id, $in);

        return DB::transaction(function () use ($r, $d) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, ['requested', 'confirmed'], true)) {
                throw new ApiError('Only a requested or confirmed reservation can be changed.', 'BAD_STATE', 409);
            }
            $venue = $d['venue_id'] ? Venue::lockForUpdate()->find($d['venue_id']) : null;
            $this->checkRoom($venue, $d['starts_at'], $d['duration_min'], $d['party_size'], $r->id);
            $before = $r->only(['venue_id', 'guest_name', 'party_size', 'starts_at', 'duration_min', 'phone', 'notes']);
            $r->update($d + ($r->table_id && $d['venue_id'] !== $r->venue_id ? ['table_id' => null, 'table_label' => null] : []));   // a table belongs to its venue
            if ($r->table_id && ($clash = app(FloorPlanService::class)->clash($r, $r->table_id))) {
                throw new ApiError("{$r->table_label} is already held by {$clash->number} at the new time. Change the table first.", 'TABLE_BUSY', 409);
            }
            if ($r->status === 'confirmed' && $r->party_size > self::setting('bq_group_threshold')) {
                $r->update(['status' => 'requested']);                                           // a bigger party needs approving again
            }
            Audit::record('reservation.update', 'reservation', $r->id, $before, $r->only(array_keys($before)) + ['status' => $r->status], null, $r->site_id);

            return $r;
        });
    }

    private function validated(int $siteId, array $in): array
    {
        $customer = self::customer($in['customer'] ?? '', false);
        $name = trim((string) ($in['guest_name'] ?? ''));
        if ($name === '' && $customer) {
            $name = $customer->display_name;
        }
        if ($name === '' || mb_strlen($name) > 100) {
            self::fail('guest_name', 'Enter the guest\'s name.');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && ! preg_match('/^[0-9+() \-]{5,40}$/', $phone)) {
            self::fail('phone', 'Enter a phone number.');
        }
        $party = $in['party_size'] ?? null;
        if (! is_numeric($party) || (int) $party < 1 || (int) $party > self::setting('bq_max_party')) {
            self::fail('party_size', 'Enter the number of guests (1 to '.self::setting('bq_max_party').').');
        }
        $dur = ($in['duration_min'] ?? '') === '' ? self::setting('bq_duration_min') : $in['duration_min'];
        if (! is_numeric($dur) || (int) $dur < 15 || (int) $dur > 480) {
            self::fail('duration_min', 'The stay must be 15 to 480 minutes.');
        }
        $at = self::when($siteId, $in['date'] ?? '', $in['time'] ?? '');
        if ($at->lt(now()->subMinutes(15))) {
            self::fail('date', 'That time has already passed.');
        }
        $venueId = ($in['venue_id'] ?? '') === '' ? null : (int) $in['venue_id'];
        if ($venueId && ! Venue::where('id', $venueId)->where('site_id', $siteId)->where('is_active', true)->exists()) {
            self::fail('venue_id', 'Choose a venue at this site.');
        }
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 255) {
            self::fail('notes', 'Notes can be up to 255 characters.');
        }

        return ['customer_id' => $customer?->id, 'guest_name' => $name, 'phone' => $phone ?: null, 'party_size' => (int) $party, 'starts_at' => $at, 'duration_min' => (int) $dur, 'venue_id' => $venueId, 'notes' => $notes ?: null];
    }

    private function checkRoom(?Venue $venue, Carbon $at, int $minutes, int $party, ?int $self): void
    {
        if (! $venue) {
            return;
        }
        $end = $at->copy()->addMinutes($minutes);
        if ($this->eventsIn($venue->id, $at, $end)->isNotEmpty()) {
            throw new ApiError('"'.$venue->name.'" is taken by an event at that time.', 'VENUE_BUSY', 409);
        }
        $free = $venue->seated_capacity - $this->seatsTaken($venue->id, $at, $end, $self);
        if ($party > $free) {
            throw new ApiError('"'.$venue->name.'" has '.max(0, $free).' seats left at that time.', 'FULL', 409);
        }
    }

    /** @param array<string, mixed> $x table (for seating) or reason */
    public function move(User $by, Reservation $r, string $to, ?string $reason = null, ?string $table = null): Reservation
    {
        self::need($by, 'bookings.manage');
        self::scope($by, $r->site_id);

        return $this->transition($r, $to, $reason, $table, $by->id);
    }

    private function transition(Reservation $r, string $to, ?string $reason, ?string $table, ?int $actor): Reservation
    {
        return DB::transaction(function () use ($r, $to, $reason, $table, $actor) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($to, self::TRANSITIONS[$r->status] ?? [], true)) {
                throw new ApiError('A '.strtolower(self::STATUSES[$r->status]).' reservation cannot become '.strtolower(self::STATUSES[$to] ?? $to).'.', 'BAD_STATE', 409);
            }
            $reason = trim((string) $reason);
            if ($to === 'cancelled' && $reason === '') {
                self::fail('reason', 'Give a reason for cancelling.');
            }
            if ($to === 'no_show' && $r->starts_at->gt(now())) {
                throw new ApiError('A reservation cannot be a no-show before its time.', 'BAD_STATE', 409);
            }
            $table = trim((string) $table);
            if (mb_strlen($table) > 30) {
                self::fail('table', 'The table name is too long.');
            }
            $before = ['status' => $r->status];
            $patch = ['status' => $to];
            if ($to === 'confirmed') {
                $venue = $r->venue_id ? Venue::lockForUpdate()->find($r->venue_id) : null;
                $this->checkRoom($venue, $r->starts_at, $r->duration_min, $r->party_size, $r->id);
            }
            if ($to === 'seated') {
                $patch += ['seated_at' => now(), 'table_label' => $table ?: $r->table_label];
            }
            if ($to === 'cancelled') {
                $patch['cancel_reason'] = mb_substr($reason, 0, 255);
            }
            if ($to === 'confirmed' && $r->deposit_status === 'due' && ! $r->deposit_due_at) {
                $patch['deposit_due_at'] = now()->addHours((int) (($r->deposit_terms['hold_hours'] ?? 24)));       // the hold starts when it is confirmed
            }
            $r->update($patch);
            Audit::record('reservation.'.$to, 'reservation', $r->id, $before, ['status' => $to, 'table' => $table ?: null], $reason ?: null, $r->site_id, $actor);
            if (in_array($to, ['cancelled', 'no_show'], true)) {
                app(ReservationDeposits::class)->settleOnEnd($r, $to, $actor !== null);                      // staff cancelling is the house: refundable
            }
            if ($r->source === 'online' && in_array($to, ['confirmed', 'cancelled'], true)) {
                app(GuestMessageService::class)->queue($r->refresh(), $to === 'confirmed' ? 'confirmation' : 'cancelled');
            }

            return $r;
        });
    }

    /** A system or guest action (no signed-in user): cancel with a reason, through the same state machine. */
    public function cancelBy(Reservation $r, string $reason): Reservation
    {
        return $this->transition($r, 'cancelled', $reason, null, null);
    }

    /** From a till: seat a reservation. A repeat (the till retried) is answered, not an error. */
    public function seatFromPos(Site $site, string $number, ?string $table): array
    {
        $r = Reservation::where('site_id', $site->id)->where('number', trim($number))->first();
        if (! $r) {
            throw new ApiError('No such reservation at this site.', 'NOT_FOUND', 404);
        }
        if ($r->status === 'seated') {
            return ['number' => $r->number, 'status' => 'seated', 'repeat' => true];
        }
        $r = $this->transition($r, 'seated', null, $table, null);

        return ['number' => $r->number, 'status' => $r->status, 'repeat' => false];
    }

    // ------------------------------------------------------------ views

    /** The month as days, each with its events and reservations (site-local dates). */
    public function calendar(User $by, string $month, ?int $siteId): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            self::fail('month', 'Choose a month.');
        }
        $ids = $by->siteIds();
        $sites = Site::when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->when($siteId, fn ($q) => $q->where('id', $siteId))->get()->keyBy('id');
        $days = [];
        $first = Carbon::parse($month.'-01');
        for ($d = $first->copy(); $d->month === $first->month; $d->addDay()) {
            $days[$d->toDateString()] = ['events' => [], 'reservations' => 0, 'guests' => 0];
        }
        $from = $first->copy()->subDay()->utc();
        $to = $first->copy()->endOfMonth()->addDay()->utc();
        $local = fn ($ts, $sid) => Carbon::parse($ts)->setTimezone($sites[$sid]->timezone ?: config('app.timezone'))->toDateString();
        foreach (Event::whereIn('site_id', $sites->keys())->whereNotIn('status', ['cancelled'])->where('starts_at', '>=', $from)->where('starts_at', '<', $to)->orderBy('starts_at')->get() as $e) {
            $k = $local($e->starts_at, $e->site_id);
            isset($days[$k]) && $days[$k]['events'][] = $e;
        }
        foreach (Reservation::whereIn('site_id', $sites->keys())->whereIn('status', self::ACTIVE)->where('starts_at', '>=', $from)->where('starts_at', '<', $to)->get() as $r) {
            $k = $local($r->starts_at, $r->site_id);
            if (isset($days[$k])) {
                $days[$k]['reservations']++;
                $days[$k]['guests'] += $r->party_size;
            }
        }

        return $days;
    }

    /**
     * Everything in a date range as plain items in site-local time, for the day, week and month calendar views.
     * $f may hold: statuses[], kinds[], venues[], reservations (bool, default true).
     * Returns a list of ['type' => event|reservation, 'id', 'title', 'kind', 'status', 'start', 'end', 'guests', 'venue', 'site', 'who', 'ref'], sorted by start.
     */
    public function schedule(User $by, Carbon $fromDate, Carbon $toDate, ?int $siteId, array $f = []): array
    {
        $ids = $by->siteIds();
        $sites = Site::when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->when($siteId, fn ($q) => $q->where('id', $siteId))->get()->keyBy('id');
        if ($sites->isEmpty()) {
            return [];
        }
        $from = $fromDate->copy()->startOfDay()->subDay()->utc();
        $to = $toDate->copy()->endOfDay()->addDay()->utc();
        $tz = fn ($sid) => $sites[$sid]->timezone ?: config('app.timezone');
        $lo = $fromDate->copy()->startOfDay();
        $hi = $toDate->copy()->endOfDay();
        $inRange = fn (Carbon $c) => $c->between($lo->copy()->shiftTimezone($c->getTimezone()), $hi->copy()->shiftTimezone($c->getTimezone()));
        $statuses = array_values(array_filter((array) ($f['statuses'] ?? [])));
        $kinds = array_values(array_filter((array) ($f['kinds'] ?? [])));
        $venues = array_map('intval', array_filter((array) ($f['venues'] ?? [])));
        $venueNames = Venue::whereIn('site_id', $sites->keys())->pluck('name', 'id');
        $out = [];
        $custNames = Customer::pluck('display_name', 'id');
        $events = Event::whereIn('site_id', $sites->keys())->where('status', '!=', 'cancelled')->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))->when($kinds, fn ($q) => $q->whereIn('kind', $kinds))->when($venues, fn ($q) => $q->whereIn('venue_id', $venues))->orderBy('starts_at')->get();
        foreach ($events as $e) {
            $st = Carbon::parse($e->starts_at)->setTimezone($tz($e->site_id));
            if (! $inRange($st)) {
                continue;
            }
            $out[] = ['type' => 'event', 'id' => $e->id, 'title' => $e->name, 'kind' => $e->kind, 'status' => $e->status, 'start' => $st, 'end' => Carbon::parse($e->ends_at)->setTimezone($tz($e->site_id)),
                'guests' => (int) ($e->guests_final ?: ($e->guests_guaranteed ?: $e->guests_expected)), 'venue' => $venueNames[$e->venue_id] ?? '', 'site' => $sites[$e->site_id]->code, 'who' => $custNames[$e->customer_id] ?? '', 'ref' => $e->number];
        }
        if (($f['reservations'] ?? true) && ! $kinds) {
            $res = Reservation::whereIn('site_id', $sites->keys())->whereIn('status', $statuses ? array_intersect($statuses, self::ACTIVE) ?: ['-'] : self::ACTIVE)->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
                ->when($venues, fn ($q) => $q->whereIn('venue_id', $venues))->orderBy('starts_at')->get();
            foreach ($res as $r) {
                $st = Carbon::parse($r->starts_at)->setTimezone($tz($r->site_id));
                if (! $inRange($st)) {
                    continue;
                }
                $out[] = ['type' => 'reservation', 'id' => $r->id, 'title' => $r->guest_name, 'kind' => 'table', 'status' => $r->status, 'start' => $st, 'end' => $st->copy()->addMinutes($r->duration_min ?: 90),
                    'guests' => (int) $r->party_size, 'venue' => $venueNames[$r->venue_id] ?? '', 'site' => $sites[$r->site_id]->code, 'who' => $r->table_label ? 'Table '.$r->table_label : '', 'ref' => $r->number];
            }
        }
        usort($out, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $out;
    }

    public function csvReservations($rows): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['Number', 'Site', 'Guest', 'Phone', 'Party', 'Starts (UTC)', 'Minutes', 'Venue', 'Table', 'Status', 'Notes']);
        $sites = Site::pluck('code', 'id');
        $venues = Venue::pluck('name', 'id');
        foreach ($rows as $r) {
            fputcsv($f, [$r->number, $sites[$r->site_id] ?? '', self::safe($r->guest_name), self::safe($r->phone), $r->party_size, $r->starts_at->utc()->format('Y-m-d H:i'), $r->duration_min, $venues[$r->venue_id] ?? '', self::safe($r->table_label), $r->status, self::safe($r->notes)]);
        }
        rewind($f);

        return stream_get_contents($f);
    }

    /** A cell that starts with = + - @ would run as a formula in a spreadsheet. */
    public static function safe(?string $v): string
    {
        $v = (string) $v;

        return $v !== '' && str_contains('=+-@', $v[0]) ? "'".$v : $v;
    }
}
