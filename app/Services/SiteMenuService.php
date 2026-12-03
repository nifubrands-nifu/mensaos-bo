<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What one site sells and at what price, when that differs from the central menu. Two kinds of row, both scoped to exactly that site:
 * item_availability (available = false switches the item off there) and price_override (replaces the item's price on every list there).
 * Rows are never deleted, only retired, like the rest of the configuration.
 */
class SiteMenuService
{
    public static function rowCode(string $prefix, string $siteCode, string $itemCode, string $size = ''): string
    {
        $raw = strtoupper($prefix.'-'.$siteCode.'-'.$itemCode.($size !== '' ? '-'.$size : ''));
        $raw = preg_replace('/[^A-Z0-9_-]+/', '-', $raw);

        return strlen($raw) <= 60 ? $raw : substr($raw, 0, 50).'-'.substr(md5($raw), 0, 9);
    }

    /** True when the row applies to this site and nothing else. */
    private function onlyThis(ConfigEntry $r, Site $site): bool
    {
        return $r->site_ids === [$site->id];
    }

    /**
     * @return array{items: list<array<string, mixed>>, inherited: list<string>}
     */
    public function grid(Site $site): array
    {
        $avail = ConfigEntry::where('entity', 'item_availability')->where('is_active', true)->get();
        $price = ConfigEntry::where('entity', 'price_override')->where('is_active', true)->get();
        $mine = fn ($rows) => $rows->filter(fn ($r) => $this->onlyThis($r, $site));
        $wide = fn ($rows) => $rows->reject(fn ($r) => $this->onlyThis($r, $site))->filter(fn ($r) => empty($r->site_ids) || in_array($site->id, $r->site_ids, true));
        $off = $mine($avail)->filter(fn ($r) => ! ($r->data['available'] ?? true))->pluck('data.item')->flip();
        $offWide = $wide($avail)->filter(fn ($r) => ! ($r->data['available'] ?? true))->pluck('data.item')->flip();
        $ov = [];
        foreach ($mine($price) as $r) {
            $ov[$r->data['item']][] = $r->data;
        }
        $ovWide = $wide($price)->pluck('data.item')->flip();
        $cats = ConfigService::categoryPaths();
        $items = [];
        foreach (ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get() as $i) {
            $text = '';
            foreach ($ov[$i->code] ?? [] as $d) {
                $text .= ($text !== '' ? ', ' : '').(! empty($d['size']) ? $d['size'].'=' : '').rtrim(rtrim(number_format((float) $d['price'], 2, '.', ''), '0'), '.');
            }
            $items[] = ['code' => $i->code, 'name' => $i->name, 'categories' => collect((array) ($i->data['categories'] ?? []))->map(fn ($c) => $cats[$c] ?? $c)->join('; '),
                'available' => ! isset($off[$i->code]), 'price' => $text, 'wide_off' => isset($offWide[$i->code]), 'wide_price' => isset($ovWide[$i->code])];
        }

        return ['items' => $items, 'inherited' => []];
    }

    /** "5" or "Large=5, Small=3" → list of [size, price]. @return array{0: list<array{0: string, 1: float}>, 1: ?string} */
    public static function parsePrice(string $text): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $text)), fn ($x) => $x !== '') as $part) {
            $bits = array_map('trim', explode('=', $part, 2));
            [$size, $val] = count($bits) === 2 ? [$bits[0], $bits[1]] : ['', $bits[0]];
            if (! is_numeric($val) || (float) $val < 0 || (float) $val > 99999999) {
                return [[], "\"$part\" is not a price. Use 5 or Large=5, Small=3."];
            }
            $out[$size] = [$size, round((float) $val, 2)];
        }

        return [array_values($out), null];
    }

    /**
     * @param  array<string, array{available?: mixed, price?: mixed}>  $in  keyed by item code
     * @return array{off: int, back_on: int, prices: int}
     */
    public function save(User $by, Site $site, array $in): array
    {
        if (! $by->allows('config.edit') || ! $by->canSeeSite($site->id)) {
            throw new ApiError('You may not change this site\'s menu.', 'FORBIDDEN', 403);
        }
        $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->pluck('name', 'code');
        $errors = [];
        $plan = [];
        foreach ($in as $code => $v) {
            $code = strtoupper((string) $code);
            if (! isset($items[$code])) {
                continue;
            }
            [$prices, $err] = self::parsePrice((string) ($v['price'] ?? ''));
            if ($err) {
                $errors["items.$code"] = $items[$code].': '.$err;
            }
            $plan[$code] = ['available' => filter_var($v['available'] ?? false, FILTER_VALIDATE_BOOLEAN), 'prices' => $prices];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($by, $site, $plan, $items) {
            $out = ['off' => 0, 'back_on' => 0, 'prices' => 0];
            $existingA = ConfigEntry::where('entity', 'item_availability')->get()->filter(fn ($r) => $this->onlyThis($r, $site))->keyBy(fn ($r) => $r->data['item'] ?? '');
            $existingP = ConfigEntry::where('entity', 'price_override')->get()->filter(fn ($r) => $this->onlyThis($r, $site))->keyBy('code');
            $seenP = [];
            foreach ($plan as $code => $p) {
                $row = $existingA[$code] ?? null;
                if (! $p['available']) {
                    $data = ['item' => $code, 'available' => false];
                    if (! $row) {
                        ConfigEntry::create(['entity' => 'item_availability', 'code' => self::rowCode('AV', $site->code, $code), 'name' => mb_substr($items[$code].' off at '.$site->code, 0, 120), 'data' => $data,
                            'site_ids' => [$site->id], 'is_active' => true, 'revision' => 1, 'created_by' => $by->id, 'updated_by' => $by->id]);
                        $out['off']++;
                    } elseif (! $row->is_active || ($row->data['available'] ?? true)) {
                        $row->update(['data' => $data, 'is_active' => true, 'revision' => $row->revision + 1, 'updated_by' => $by->id]);
                        $out['off']++;
                    }
                } elseif ($row && $row->is_active) {
                    $row->update(['is_active' => false, 'revision' => $row->revision + 1, 'updated_by' => $by->id]);
                    $out['back_on']++;
                }
                foreach ($p['prices'] as [$size, $price]) {
                    $pc = self::rowCode('PO', $site->code, $code, $size);
                    $seenP[$pc] = true;
                    $data = ['item' => $code, 'size' => $size !== '' ? $size : null, 'price' => $price];
                    $name = mb_substr($items[$code].($size !== '' ? " ($size)" : '').' at '.$site->code, 0, 120);
                    $pr = $existingP[$pc] ?? null;
                    if (! $pr) {
                        ConfigEntry::create(['entity' => 'price_override', 'code' => $pc, 'name' => $name, 'data' => $data, 'site_ids' => [$site->id], 'is_active' => true, 'revision' => 1, 'created_by' => $by->id, 'updated_by' => $by->id]);
                        $out['prices']++;
                    } elseif (! $pr->is_active || (float) ($pr->data['price'] ?? -1) !== (float) $price) {
                        $pr->update(['name' => $name, 'data' => $data, 'is_active' => true, 'revision' => $pr->revision + 1, 'updated_by' => $by->id]);
                        $out['prices']++;
                    }
                }
            }
            foreach ($existingP as $pc => $pr) {   // an override left blank (or a size removed) is retired
                if ($pr->is_active && ! isset($seenP[$pc]) && isset($plan[$pr->data['item'] ?? ''])) {
                    $pr->update(['is_active' => false, 'revision' => $pr->revision + 1, 'updated_by' => $by->id]);
                    $out['prices']++;
                }
            }
            Audit::record('sitemenu.saved', 'site', $site->code, null, $out);

            return $out;
        });
    }
}
