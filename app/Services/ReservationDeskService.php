<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What the reservation desk screens show: the day's numbers, a venue timeline, analytics and the activity trail. Read-only. */
class ReservationDeskService
{
    public const RANGES = ['upcoming' => 'Upcoming', 'today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'month' => 'This month'];

    /** @return array{0: ?Carbon, 1: ?Carbon} UTC bounds for a named range, in the application's timezone; null for "upcoming" */
    public static function bounds(string $range): array
    {
        $now = now();

        return match ($range) {
            'today' => [$now->copy()->startOfDay()->utc(), $now->copy()->endOfDay()->utc()],
            'yesterday' => [$now->copy()->subDay()->startOfDay()->utc(), $now->copy()->subDay()->endOfDay()->utc()],
            'week' => [$now->copy()->startOfWeek()->utc(), $now->copy()->endOfWeek()->utc()],
            'month' => [$now->copy()->startOfMonth()->utc(), $now->copy()->endOfMonth()->utc()],
            default => [null, null],
        };
    }

    private function base(User $u, ?int $siteId)
    {
        $ids = $u->siteIds();

        return Reservation::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId, fn ($q) => $q->where('site_id', $siteId));
    }

    /** @return array{today: int, lunch: int, dinner: int, requests: int, seated: int} */
    public function today(User $u, ?int $siteId = null): array
    {
        [$from, $to] = self::bounds('today');
        $rows = $this->base($u, $siteId)->whereBetween('starts_at', [$from, $to])->whereNotIn('status', ['cancelled', 'no_show'])->get();
        $local = fn (Reservation $r) => $r->starts_at->copy()->setTimezone(config('app.timezone'))->hour;

        return ['today' => $rows->count(), 'lunch' => (int) $rows->filter(fn ($r) => $local($r) < 16)->sum('party_size'), 'dinner' => (int) $rows->filter(fn ($r) => $local($r) >= 16)->sum('party_size'),
            'requests' => $this->base($u, $siteId)->where('status', 'requested')->where('starts_at', '>=', now()->subDay())->count(), 'seated' => $rows->where('status', 'seated')->count()];
    }

    /**
     * One day, one site: every active venue with its reservations and banquets, positioned by the site's own clock.
     *
     * @return array{tz: string, from: Carbon, rows: list<array{venue: ?Venue, items: list<array<string, mixed>>}>, startHour: int, endHour: int}
     */
    public function timeline(User $u, Site $site, string $date): array
    {
        BookingService::scope($u, $site->id);
        $tz = $site->timezone ?: config('app.timezone');
        $day = Carbon::createFromFormat('!Y-m-d', $date, $tz);
        $from = $day->copy()->utc();
        $to = $day->copy()->addDay()->utc();
        $res = Reservation::where('site_id', $site->id)->where('starts_at', '>=', $from->copy()->subHours(8))->where('starts_at', '<', $to)->whereNotIn('status', ['cancelled'])->orderBy('starts_at')->get()
            ->filter(fn ($r) => $r->starts_at->copy()->addMinutes($r->duration_min) > $from);
        $events = Event::where('site_id', $site->id)->whereIn('status', ['quoted', 'confirmed', 'completed'])->where('starts_at', '<', $to)->where('ends_at', '>', $from)->get();
        $venues = Venue::where('site_id', $site->id)->where('is_active', true)->orderBy('name')->get();
        $startHour = 8;
        $endHour = 24;
        $pos = function (Carbon $s, Carbon $e) use ($day, $tz, $startHour, $endHour) {
            $span = ($endHour - $startHour) * 60;
            $a = max(0, $day->diffInMinutes($s->copy()->setTimezone($tz), false) - $startHour * 60);
            $b = min($span, $day->diffInMinutes($e->copy()->setTimezone($tz), false) - $startHour * 60);

            return [round($a / $span * 100, 2), max(1.5, round(($b - $a) / $span * 100, 2))];
        };
        $rows = [];
        foreach ($venues->concat([null]) as $v) {
            $items = [];
            foreach ($res->filter(fn ($r) => ($r->venue_id ?: null) === ($v?->id)) as $r) {
                [$left, $width] = $pos($r->starts_at, $r->starts_at->copy()->addMinutes($r->duration_min));
                $items[] = ['kind' => 'reservation', 'id' => $r->id, 'label' => $r->party_size.' '.$r->guest_name, 'title' => $r->number.' · '.$r->starts_at->copy()->setTimezone($tz)->format('H:i').' · '.BookingService::STATUSES[$r->status], 'status' => $r->status, 'left' => $left, 'width' => $width];
            }
            if ($v) {
                foreach ($events->where('venue_id', $v->id) as $e) {
                    [$left, $width] = $pos($e->starts_at, $e->ends_at);
                    $items[] = ['kind' => 'event', 'id' => $e->id, 'label' => $e->name, 'title' => $e->number.' · '.$e->guests_expected.' guests', 'status' => $e->status, 'left' => $left, 'width' => $width];
                }
            }
            if ($v || $items) {
                $rows[] = ['venue' => $v, 'items' => $items];
            }
        }

        return ['tz' => $tz, 'from' => $day, 'rows' => $rows, 'startHour' => $startHour, 'endHour' => $endHour, 'covers' => $res->whereIn('status', BookingService::ACTIVE)->sum('party_size'), 'count' => $res->count()];
    }

    /**
     * Bookings taken in a period, cancellations and no-shows included, as the screen says. A returning guest is one whose phone number appears on an earlier booking.
     *
     * @return array<string, mixed>
     */
    public function analytics(User $u, Carbon $from, Carbon $to, ?int $siteId = null): array
    {
        $rows = $this->base($u, $siteId)->whereBetween('starts_at', [$from->copy()->utc(), $to->copy()->utc()])->get();
        $n = $rows->count();
        $pct = fn (int $x) => $n ? round($x / $n * 100, 2) : 0.0;
        $phones = $rows->pluck('phone')->filter()->unique();
        $earlier = $phones->isEmpty() ? collect() : $this->base($u, $siteId)->whereIn('phone', $phones->all())->where('starts_at', '<', $from->copy()->utc())->pluck('phone')->unique();
        $withPhone = $rows->filter(fn ($r) => $r->phone);
        $returning = $withPhone->filter(fn ($r) => $earlier->contains($r->phone) || $withPhone->where('phone', $r->phone)->where('starts_at', '<', $r->starts_at)->isNotEmpty())->count();
        $days = $rows->groupBy(fn ($r) => $r->starts_at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d'))->map(fn (Collection $g) => $g->countBy('source')->all())->sortKeys();

        return ['total' => $n, 'cancelled' => $pct($rows->where('status', 'cancelled')->count()), 'no_show' => $pct($rows->where('status', 'no_show')->count()), 'avg_party' => $n ? round($rows->avg('party_size'), 1) : 0,
            'returning' => $withPhone->count() ? round($returning / $withPhone->count() * 100, 2) : 0.0, 'guests' => (int) $rows->sum('party_size'), 'days' => $days->all(),
            'sources' => $rows->countBy('source')->all()];
    }

    /** @return Collection<int, AuditEntry> recent changes to reservations the user can see */
    public function activity(User $u, ?int $siteId = null, int $days = 30, int $limit = 150)
    {
        $ids = $u->siteIds();

        return AuditEntry::where('entity_type', 'reservation')->where('created_at', '>=', now()->subDays($days))
            ->when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('site_id', $ids)->orWhereNull('site_id')))->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderByDesc('id')->limit($limit)->get();
    }
}
