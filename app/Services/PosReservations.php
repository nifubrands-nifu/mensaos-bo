<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the tills tell us about reservations (event `reservation.synced`): a guest arrived, was seated, cancelled, did not come, or a
 * walk-in/phone booking was made at the host stand. Safe to repeat and to receive out of order: a reservation only moves forward
 * (confirmed -> seated -> completed; cancelled and no-show are final), and a stale event never undoes a newer state.
 *
 * ref: the Back Office number (RSV-...) when the till took the booking from us, otherwise "P-<till id>" for one made at the till.
 */
class PosReservations
{
    private const MAP = ['booked' => 'confirmed', 'confirmed' => 'confirmed', 'requested' => 'requested', 'arrived' => 'confirmed', 'seated' => 'seated',
        'completed' => 'completed', 'canceled' => 'cancelled', 'cancelled' => 'cancelled', 'no_show' => 'no_show'];

    private const RANK = ['requested' => 0, 'confirmed' => 1, 'seated' => 2, 'completed' => 3, 'cancelled' => 3, 'no_show' => 3];

    /** @return string what happened: created, updated, stale, unknown */
    public function apply(Site $site, array $p, Carbon $at): string
    {
        $ref = trim((string) ($p['ref'] ?? ''));
        $to = self::MAP[strtolower((string) ($p['status'] ?? ''))] ?? null;
        if ($ref === '' || mb_strlen($ref) > 40 || ! $to) {
            return 'unknown';
        }

        return DB::transaction(function () use ($site, $p, $at, $ref, $to) {
            $r = str_starts_with($ref, 'P-')
                ? Reservation::where('site_id', $site->id)->where('pos_ref', $ref)->lockForUpdate()->first()
                : Reservation::where('site_id', $site->id)->where('number', $ref)->lockForUpdate()->first();
            $arrived = ! empty($p['arrived_at']) ? Carbon::parse($p['arrived_at']) : null;
            $table = isset($p['table']) && $p['table'] !== '' ? mb_substr((string) $p['table'], 0, 30) : null;
            if (! $r) {
                if (! str_starts_with($ref, 'P-')) {
                    return 'unknown';                                                      // a number we never issued
                }
                $r = Reservation::create(['site_id' => $site->id, 'number' => DocumentNumbers::next('RSV', $site->id), 'pos_ref' => $ref, 'source' => 'pos', 'status' => $to,
                    'guest_name' => mb_substr(trim((string) ($p['guest'] ?? 'Guest')) ?: 'Guest', 0, 100), 'phone' => isset($p['phone']) ? mb_substr((string) $p['phone'], 0, 40) : null,
                    'party_size' => max(1, min(500, (int) ($p['party_size'] ?? 1))), 'starts_at' => Carbon::parse($p['starts_at']), 'duration_min' => max(15, min(480, (int) ($p['duration_min'] ?? 90))),
                    'table_label' => $table, 'notes' => isset($p['notes']) ? mb_substr((string) $p['notes'], 0, 255) : null, 'arrived_at' => $arrived,
                    'seated_at' => $to === 'seated' || $to === 'completed' ? ($p['seated_at'] ?? $at) : null, 'cancel_reason' => in_array($to, ['cancelled', 'no_show'], true) ? mb_substr((string) ($p['cancel_reason'] ?? 'Recorded at the till'), 0, 255) : null]);
                Audit::record('reservation.create', 'reservation', $r->id, null, ['number' => $r->number, 'status' => $to, 'source' => 'pos'], null, $site->id, null);

                return 'created';
            }
            $patch = [];
            if ($arrived && ! $r->arrived_at) {
                $patch['arrived_at'] = $arrived;
            }
            if ($table && $r->table_label !== $table && self::RANK[$r->status] <= self::RANK[$to]) {
                $patch['table_label'] = $table;
            }
            $terminal = in_array($r->status, ['completed', 'cancelled', 'no_show'], true);
            if ($r->status !== $to && ! $terminal && self::RANK[$to] > self::RANK[$r->status]) {
                $patch['status'] = $to;
                if ($to === 'seated') {
                    $patch['seated_at'] = $p['seated_at'] ?? $at;
                }
                if (in_array($to, ['cancelled', 'no_show'], true)) {
                    $patch['cancel_reason'] = mb_substr((string) ($p['cancel_reason'] ?? 'Recorded at the till'), 0, 255);
                }
            }
            if (! $patch) {
                return 'stale';
            }
            $before = $r->only(['status', 'table_label', 'arrived_at']);
            $r->update($patch);
            if (in_array($patch['status'] ?? '', ['cancelled', 'no_show'], true)) {
                app(ReservationDeposits::class)->settleOnEnd($r, $patch['status'], true);                   // decided at the till: the house
            }
            Audit::record('reservation.pos_'.($patch['status'] ?? 'update'), 'reservation', $r->id, $before, $patch, null, $site->id, null);

            return 'updated';
        });
    }
}
