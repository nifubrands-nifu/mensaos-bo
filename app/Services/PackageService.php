<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\ConfigPackage;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Canonical;
use Illuminate\Support\Facades\DB;

/**
 * Versioned configuration packages: draft -> approved -> published (-> superseded). A published package is immutable;
 * a rollback publishes an older snapshot as a NEW version, so history only moves forward and completed sales are untouched.
 */
class PackageService
{
    /** Snapshot of the current draft configuration. @return array<string, list<array<string, mixed>>> */
    public function snapshot(): array
    {
        $out = [];
        foreach (array_keys(config('entities')) as $entity) {
            $out[$entity] = ConfigEntry::where('entity', $entity)->orderBy('code')->get()->map->snapshot()->all();
        }

        // The kitchen display's cooking standard for a dish comes from its recipe's technology card (standard and peak minutes).
        $rec = app(\App\Services\RecipeService::class);
        foreach ($out['item'] ?? [] as $i => $row) {
            $v = $rec->versionOn(\App\Services\RecipeService::key($row['code']));
            if ($v && ($v->cook_minutes || $v->cook_minutes_peak)) {
                $out['item'][$i]['data']['cook_minutes'] = $v->cook_minutes;
                $out['item'][$i]['data']['cook_minutes_peak'] = $v->cook_minutes_peak;
            }
        }

        if ($brand = array_values(array_filter([BrandingService::packageRow(), BrandingService::pictureRow()]))) {
            $out['branding'] = $brand;      // the POS sign-in logo and picture (Settings > Logos) ride along with the configuration
        }

        if ($pics = MenuImageService::packageRows($out)) {
            $out['menu_image'] = $pics;     // the pictures the category and item rows point at, once each
        }

        return Canonical::normalize($out);
    }

    /** @return list<string> reasons the configuration cannot be published */
    public function problems(array $entities): array
    {
        $p = [];
        $cur = collect($entities['currency'] ?? [])->where('is_active', true);
        if ($cur->isNotEmpty() && $cur->filter(fn ($c) => $c['data']['is_base'] ?? false)->count() !== 1) {
            $p[] = 'Exactly one active currency must be the base currency.';
        }
        $codes = $cur->pluck('code')->all();
        foreach ($entities['exchange_rate'] ?? [] as $r) {
            foreach (['base', 'quote'] as $k) {
                if (($r['data'][$k] ?? null) && $codes && ! in_array($r['data'][$k], $codes, true)) {
                    $p[] = "Exchange rate {$r['code']} uses {$r['data'][$k]}, which is not an active currency.";
                }
            }
        }
        $taxes = collect($entities['tax'] ?? [])->where('is_active', true);
        foreach ($taxes->groupBy(fn ($t) => json_encode($t['site_ids'])) as $group) {
            if ($group->pluck('data.inclusive')->unique()->count() > 1) {
                $p[] = 'Active taxes for the same sites mix inclusive and exclusive pricing.';
            }
        }
        array_push($p, ...PriceListService::conflicts($entities['price_list'] ?? []));
        $lists = collect($entities['price_list'] ?? [])->pluck('code')->all();
        foreach (collect($entities['list_price'] ?? [])->where('is_active', true) as $r) {
            if (! in_array($r['data']['price_list'] ?? null, $lists, true)) {
                $p[] = "Price {$r['name']} belongs to a price list that does not exist.";
            }
        }
        $cats = collect($entities['category'] ?? [])->where('is_active', true);
        foreach ($cats as $c) {
            if (! empty($c['data']['parent']) && ! $cats->contains('code', $c['data']['parent'])) {
                $p[] = "Category {$c['name']} sits under a parent that is missing or retired.";
            }
        }
        $scales = collect($entities['size_scale'] ?? [])->where('is_active', true);
        $mods = collect($entities['modifier_group'] ?? [])->where('is_active', true);
        $places = collect($entities['production_place'] ?? [])->where('is_active', true);
        foreach ($mods as $g) {
            $mode = $g['data']['production_mode'] ?? null;
            if (! in_array($mode, ['with_item', 'own_place'], true)) {
                $p[] = "Modifier group {$g['name']} does not say where its options are made (with the main item, or at a production place).";
            } elseif ($mode === 'own_place' && ! $places->contains('code', $g['data']['production_place'] ?? '')) {
                $p[] = "Modifier group {$g['name']} is made at a production place that is missing or retired.";
            }
        }
        $devices = collect($entities['device'] ?? [])->where('is_active', true);
        foreach (collect($entities['place_setup'] ?? [])->where('is_active', true) as $ps) {
            $d = $ps['data'] ?? [];
            if (($d['target'] ?? '') === 'place' && ! $places->contains('code', $d['place'] ?? '')) {
                $p[] = "Production place setup {$ps['name']} is for a place that is missing or retired.";
            }
            foreach (array_filter(array_merge([$d['printer'] ?? null, $d['backup_printer'] ?? null], (array) ($d['printer_duplicates'] ?? []))) as $dc) {
                if (! $devices->contains('code', $dc)) {
                    $p[] = "Production place setup {$ps['name']} uses printer $dc, which is missing or retired.";
                }
            }
        }
        foreach (collect($entities['item'] ?? [])->where('is_active', true) as $i) {
            if (! empty($i['data']['size_scale']) && ! $scales->contains('code', $i['data']['size_scale']) && ! empty($entities['size_scale'])) {
                $p[] = "Item {$i['name']} uses size scale {$i['data']['size_scale']}, which is missing or retired.";
            }
            if (empty($i['data']['production_place'])) {
                $p[] = "Item {$i['name']} has no production place. Every item needs one (run php artisan items:assign-places to fill the gaps, then check them).";
            } elseif (! $places->contains('code', $i['data']['production_place'])) {
                $p[] = "Item {$i['name']} is made at production place {$i['data']['production_place']}, which is missing or retired.";
            }
            $wanted = is_array($i['data']['modifier_groups'] ?? null) ? $i['data']['modifier_groups'] : array_filter(array_map('trim', explode(',', (string) ($i['data']['modifier_groups'] ?? ''))));
            foreach ($wanted as $gc) {
                if (! empty($entities['modifier_group']) && ! $mods->contains('code', $gc)) {
                    $p[] = "Item {$i['name']} uses modifier group $gc, which is missing or retired.";
                }
            }
            foreach ((array) ($i['data']['categories'] ?? []) as $cc) {
                if (! $cats->contains('code', $cc)) {
                    $p[] = "Item {$i['name']} is listed in category $cc, which is missing or retired.";
                }
            }
        }
        $activeItems = collect($entities['item'] ?? [])->where('is_active', true)->pluck('code')->all();
        foreach (['item_availability' => 'Availability', 'price_override' => 'Price override'] as $ent => $label) {
            foreach (collect($entities[$ent] ?? [])->where('is_active', true) as $r) {
                if (! in_array($r['data']['item'] ?? null, $activeItems, true)) {
                    $p[] = "$label {$r['name']} is for an item that is missing or retired.";
                }
            }
        }
        $names = collect($entities['item'] ?? [])->where('is_active', true)->groupBy(fn ($i) => mb_strtolower($i['name']))->filter(fn ($g) => $g->count() > 1);
        foreach ($names as $g) {
            $p[] = 'Two active items are called "'.$g->first()['name'].'" (the POS needs unique item names).';
        }
        $activeLists = collect($entities['price_list'] ?? [])->where('is_active', true)->pluck('code')->all();
        $pcats = collect($entities['price_category'] ?? [])->where('is_active', true);
        foreach ($pcats as $c) {
            if (! in_array($c['data']['price_list'] ?? null, $activeLists, true)) {
                $p[] = "Price category {$c['code']} uses a price list that is missing or retired.";
            }
        }
        foreach (collect($entities['order_type'] ?? [])->where('is_active', true) as $t) {
            if (! empty($t['data']['price_category']) && ! $pcats->contains('code', $t['data']['price_category'])) {
                $p[] = "Order type {$t['code']} uses a price category that is missing or retired.";
            }
        }
        return array_values(array_unique($p));
    }

    public function build(User $by, ?string $notes = null): ConfigPackage
    {
        if (! $by->allows('config.edit')) {
            throw new ApiError('You may not prepare a package.', 'FORBIDDEN', 403);
        }
        if ($by->siteIds() !== null) {
            throw new ApiError('Packages cover every site, so they are prepared by someone with access to all sites.', 'FORBIDDEN', 403);
        }

        return DB::transaction(function () use ($by, $notes) {
            $entities = $this->snapshot();
            $problems = $this->problems($entities);
            if ($problems) {
                throw new ApiError('The configuration cannot be packaged: '.implode(' ', $problems), 'CONFIG_INVALID', 422, ['problems' => $problems]);
            }
            $sum = Canonical::checksum($entities);
            $last = ConfigPackage::whereIn('status', ['draft', 'approved', 'published'])->orderByDesc('version')->first();
            if ($last && $last->checksum === $sum) {
                throw new ApiError('Nothing has changed since version '.$last->version.'.', 'NO_CHANGES', 409);
            }
            $pkg = ConfigPackage::create(['version' => (int) ConfigPackage::max('version') + 1, 'status' => 'draft', 'notes' => $notes ? mb_substr($notes, 0, 255) : null,
                'payload' => ['entities' => $entities], 'checksum' => $sum, 'created_by' => $by->id]);
            Audit::record('package.created', 'package', $pkg->version, null, ['checksum' => $sum], $notes);

            return $pkg;
        });
    }

    public function approve(User $by, ConfigPackage $pkg): ConfigPackage
    {
        if (! $by->allows('config.approve')) {
            throw new ApiError('You may not approve packages.', 'FORBIDDEN', 403);
        }
        if ($pkg->status !== 'draft') {
            throw new ApiError('Only a draft can be approved.', 'BAD_STATE', 409);
        }
        if (Setting::needsSecond($by) && (int) $pkg->created_by === $by->id) {
            throw new ApiError('A second person must approve what you prepared.', 'SECOND_APPROVER_REQUIRED', 403);
        }
        $pkg->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::record('package.approved', 'package', $pkg->version, ['status' => 'draft'], ['status' => 'approved']);

        return $pkg;
    }

    public function publish(User $by, ConfigPackage $pkg): ConfigPackage
    {
        if (! $by->allows('config.publish')) {
            throw new ApiError('You may not publish packages.', 'FORBIDDEN', 403);
        }
        if ($why = \App\Services\LicenseGate::blocks('config')) {
            throw new ApiError($why, 'LICENSE', 402);
        }

        return DB::transaction(function () use ($by, $pkg) {
            $pkg = ConfigPackage::lockForUpdate()->findOrFail($pkg->id);
            if ($pkg->status !== 'approved') {
                throw new ApiError($pkg->status === 'draft' ? 'Approve the package before publishing it.' : 'Only an approved package can be published.', 'BAD_STATE', 409);
            }
            $prev = ConfigPackage::where('status', 'published')->first();
            ConfigPackage::where('status', 'published')->update(['status' => 'superseded']);
            $pkg->update(['status' => 'published', 'published_by' => $by->id, 'published_at' => now()]);
            Audit::record('package.published', 'package', $pkg->version, ['live' => $prev?->version], ['live' => $pkg->version], $pkg->rollback_of ? 'Rollback of version '.$pkg->rollback_of : null);

            return $pkg;
        });
    }

    /** Publishes an older snapshot again, as a new version. */
    public function rollback(User $by, ConfigPackage $old, ?string $reason): ConfigPackage
    {
        if (! $by->allows('config.publish')) {
            throw new ApiError('You may not roll back.', 'FORBIDDEN', 403);
        }
        if (! in_array($old->status, ['published', 'superseded'], true)) {
            throw new ApiError('Only a version that was live can be restored.', 'BAD_STATE', 409);
        }
        $live = ConfigPackage::latestPublished();
        if ($live && $live->id === $old->id) {
            throw new ApiError('That version is already live.', 'BAD_STATE', 409);
        }
        if (mb_strlen(trim((string) $reason)) < 3) {
            throw new ApiError('Say why you are rolling back.', 'REASON_REQUIRED', 422);
        }
        $new = ConfigPackage::create(['version' => (int) ConfigPackage::max('version') + 1, 'status' => 'approved', 'notes' => 'Rollback to version '.$old->version.': '.mb_substr(trim($reason), 0, 200),
            'payload' => $old->payload, 'checksum' => $old->checksum, 'rollback_of' => $old->version, 'created_by' => $by->id, 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::record('package.rollback', 'package', $new->version, ['live' => $live?->version], ['restores' => $old->version], $reason);

        return $this->publish($by, $new);
    }

    public function discard(User $by, ConfigPackage $pkg): void
    {
        if (! $by->allows('config.edit')) {
            throw new ApiError('You may not discard packages.', 'FORBIDDEN', 403);
        }
        if (! in_array($pkg->status, ['draft', 'approved'], true)) {
            throw new ApiError('A published package cannot be discarded.', 'BAD_STATE', 409);
        }
        $pkg->update(['status' => 'discarded']);
        Audit::record('package.discarded', 'package', $pkg->version);
    }

    /** What a package changes compared with another. @return array<string, array{added: list<string>, changed: list<string>, removed: list<string>}> */
    public function diff(ConfigPackage $new, ?ConfigPackage $old): array
    {
        $out = [];
        foreach ([...array_keys(config('entities')), 'branding'] as $entity) {
            $n = collect($new->payload['entities'][$entity] ?? [])->keyBy('code');
            $o = collect($old?->payload['entities'][$entity] ?? [])->keyBy('code');
            $row = ['added' => $n->keys()->diff($o->keys())->values()->all(), 'removed' => $o->keys()->diff($n->keys())->values()->all(),
                'changed' => $n->keys()->intersect($o->keys())->filter(fn ($c) => Canonical::json($n[$c]) !== Canonical::json($o[$c]))->values()->all()];
            if ($row['added'] || $row['removed'] || $row['changed']) {
                $out[$entity] = $row;
            }
        }

        return $out;
    }

    /**
     * What one site receives: the package's rows that apply to it (scoped to it, or to every site). The checksum covers exactly this,
     * so the POS can verify what it got.
     *
     * @return array{version: int, checksum: string, published_at: string|null, site: string, entities: array<string, mixed>}
     */
    public function renderFor(Site $site, ConfigPackage $pkg): array
    {
        $entities = [];
        foreach ($pkg->payload['entities'] ?? [] as $entity => $rows) {
            $entities[$entity] = array_values(array_filter($rows, fn ($r) => empty($r['site_ids']) || in_array($site->id, $r['site_ids'], true)));
        }
        $entities = Canonical::normalize($entities);

        return ['version' => $pkg->version, 'checksum' => Canonical::checksum($entities), 'published_at' => $pkg->published_at?->toIso8601String(), 'site' => $site->code, 'entities' => $entities];
    }
}
