<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Models\Website;
use Illuminate\Support\Carbon;

/** What a website shows: the outlet's sellable items with their current prices, grouped by category. */
class OnlineMenuService
{
    private function here(ConfigEntry $r, Site $site): bool
    {
        return empty($r->site_ids) || in_array($site->id, array_map('intval', $r->site_ids), true);
    }

    /** Is a price list running now? (days 1=Mon…7=Sun, from/to time, overnight when to < from) */
    public static function running(array $d, Carbon $now): bool
    {
        $days = array_filter(array_map('trim', explode(',', (string) ($d['days'] ?? ''))));
        if ($days && ! in_array((string) $now->isoWeekday(), $days, true)) {
            return false;
        }
        $from = (string) ($d['starts_at'] ?? '');
        $to = (string) ($d['ends_at'] ?? '');
        if ($from === '' || $to === '') {
            return true;
        }
        $t = $now->format('H:i');

        return $from <= $to ? ($t >= $from && $t < $to) : ($t >= $from || $t < $to);
    }

    /**
     * Prices of every item at a site now: sku => [size => price]; '' is the one price of an item without sizes.
     *
     * @return array<string, array<string, float>>
     */
    public function prices(Site $site, ?Carbon $at = null): array
    {
        $now = ($at ?? now())->copy()->setTimezone($site->timezone ?: 'UTC');
        $lists = ConfigEntry::where('entity', 'price_list')->where('is_active', true)->get()->filter(fn ($l) => $this->here($l, $site))->sortByDesc(fn ($l) => (int) ($l->data['priority'] ?? 0));
        $rows = ConfigEntry::where('entity', 'list_price')->where('is_active', true)->get()->filter(fn ($r) => $this->here($r, $site));
        $by = [];
        foreach ($rows as $r) {
            $by[$r->data['price_list']][mb_strtolower($r->data['sku'])][(string) ($r->data['size'] ?? '')] = (float) $r->data['price'];
        }
        $out = [];
        $running = $lists->filter(fn ($l) => ! ($l->data['is_default'] ?? false) && self::running($l->data ?? [], $now));
        $default = $lists->first(fn ($l) => $l->data['is_default'] ?? false);
        foreach (array_merge($running->all(), $default ? [$default] : []) as $l) {   // highest priority first, then the default list
            foreach ($by[$l->code] ?? [] as $sku => $sizes) {
                $out[$sku] ??= $sizes;
            }
        }
        $ov = ConfigEntry::where('entity', 'price_override')->where('is_active', true)->get()->filter(fn ($r) => $this->here($r, $site))->sortBy(fn ($r) => empty($r->site_ids) ? 0 : 1);
        foreach ($ov as $r) {
            $out[mb_strtolower($r->data['item'])][(string) ($r->data['size'] ?? '')] = (float) $r->data['price'];
        }

        return $out;
    }

    /** @return array{categories: list<array{name: string, items: list<array<string, mixed>>}>, count: int} */
    public function menu(Website $w): array
    {
        $site = $w->site;
        $prices = $this->prices($site);
        $off = ConfigEntry::where('entity', 'item_availability')->where('is_active', true)->get()->filter(fn ($r) => $this->here($r, $site) && ! ($r->data['available'] ?? true))->pluck('data.item')->map(fn ($c) => mb_strtolower($c))->flip();
        $gone = \App\Models\OnlineSoldout::where('site_id', $site->id)->pluck('sku')->map(fn ($c) => mb_strtolower($c))->flip();   // cannot be prepared right now: shown, but not orderable
        $cats = ConfigEntry::where('entity', 'category')->where('is_active', true)->get()->keyBy('code');
        $mods = ConfigEntry::where('entity', 'modifier_group')->where('is_active', true)->get()->keyBy('code');
        $manual = $w->menu && ! $w->menu->auto ? collect($w->menu->items ?? [])->keyBy(fn ($i) => mb_strtolower($i['sku'])) : null;
        $groups = [];
        $n = 0;
        foreach (ConfigEntry::where('entity', 'item')->where('is_active', true)->get()->filter(fn ($i) => $this->here($i, $site))->sortBy(fn ($i) => [(int) ($i->data['position'] ?? 0), mb_strtolower($i->name)]) as $i) {
            $sku = mb_strtolower($i->code);
            $ov = $manual?->get($sku);
            if ($manual && (! $ov || ! empty($ov['hidden']))) {
                continue;
            }
            if (isset($off[$sku]) || empty($prices[$sku])) {
                continue;   // not sold here, or no price to show
            }
            $sizes = $prices[$sku];
            if (! empty($ov['price']) && is_numeric($ov['price'])) {
                $sizes = count($sizes) > 1 ? $sizes : ['' => (float) $ov['price']];
            }
            $catCode = (array) ($i->data['categories'] ?? []);
            $cat = $catCode ? ($cats[$catCode[0]]->name ?? 'Menu') : 'Menu';
            $groups[$cat][] = ['sku' => $sku, 'name' => ($ov['name'] ?? '') !== '' ? $ov['name'] : $i->name, 'description' => ($ov['description'] ?? '') !== '' ? $ov['description'] : (string) ($i->data['description'] ?? ''),
                'image' => ! empty($i->data['image']) ? route('web.image', [$w->slug, $i->data['image']]) : null, 'allergens' => (string) ($i->data['allergens'] ?? ''),
                'sold_out' => isset($gone[$sku]), 'pitch' => (string) ($i->data['pitch'] ?? ''), 'goes_with' => array_values(array_map('mb_strtolower', (array) ($i->data['goes_with'] ?? []))), 'course' => (string) ($i->data['course'] ?? ''),
                'groups' => $this->groupsOf((array) ($i->data['modifier_groups'] ?? []), $mods),
                'sizes' => collect($sizes)->map(fn ($p, $s) => ['size' => (string) $s, 'price' => round($p, 2)])->values()->all()];
            $n++;
        }
        ksort($groups);

        return ['categories' => collect($groups)->map(fn ($items, $name) => ['name' => $name, 'items' => $items])->values()->all(), 'count' => $n];
    }

    /**
     * The choices an item offers: its modifier groups with their options, as the guest sees them.
     *
     * @param  list<string>  $codes
     * @return list<array{code: string, name: string, min: int, max: ?int, options: list<array{name: string, price: float, default: bool}>}>
     */
    private function groupsOf(array $codes, $all): array
    {
        $out = [];
        foreach ($codes as $c) {
            $g = $all[$c] ?? null;
            $opts = $g ? ListText::options($g->data['options'] ?? '') : [];
            if (! $g || ! $opts) {
                continue;
            }
            $max = ($g->data['max_select'] ?? '') !== '' && $g->data['max_select'] !== null ? (int) $g->data['max_select'] : null;
            $out[] = ['code' => $g->code, 'name' => $g->name, 'min' => (int) ($g->data['min_select'] ?? 0), 'max' => $max, 'options' => $opts];
        }

        return $out;
    }

    /** The price of one line, or null when this website does not sell it. */
    public function priceOf(Website $w, string $sku, string $size): ?float
    {
        foreach ($this->menu($w)['categories'] as $c) {
            foreach ($c['items'] as $i) {
                if ($i['sku'] === mb_strtolower($sku)) {
                    foreach ($i['sizes'] as $s) {
                        if (mb_strtolower($s['size']) === mb_strtolower($size)) {
                            return (float) $s['price'];
                        }
                    }
                }
            }
        }

        return null;
    }
}
