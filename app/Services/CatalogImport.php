<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/**
 * One-time move of a POS's existing menu into the Back Office. The file comes from `php artisan sync:export-catalog` on the POS:
 * size scales, modifier groups, price lists, the category tree, items (with their categories and fields) and their prices. Everything goes through the normal
 * validation, so what cannot be created is reported, not half-made. Existing codes are left alone, so running it twice is safe.
 */
class CatalogImport
{
    public const FORMAT = 'mentor-pos-catalog-1';

    public function __construct(private readonly ConfigService $config, private readonly PriceListService $prices) {}

    /** The POS's code as a Back Office code (letters, digits, dash, underscore, 40 at most). */
    public static function code(string $posCode): string
    {
        return strtoupper(substr(trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $posCode), '-'), 0, 40));
    }

    /** @return array{created: array<string, int>, skipped: list<string>} */
    public function run(User $by, array $d): array
    {
        if (($d['format'] ?? null) !== self::FORMAT) {
            throw new ApiError('That is not a catalog export from the POS (run sync:export-catalog there).', 'BAD_FILE', 422);
        }
        $made = ['size_scales' => 0, 'modifier_groups' => 0, 'price_lists' => 0, 'categories' => 0, 'items' => 0, 'prices' => 0];
        $skipped = [];
        $try = function (string $what, string $entity, array $in) use ($by, &$made, &$skipped, $d) {
            if (ConfigEntry::where('entity', $entity)->where('code', $in['code'])->exists()) {
                return true;   // already there
            }
            try {
                $this->config->save($by, $entity, null, $in);
                $made[$what]++;

                return true;
            } catch (ValidationException $e) {
                $skipped[] = ucfirst($entity).' '.($in['name'] ?? $in['code']).': '.collect($e->errors())->flatten()->first();
            } catch (ApiError $e) {
                $skipped[] = ucfirst($entity).' '.($in['name'] ?? $in['code']).': '.$e->getMessage();
            }

            return false;
        };

        foreach ($d['size_scales'] ?? [] as $sc) {
            $try('size_scales', 'size_scale', ['code' => self::code((string) $sc['code']), 'name' => $sc['name'],
                'sizes' => collect($sc['sizes'] ?? [])->map(fn ($z) => $z['name'].(! empty($z['default']) ? '*' : ''))->join("\n")]);
        }
        foreach ($d['modifier_groups'] ?? [] as $g) {
            $try('modifier_groups', 'modifier_group', ['code' => self::code((string) $g['code']), 'name' => $g['name'], 'min_select' => $g['min'] ?? 0, 'max_select' => $g['max'] ?? null,
                'is_optional_for_all' => ! empty($g['optional_for_all']), 'production_mode' => 'with_item',
                'options' => collect($g['options'] ?? [])->map(fn ($o) => str_replace('|', '/', $o['name']).' | '.($o['price'] ?? 0).(! empty($o['default']) ? ' | default' : ''))->join("\n")]);
        }
        $haveScales = ConfigEntry::where('entity', 'size_scale')->where('is_active', true)->pluck('code')->all();
        $haveGroups = ConfigEntry::where('entity', 'modifier_group')->where('is_active', true)->pluck('code')->all();

        $listCodes = [];
        foreach ($d['price_lists'] ?? [] as $l) {
            $code = self::code((string) $l['code']);
            $listCodes[$l['code']] = $code;
            $try('price_lists', 'price_list', ['code' => $code, 'name' => $l['name'], 'is_default' => ! empty($l['default']), 'priority' => $l['priority'] ?? 0,
                'days' => implode(',', $l['days'] ?? []), 'starts_at' => $l['from'] ?? null, 'ends_at' => $l['to'] ?? null]);
        }

        // Categories parents-first, so each parent exists when its children arrive.
        $cats = collect($d['categories'] ?? [])->keyBy('code');
        $depth = function (string $c) use ($cats): int {
            $n = 0;
            while (($p = $cats[$c]['parent'] ?? null) && isset($cats[$p]) && $n < 20) {
                $c = $p;
                $n++;
            }

            return $n;
        };
        $catCodes = [];
        foreach ($cats->sortBy(fn ($c) => $depth($c['code']))->values() as $c) {
            $catCodes[$c['code']] = self::code((string) $c['code']);
            $parent = ! empty($c['parent']) ? ($catCodes[$c['parent']] ?? self::code((string) $c['parent'])) : null;
            $try('categories', 'category', ['code' => $catCodes[$c['code']], 'name' => $c['name'], 'parent' => $parent, 'position' => $c['position'] ?? 0, 'color' => $c['color'] ?? null, 'is_light' => ! empty($c['light'])]);
        }

        // Every item names the place that makes it. The POS export does not carry places, so the import uses the first one here (a Kitchen is made if there is none).
        if (! ConfigEntry::where('entity', 'production_place')->where('is_active', true)->exists() && ! empty($d['items'])) {
            try {
                $this->config->save($by, 'production_place', null, ['code' => 'KITCHEN', 'name' => 'Kitchen', 'type' => 'kitchen']);
            } catch (ValidationException|ApiError $e) {
                $skipped[] = 'Production place Kitchen: '.($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
            }
        }
        $place = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->orderBy('id')->value('code');
        $lines = [];
        foreach ($d['items'] ?? [] as $i) {
            $code = self::code((string) $i['sku']);
            $ok = $try('items', 'item', ['code' => $code, 'name' => $i['name'], 'categories' => collect($i['categories'] ?? [])->map(fn ($c) => $catCodes[$c] ?? self::code((string) $c))->all(),
                'position' => $i['position'] ?? 0, 'course' => $i['course'] ?? 'Main', 'production_place' => $place, 'description' => $i['description'] ?? null, 'icon' => $i['icon'] ?? null, 'barcode' => $i['barcode'] ?? null,
                'allergens' => implode(', ', (array) ($i['allergens'] ?? [])), 'size_scale' => ! empty($i['size_scale']) && in_array(self::code((string) $i['size_scale']), $haveScales, true) ? self::code((string) $i['size_scale']) : null,
                'modifier_groups' => collect((array) ($i['modifier_groups'] ?? []))->map(fn ($g) => self::code((string) $g))->filter(fn ($g) => in_array($g, $haveGroups, true))->values()->all(),
                'is_weighed' => ! empty($i['weighed']), 'is_splittable' => ! empty($i['splittable'])]);
            if (! $ok) {
                continue;
            }
            foreach ($i['prices'] ?? [] as $posList => $p) {
                $list = $listCodes[$posList] ?? self::code((string) $posList);
                foreach (is_array($p) ? $p : ['' => $p] as $size => $price) {
                    $lines[$list][] = $i['sku'].', '.$size.', '.$price;
                }
            }
        }
        foreach ($lines as $listCode => $rows) {
            $list = ConfigEntry::where('entity', 'price_list')->where('code', $listCode)->first();
            if (! $list) {
                $skipped[] = "Prices for price list $listCode were not imported: the list does not exist here.";
                continue;
            }
            $have = $this->prices->toText($list);
            $existing = collect(preg_split('/\R/', $have))->filter()->map(fn ($l) => mb_strtolower(implode('|', array_slice(array_map('trim', explode(',', $l)), 0, 2))))->flip();
            $new = collect($rows)->reject(fn ($l) => $existing->has(mb_strtolower(implode('|', array_slice(array_map('trim', explode(',', $l)), 0, 2)))))->values();
            if ($new->isNotEmpty()) {
                $r = $this->prices->save($by, $list, trim($have."\n".$new->join("\n")));
                $made['prices'] += $r['added'];
            }
        }
        Audit::record('catalog.imported', 'catalog', null, null, $made + ['skipped' => count($skipped)]);

        return ['created' => $made, 'skipped' => $skipped];
    }
}
