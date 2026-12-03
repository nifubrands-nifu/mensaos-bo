<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Site;
use App\Models\User;
use App\Models\Venue;
use App\Models\WaitlistEntry;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * Guests waiting for a table. An entry is waiting, then optionally notified (staff told the guest their table is ready), then seated or left.
 * Seating makes a real reservation for now and seats it through the normal rules, so capacity and tables are checked the same way.
 */
class WaitlistService
{
    public const STATUSES = ['waiting' => 'Waiting', 'notified' => 'Notified', 'seated' => 'Seated', 'left' => 'Left'];

    public const OPEN = ['waiting', 'notified'];

    public function add(User $by, array $in): WaitlistEntry
    {
        BookingService::need($by, 'bookings.manage');
        $siteId = (int) ($in['site_id'] ?? 0);
        if (! $siteId || ! Site::whereKey($siteId)->exists()) {
            BookingService::fail('site_id', 'Choose the site.');
        }
        BookingService::scope($by, $siteId);
        $name = trim((string) ($in['guest_name'] ?? '')) ?: 'Guest';
        if (mb_strlen($name) > 100) {
            BookingService::fail('guest_name', 'The name is too long.');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && ! preg_match('/^[0-9+() \-]{5,40}$/', $phone)) {
            BookingService::fail('phone', 'Enter a phone number.');
        }
        $party = $in['party_size'] ?? null;
        if (! is_numeric($party) || (int) $party < 1 || (int) $party > BookingService::setting('bq_max_party')) {
            BookingService::fail('party_size', 'Enter the number of guests.');
        }
        $quoted = trim((string) ($in['quoted_minutes'] ?? ''));
        if ($quoted !== '' && (! ctype_digit($quoted) || (int) $quoted > 480)) {
            BookingService::fail('quoted_minutes', 'The quoted wait is 0 to 480 minutes.');
        }
        $venueId = ($in['venue_id'] ?? '') === '' ? null : (int) $in['venue_id'];
        if ($venueId && ! Venue::where('id', $venueId)->where('site_id', $siteId)->where('is_active', true)->exists()) {
            BookingService::fail('venue_id', 'Choose a venue at this site.');
        }
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 255) {
            BookingService::fail('notes', 'Notes can be up to 255 characters.');
        }
        $e = WaitlistEntry::create(['site_id' => $siteId, 'venue_id' => $venueId, 'guest_name' => $name, 'phone' => $phone ?: null, 'party_size' => (int) $party, 'quoted_minutes' => $quoted === '' ? null : (int) $quoted,
            'notes' => $notes ?: null, 'created_by' => $by->id]);
        Audit::record('waitlist.add', 'waitlist', $e->id, null, ['party' => $e->party_size, 'name' => $name], null, $siteId);

        return $e;
    }

    /** @param array<string, mixed> $in table_id, venue_id, force (for seat) */
    public function act(User $by, WaitlistEntry $e, string $action, array $in = []): WaitlistEntry
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $e->site_id);
        if (! in_array($action, ['notify', 'seat', 'left'], true)) {
            BookingService::fail('action', 'Unknown action.');
        }

        return DB::transaction(function () use ($by, $e, $action, $in) {
            $e = WaitlistEntry::lockForUpdate()->findOrFail($e->id);
            if (! in_array($e->status, self::OPEN, true)) {
                throw new ApiError('This guest is already '.$e->status.'.', 'BAD_STATE', 409);
            }
            if ($action === 'notify') {
                $e->update(['status' => 'notified', 'notified_at' => now()]);
            } elseif ($action === 'left') {
                $e->update(['status' => 'left', 'closed_at' => now()]);
            } else {
                $site = Site::findOrFail($e->site_id);
                $tz = $site->timezone ?: config('app.timezone');
                $venueId = ($in['venue_id'] ?? '') !== '' ? (int) $in['venue_id'] : $e->venue_id;
                $book = app(BookingService::class);
                $r = $book->create($by, ['site_id' => $e->site_id, 'venue_id' => $venueId, 'guest_name' => $e->guest_name, 'phone' => $e->phone, 'party_size' => $e->party_size,
                    'date' => now($tz)->format('Y-m-d'), 'time' => now($tz)->format('H:i'), 'notes' => trim('From the waitlist. '.($e->notes ?? ''))]);
                if ($r->status !== 'confirmed') {
                    throw new ApiError('A party this size needs approving first, so it cannot be seated straight from the waitlist.', 'NEEDS_APPROVAL', 409);
                }
                if (($in['table_id'] ?? '') !== '') {
                    app(FloorPlanService::class)->assign($by, $r, (int) $in['table_id'], ! empty($in['force']));
                }
                $book->move($by, $r, 'seated');
                $e->update(['status' => 'seated', 'closed_at' => now(), 'reservation_id' => $r->id]);
            }
            Audit::record('waitlist.'.$action, 'waitlist', $e->id, null, ['status' => $e->status], null, $e->site_id);

            return $e;
        });
    }

    /** @return \Illuminate\Support\Collection<int, WaitlistEntry> */
    public function open(User $by, ?int $siteId = null)
    {
        $ids = $by->siteIds();

        return WaitlistEntry::whereIn('status', self::OPEN)->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderBy('id')->get();
    }
}
