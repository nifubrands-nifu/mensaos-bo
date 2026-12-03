<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the host stand and the banquet orders need from us: today's and tomorrow's reservations (with the guest's phone, so the host can ring a late guest) and the coming events. No money leaves. */
class BookingSyncController extends Controller
{
    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    /** GET bookings?have=<checksum> */
    public function feed(Request $r): JsonResponse
    {
        $site = $this->site($r);
        $tz = $site->timezone ?: config('app.timezone');
        $from = now()->setTimezone($tz)->startOfDay()->utc();
        $venues = Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'kind', 'seated_capacity']);
        $res = Reservation::where('site_id', $site->id)->where('starts_at', '>=', $from)->where('starts_at', '<', $from->copy()->addDays(2))
            ->where(fn ($q) => $q->whereIn('status', ['requested', 'confirmed', 'seated'])
                ->orWhere(fn ($q2) => $q2->whereIn('status', ['cancelled', 'no_show', 'completed'])->where('updated_at', '>=', now()->subDays(2))))   // so a till learns of a cancellation
            ->orderBy('starts_at')->get();
        $events = Event::where('site_id', $site->id)->where('status', 'confirmed')->where('ends_at', '>=', now())->where('starts_at', '<', $from->copy()->addDays(15))->orderBy('starts_at')->get();
        $names = Customer::whereIn('id', $events->pluck('customer_id'))->get(['id', 'number', 'display_name'])->keyBy('id');
        $v = $venues->pluck('name', 'id');
        $money = \App\Models\DepositEntry::whereIn('reservation_id', $res->pluck('id'))->whereIn('type', ['received', 'refund', 'forfeit'])->orderBy('id')->get()->groupBy('reservation_id');
        $payload = [
            'order_type' => 'banquet',
            'venues' => $venues->map(fn ($x) => ['id' => $x->id, 'name' => $x->name, 'kind' => $x->kind, 'seats' => $x->seated_capacity])->all(),
            'reservations' => $res->map(fn ($x) => ['number' => $x->number, 'guest' => $x->guest_name, 'party_size' => $x->party_size, 'starts_at' => $x->starts_at->utc()->toIso8601String(), 'venue' => $v[$x->venue_id] ?? null, 'table' => $x->table_label, 'status' => $x->status, 'notes' => $x->notes,
                'phone' => $x->phone, 'duration_min' => $x->duration_min, 'source' => $x->source, 'pos_ref' => $x->pos_ref, 'arrived_at' => $x->arrived_at?->utc()->toIso8601String(), 'seated_at' => $x->seated_at?->utc()->toIso8601String(),
                'deposit_status' => $x->deposit_status, 'deposit_cents' => (int) $x->deposit_cents, 'deposit_due_at' => $x->deposit_due_at?->utc()->toIso8601String(), 'deposit_held_cents' => \App\Services\ReservationDeposits::held($x),
                'deposit_entries' => ($money[$x->id] ?? collect())->map(fn ($e) => ['id' => $e->id, 'type' => $e->type, 'amount_cents' => (int) $e->amount_cents, 'method' => $e->method])->values()->all()])->all(),
            'events' => $events->map(fn ($x) => ['number' => $x->number, 'name' => $x->name, 'kind' => $x->kind, 'venue' => $v[$x->venue_id] ?? null, 'starts_at' => $x->starts_at->utc()->toIso8601String(), 'ends_at' => $x->ends_at->utc()->toIso8601String(),
                'guests' => (int) ($x->guests_guaranteed ?: $x->guests_expected), 'customer' => $names[$x->customer_id]->number ?? null, 'customer_name' => $names[$x->customer_id]->display_name ?? null, 'dietary_notes' => $x->dietary_notes])->all(),
        ];
        $sum = md5(json_encode($payload));
        if ($r->query('have') !== null && hash_equals($sum, (string) $r->query('have'))) {
            return response()->json(['ok' => true, 'up_to_date' => true, 'checksum' => $sum]);
        }

        return response()->json(['ok' => true, 'up_to_date' => false, 'checksum' => $sum, 'server_time' => now()->toIso8601String()] + $payload);
    }

    /** POST floor {sections: [{code, name, tables: [{label, shape, x, y, seats}]}]}: the till's real floor plan, which online booking then uses. */
    public function floor(Request $r): JsonResponse
    {
        $in = $r->validate(['sections' => ['required', 'array', 'max:50']]);

        return response()->json(['ok' => true, 'tables' => \App\Services\FloorMirror::fromPos($this->site($r), $in['sections'])]);
    }

    /** POST reservations/seat {number, table?}; seating twice answers with repeat: true. */
    public function seat(Request $r, BookingService $svc): JsonResponse
    {
        $in = $r->validate(['number' => ['required', 'string', 'max:30'], 'table' => ['nullable', 'string', 'max:30']]);

        return response()->json(['ok' => true] + $svc->seatFromPos($this->site($r), $in['number'], $in['table'] ?? null));
    }
}
