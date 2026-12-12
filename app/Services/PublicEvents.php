<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Site;
use App\Models\TicketType;
use App\Models\Venue;

/** The events a venue lists for the public: only those it has chosen to list, with tickets on sale online, and still to come. */
class PublicEvents
{
    /** @return list<array<string, mixed>> */
    public static function upcoming(Site $site, ?int $limit = null): array
    {
        $q = Event::where('site_id', $site->id)->where('is_public', true)->where('is_ticketed', true)->where('online_sales', true)
            ->whereIn('status', ['quoted', 'confirmed'])->where('ends_at', '>', now())->orderBy('starts_at');
        $limit && $q->limit($limit);
        $tickets = app(TicketingService::class);
        $tz = $site->timezone ?: 'UTC';
        $out = [];
        foreach ($q->get() as $e) {
            $types = TicketType::where('event_id', $e->id)->where('is_active', true)->get();
            $all = $tickets->eventLeft($e);
            $open = $types->filter(function (TicketType $t) use ($tickets, $all) {
                $left = max(0, $t->capacity - $tickets->sold($t));
                $all === null || $left = min($left, $all);

                return $left > 0 && (! $t->sales_start || $t->sales_start->lte(now())) && (! $t->sales_end || $t->sales_end->gte(now()));
            });
            $out[] = ['id' => $e->id, 'name' => $e->name, 'summary' => (string) $e->public_summary, 'starts' => $e->starts_at->copy()->timezone($tz), 'ends' => $e->ends_at->copy()->timezone($tz),
                'venue' => $e->venue_id ? (string) Venue::whereKey($e->venue_id)->value('name') : '', 'from_cents' => $open->isNotEmpty() ? (int) $open->min('price_cents') : null,
                'sold_out' => $open->isEmpty(), 'cover' => \App\Models\BrandImage::where('owner_type', 'event')->where('owner_id', $e->id)->where('role', 'cover')->value('sha1'),
                'url' => route('tk.form', [$site->code, $e->id])];
        }

        return $out;
    }
}
