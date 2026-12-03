<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueTable;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The tables of a venue and where they sit on its floor plan, and which reservation holds which table.
 *
 * A table is free, reserved (a booking is due around that time) or occupied (a guest is seated). One table cannot hold two live reservations
 * whose stays overlap, and a party bigger than the table's seats needs force (tables pushed together). Laying out the plan needs bookings.setup;
 * giving a reservation a table needs bookings.manage.
 */
class FloorPlanService
{
    public const SHAPES = ['square' => 'Square', 'round' => 'Round'];

    private function fail(string $field, string $msg): never
    {
        BookingService::fail($field, $msg);
    }

    private function venueFor(User $by, int $venueId, string $perm): Venue
    {
        BookingService::need($by, $perm);
        $v = Venue::find($venueId) ?? $this->fail('venue_id', 'Choose a venue.');
        BookingService::scope($by, $v->site_id);

        return $v;
    }

    private function unlocked(Venue $v): void
    {
        if (FloorMirror::locked($v)) {
            throw new ApiError('This area is the restaurant\'s POS floor plan, so its tables are laid out on the POS. Change them there and they appear here.', 'LAYOUT_FROM_POS', 409);
        }
    }

    private function tableFor(User $by, VenueTable $t, string $perm): VenueTable
    {
        $this->venueFor($by, $t->venue_id, $perm);

        return $t;
    }

    private function pct(mixed $v, string $field): float
    {
        if (! is_numeric($v) || $v < 0 || $v > 100) {
            $this->fail($field, 'The position must be between 0 and 100.');
        }

        return round((float) $v, 2);
    }

    public function saveTable(User $by, ?VenueTable $t, array $in): VenueTable
    {
        $venue = $this->venueFor($by, $t?->venue_id ?? (int) ($in['venue_id'] ?? 0), 'bookings.setup');
        $this->unlocked($venue);
        $label = trim((string) ($in['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 30) {
            $this->fail('label', 'Enter the table name (up to 30 characters).');
        }
        if (VenueTable::where('venue_id', $venue->id)->where('label', $label)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->exists()) {
            $this->fail('label', 'This venue already has a table called '.$label.'.');
        }
        $seats = $in['seats'] ?? null;
        if (! is_numeric($seats) || (int) $seats < 1 || (int) $seats > 60) {
            $this->fail('seats', 'Seats are 1 to 60.');
        }
        $shape = (string) ($in['shape'] ?? 'square');
        if (! isset(self::SHAPES[$shape])) {
            $this->fail('shape', 'Choose square or round.');
        }
        $data = ['label' => $label, 'seats' => (int) $seats, 'shape' => $shape];
        if (! $t) {
            $n = VenueTable::where('venue_id', $venue->id)->count();
            $data += ['venue_id' => $venue->id, 'x' => $this->pct($in['x'] ?? (12 + ($n % 6) * 15), 'x'), 'y' => $this->pct($in['y'] ?? (15 + intdiv($n, 6) * 22), 'y')];
        }
        if ($t && array_key_exists('is_active', $in)) {
            $data['is_active'] = (bool) $in['is_active'];
        }
        $saved = $t ? tap($t)->update($data) : VenueTable::create($data);
        Audit::record($t ? 'table.update' : 'table.create', 'venue_table', $saved->id, null, $data, null, $venue->site_id);

        return $saved;
    }

    public function moveTable(User $by, VenueTable $t, mixed $x, mixed $y): VenueTable
    {
        $this->unlocked($this->venueFor($by, $t->venue_id, 'bookings.setup'));
        $t->update(['x' => $this->pct($x, 'x'), 'y' => $this->pct($y, 'y')]);

        return $t;
    }

    public function deleteTable(User $by, VenueTable $t): void
    {
        $v = $this->tableFor($by, $t, 'bookings.setup');
        $this->unlocked(Venue::findOrFail($t->venue_id));
        if (Reservation::where('table_id', $t->id)->whereIn('status', BookingService::ACTIVE)->where('starts_at', '>=', now()->subHours(8))->exists()) {
            throw new ApiError('Live reservations still hold '.$t->label.'. Move them first, or turn the table off.', 'IN_USE', 409);
        }
        Audit::record('table.delete', 'venue_table', $t->id, ['label' => $t->label], null, null, $v->site_id);
        $t->delete();
    }

    /**
     * Every active table of a venue at a moment.
     *
     * @return list<array{table: VenueTable, state: string, reservation: ?Reservation}>
     */
    public function snapshot(User $by, Venue $venue, Carbon $at): array
    {
        BookingService::scope($by, $venue->site_id);
        $live = Reservation::where('venue_id', $venue->id)->whereNotNull('table_id')->whereIn('status', BookingService::ACTIVE)->where('starts_at', '<=', $at)->where('starts_at', '>', $at->copy()->subMinutes(480))->orderBy('starts_at')->get()
            ->filter(fn (Reservation $r) => $r->starts_at->copy()->addMinutes($r->duration_min) > $at)->groupBy('table_id');
        $out = [];
        foreach (VenueTable::where('venue_id', $venue->id)->where('is_active', true)->orderBy('label')->get() as $t) {
            $r = $live->get($t->id)?->sortByDesc(fn ($x) => $x->status === 'seated')->first();
            $out[] = ['table' => $t, 'state' => $r ? ($r->status === 'seated' ? 'occupied' : 'reserved') : 'free', 'reservation' => $r];
        }

        return $out;
    }

    /**
     * Tables of a venue that are taken during a stay, with who holds each: [table id => reservation number].
     * Counts both the main table of a reservation and the extra tables pushed together.
     */
    public function busy(int $venueId, Carbon $start, int $minutes): array
    {
        $end = $start->copy()->addMinutes($minutes);
        $out = [];
        $live = Reservation::where('venue_id', $venueId)->whereIn('status', BookingService::ACTIVE)->where('starts_at', '<', $end)->where('starts_at', '>', $start->copy()->subMinutes(480))->get()
            ->filter(fn (Reservation $o) => $o->starts_at->copy()->addMinutes($o->duration_min) > $start);
        $extra = DB::table('reservation_tables')->whereIn('reservation_id', $live->pluck('id'))->get()->groupBy('reservation_id');
        foreach ($live as $o) {
            foreach (array_filter(array_merge([$o->table_id], $extra->get($o->id, collect())->pluck("venue_table_id")->all())) as $tid) {
                $out[(int) $tid] = $o->number;
            }
        }

        return $out;
    }

    /** A different live reservation that holds this table during this reservation's stay, if any. */
    public function clash(Reservation $r, int $tableId): ?Reservation
    {
        $end = $r->starts_at->copy()->addMinutes($r->duration_min);

        return Reservation::where(fn ($q) => $q->where('table_id', $tableId)->orWhereIn('id', DB::table('reservation_tables')->where('venue_table_id', $tableId)->select('reservation_id')))->where('id', '!=', $r->id)->whereIn('status', BookingService::ACTIVE)->where('starts_at', '<', $end)->where('starts_at', '>', $r->starts_at->copy()->subMinutes(480))->get()
            ->first(fn (Reservation $o) => $o->starts_at->copy()->addMinutes($o->duration_min) > $r->starts_at);
    }

    /** Give a reservation a table (or take it away with null). */
    public function assign(User $by, Reservation $r, ?int $tableId, bool $force = false): Reservation
    {
        BookingService::need($by, 'bookings.manage');
        BookingService::scope($by, $r->site_id);

        return DB::transaction(function () use ($by, $r, $tableId, $force) {
            $r = Reservation::lockForUpdate()->findOrFail($r->id);
            if (! in_array($r->status, BookingService::ACTIVE, true)) {
                throw new ApiError('Only a live reservation can be given a table.', 'BAD_STATE', 409);
            }
            if ($tableId === null) {
                $r->update(['table_id' => null]);
                Audit::record('reservation.table', 'reservation', $r->id, null, ['table' => null], null, $r->site_id);

                return $r;
            }
            $t = VenueTable::lockForUpdate()->find($tableId);
            if (! $t || ! $t->is_active || ! $r->venue_id || $t->venue_id !== $r->venue_id) {
                $this->fail('table_id', 'Choose a table in this reservation\'s venue (give the reservation a venue first).');
            }
            if ($r->party_size > $t->seats && ! $force) {
                throw new ApiError("{$t->label} seats {$t->seats}; this party is {$r->party_size}. Tick \"push tables together\" to allow it.", 'TOO_SMALL', 422);
            }
            $clash = $this->clash($r, $t->id);
            if ($clash) {
                throw new ApiError("{$t->label} is already held by {$clash->number} ({$clash->guest_name}) at that time.", 'TABLE_BUSY', 409);
            }
            $r->update(['table_id' => $t->id, 'table_label' => $t->label]);
            Audit::record('reservation.table', 'reservation', $r->id, null, ['table' => $t->label], null, $r->site_id);

            return $r;
        });
    }
}
