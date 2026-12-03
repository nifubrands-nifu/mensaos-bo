<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

/** Smart Ops: the Owner app's live view of the POS floor and its sensitive operations. Read-only; the till sends, this only reads. */
class SmartOps
{
    public const KINDS = ['void' => 'Voids', 'void_item' => 'Items removed after sending', 'void_bill' => 'Voided bills', 'reprint' => 'Reprints', 'refund' => 'Refunds', 'no_sale' => 'No-sale drawer opens',
        'till_shortage' => 'Till shortages', 'closed_unpaid' => 'Closed unpaid', 'discount' => 'Discounts', 'transfer' => 'Transfers', 'merge' => 'Merges', 'price_change' => 'Price changes',
        'weight_change' => 'Weight changes', 'service_charge' => 'Service charge changes', 'denied' => 'Refused actions'];

    public const DEFAULTS = ['enabled' => false, 'stale_minutes' => 3, 'long_open_minutes' => 120, 'hide_kinds' => ['merge', 'denied']];

    /** @return array{enabled: bool, stale_minutes: int, long_open_minutes: int, hide_kinds: list<string>} */
    public static function settings(): array
    {
        $s = Setting::get('plugin.smart_ops');

        return array_merge(self::DEFAULTS, is_array($s) ? $s : []);
    }

    public static function enabled(): bool
    {
        return (bool) self::settings()['enabled'];
    }

    /** Live floor per site: the freshest till snapshot of each, with how old it is. @param iterable<Site> $sites */
    public function live(iterable $sites): array
    {
        $cfg = self::settings();
        $out = [];
        foreach ($sites as $site) {
            $snaps = DB::table('smart_ops_snapshots')->where('site_id', $site->id)->orderByDesc('captured_at')->get();
            $snap = $snaps->first();
            $data = $snap ? json_decode((string) $snap->payload, true) : null;
            $age = $snap?->captured_at ? (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($snap->captured_at)) : null;
            $out[] = ['site' => ['id' => $site->id, 'name' => $site->name], 'available' => (bool) $data, 'age_seconds' => $age, 'stale' => $age === null || $age > $cfg['stale_minutes'] * 60,
                'captured_at' => $snap?->captured_at, 'kpis' => $data['kpis'] ?? null, 'sections' => $data['sections'] ?? [], 'orders' => $data['orders'] ?? [], 'waiters' => $data['waiters'] ?? [],
                'long_open' => array_values(array_filter($data['orders'] ?? [], fn ($o) => ($o['minutes_open'] ?? 0) >= $cfg['long_open_minutes']))];
        }

        return $out;
    }

    /** @param list<int> $siteIds @return array<string, mixed> */
    public function events(array $siteIds, int $days, ?string $kind, ?string $severity): array
    {
        $cfg = self::settings();
        $from = now()->subDays(max(1, min(90, $days)) - 1)->toDateString();
        $q = DB::table('smart_ops_events')->whereIn('site_id', $siteIds)->where('business_date', '>=', $from);
        $base = (clone $q)->when($cfg['hide_kinds'], fn ($x) => $x->whereNotIn('kind', $cfg['hide_kinds']));
        $summary = (clone $base)->selectRaw('kind, count(*) n, sum(coalesce(amount_cents,0)) cents')->groupBy('kind')->get()->map(fn ($r) => ['kind' => $r->kind, 'label' => self::KINDS[$r->kind] ?? $r->kind, 'count' => (int) $r->n, 'cents' => (int) $r->cents])->sortByDesc('count')->values();
        $byPerson = (clone $base)->whereIn('severity', ['high', 'medium'])->whereNotNull('actor')->selectRaw('actor, count(*) n')->groupBy('actor')->orderByDesc('n')->limit(8)->get()->map(fn ($r) => ['name' => $r->actor, 'count' => (int) $r->n])->all();
        $rows = (clone $base)->when($kind, fn ($x) => $x->where('kind', $kind))->when($severity, fn ($x) => $x->where('severity', $severity))->orderByDesc('occurred_at')->limit(100)->get()
            ->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'severity' => $r->severity, 'title' => $r->title, 'place' => $r->place, 'order' => $r->pos_order_id, 'waiter' => $r->waiter, 'actor' => $r->actor, 'authorised_by' => $r->authorised_by,
                'reason' => $r->reason, 'amount_cents' => $r->amount_cents, 'at' => (string) $r->occurred_at, 'site_id' => $r->site_id])->all();

        return ['from' => $from, 'to' => now()->toDateString(), 'summary' => $summary, 'by_person' => $byPerson, 'events' => $rows, 'high_today' => (int) (clone $base)->where('severity', 'high')->where('business_date', now()->toDateString())->count()];
    }
}
