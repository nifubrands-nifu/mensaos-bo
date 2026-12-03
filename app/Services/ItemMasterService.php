<?php

namespace App\Services;

use App\Models\AccountingCategory;
use App\Models\AllergenGroup;
use App\Models\ItemBarcode;
use App\Models\PackingUnit;
use App\Models\Setting;
use App\Models\StockGroup;
use App\Models\StockItem;
use App\Models\StockLevel;
use App\Models\Storage;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\Tag;
use App\Models\TagGroup;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The item master: groups, accounting categories, allergens, tags, per-storage levels, packing units, barcodes, supplier product names, and the
 * extra fields on a stock item. Reads need purchasing.view; every change needs purchasing.manage and is audited.
 */
class ItemMasterService
{
    public const TYPES = ['product' => 'Product (bought and stocked)', 'semi_finished' => 'Semi-finished product (made in house)', 'service' => 'Service (not stocked)'];
    public const MAX_DEPTH = 6;

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function text(mixed $v, int $max, string $field, bool $required = false): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            $required && $this->fail($field, 'This is required.');

            return null;
        }
        if (mb_strlen($v) > $max) {
            $this->fail($field, "At most $max characters.");
        }

        return $v;
    }

    private function num(mixed $v, string $field, float $min, float $max, bool $nullable = true): ?float
    {
        if ($v === null || $v === '') {
            $nullable || $this->fail($field, 'Enter a number.');

            return null;
        }
        if (! is_numeric($v) || (float) $v < $min || (float) $v > $max) {
            $this->fail($field, "Enter a number from $min to $max.");
        }

        return (float) $v;
    }

    private function bool(array $in, string $key, bool $default = false): bool
    {
        return array_key_exists($key, $in) ? filter_var($in[$key], FILTER_VALIDATE_BOOLEAN) : $default;
    }

    // ------------------------------------------------------------ groups

    /** @return list<array{group: StockGroup, depth: int, path: string}> in tree order */
    public function tree(): array
    {
        $all = StockGroup::orderBy('position')->orderBy('name')->get();
        $by = $all->groupBy(fn ($g) => $g->parent_id ?? 0);
        $out = [];
        $walk = function (int $parent, int $depth, string $path) use (&$walk, $by, &$out) {
            foreach ($by[$parent] ?? [] as $g) {
                $p = $path === '' ? $g->name : $path.' > '.$g->name;
                $out[] = ['group' => $g, 'depth' => $depth, 'path' => $p];
                $depth < 12 && $walk($g->id, $depth + 1, $p);
            }
        };
        $walk(0, 0, '');

        return $out;
    }

    /** @return list<int> the group and everything below it */
    public function descendants(int $groupId): array
    {
        $ids = [$groupId];
        $frontier = [$groupId];
        for ($i = 0; $i < 12 && $frontier; $i++) {
            $frontier = StockGroup::whereIn('parent_id', $frontier)->pluck('id')->all();
            $ids = array_merge($ids, $frontier);
        }

        return array_values(array_unique($ids));
    }

    public function saveGroup(User $by, ?StockGroup $g, array $in): StockGroup
    {
        $this->need($by);
        $code = strtoupper($this->text($in['code'] ?? '', 20, 'code', true));
        if (! preg_match('/^[A-Z0-9_-]+$/', $code)) {
            $this->fail('code', 'Letters, digits, - and _ only.');
        }
        if (StockGroup::where('code', $code)->when($g, fn ($q) => $q->where('id', '!=', $g->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $parent = ($in['parent_id'] ?? '') === '' ? null : (int) $in['parent_id'];
        if ($parent) {
            $p = StockGroup::find($parent) ?? $this->fail('parent_id', 'Choose an existing parent group.');
            if ($g && in_array($parent, $this->descendants($g->id), true)) {
                $this->fail('parent_id', 'A group cannot sit inside itself.');
            }
            $depth = 1;
            for ($x = $p; $x->parent_id && $depth < 20; $x = StockGroup::find($x->parent_id)) {
                $depth++;
            }
            if ($depth >= self::MAX_DEPTH) {
                $this->fail('parent_id', 'Groups can be nested '.self::MAX_DEPTH.' levels deep.');
            }
        }
        $cat = ($in['accounting_category_id'] ?? '') === '' ? null : (int) $in['accounting_category_id'];
        if ($cat && ! AccountingCategory::whereKey($cat)->exists()) {
            $this->fail('accounting_category_id', 'Choose an accounting category from the list.');
        }
        $min = $this->num($in['min_qty'] ?? null, 'min_qty', 0, 1000000);
        $max = $this->num($in['max_qty'] ?? null, 'max_qty', 0, 1000000);
        if ($min !== null && $max !== null && $min > $max) {
            $this->fail('min_qty', 'The minimum is above the maximum.');
        }
        $data = ['code' => $code, 'name' => $this->text($in['name'] ?? '', 80, 'name', true), 'parent_id' => $parent, 'position' => (int) ($in['position'] ?? 0), 'markup_pct' => $this->num($in['markup_pct'] ?? null, 'markup_pct', 0, 1000),
            'fixed_price' => $this->bool($in, 'fixed_price'), 'accounting_category_id' => $cat, 'tax_code' => $this->text($in['tax_code'] ?? '', 40, 'tax_code'), 'min_qty' => $min, 'max_qty' => $max, 'is_active' => $this->bool($in, 'is_active', true)];
        $before = $g?->only(array_keys($data));
        $g = $g ? tap($g)->update($data) : StockGroup::create($data);
        Audit::record($before ? 'stock_group.update' : 'stock_group.create', 'stock_group', $g->id, $before, $data);

        return $g;
    }

    /**
     * Group editing: push settings down to every item in the group and its subgroups. Without $replace only blanks are filled; with it, values are overwritten.
     *
     * @param  list<string>  $fields  markup_pct, accounting_category_id, tax_code, levels
     * @return array{items: int, changed: int}
     */
    public function applyGroup(User $by, StockGroup $g, array $fields, bool $replace): array
    {
        $this->need($by);
        $fields = array_values(array_intersect($fields, ['markup_pct', 'accounting_category_id', 'tax_code', 'levels']));
        if (! $fields) {
            $this->fail('fields', 'Tick at least one setting to apply.');
        }

        return DB::transaction(function () use ($by, $g, $fields, $replace) {
            $items = StockItem::whereIn('stock_group_id', $this->descendants($g->id))->get();
            $changed = 0;
            foreach ($items as $i) {
                $upd = [];
                foreach (['markup_pct', 'accounting_category_id', 'tax_code'] as $f) {
                    if (in_array($f, $fields, true) && $g->$f !== null && ($replace || $i->$f === null)) {
                        $upd[$f] = $g->$f;
                    }
                }
                $upd && $i->update($upd) && $changed++;
                if (in_array('levels', $fields, true) && ($g->min_qty !== null || $g->max_qty !== null)) {
                    foreach (Storage::where('is_active', true)->pluck('id') as $sid) {
                        $lvl = StockLevel::firstOrNew(['storage_id' => $sid, 'stock_item_id' => $i->id]);
                        $new = ['min_qty' => $replace || $lvl->min_qty === null ? $g->min_qty : $lvl->min_qty, 'max_qty' => $replace || $lvl->max_qty === null ? $g->max_qty : $lvl->max_qty];
                        if ($new['min_qty'] !== null && $new['max_qty'] !== null && $new['min_qty'] > $new['max_qty']) {
                            continue;
                        }
                        $lvl->fill($new)->save();
                    }
                    $changed++;
                }
            }
            Audit::record('stock_group.apply', 'stock_group', $g->id, null, ['fields' => $fields, 'replace' => $replace, 'items' => $items->count(), 'changed' => $changed]);

            return ['items' => $items->count(), 'changed' => $changed];
        });
    }

    // ------------------------------------------------------------ small reference books

    public function saveCategory(User $by, ?AccountingCategory $c, array $in): AccountingCategory
    {
        $this->need($by);
        $code = strtoupper($this->text($in['code'] ?? '', 20, 'code', true));
        if (AccountingCategory::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $main = $this->bool($in, 'is_main');
        $data = ['code' => $code, 'name' => $this->text($in['name'] ?? '', 80, 'name', true), 'is_main' => $main, 'is_active' => $this->bool($in, 'is_active', true)];
        if ($main && ! $data['is_active']) {
            $this->fail('is_active', 'The main category must be active.');
        }

        return DB::transaction(function () use ($c, $data, $main) {
            $main && AccountingCategory::query()->update(['is_main' => false]);
            $c = $c ? tap($c)->update($data) : AccountingCategory::create($data);
            Audit::record('accounting_category.save', 'accounting_category', $c->id, null, $data);

            return $c;
        });
    }

    public function saveAllergen(User $by, ?AllergenGroup $a, array $in): AllergenGroup
    {
        $this->need($by);
        $code = strtoupper($this->text($in['code'] ?? '', 12, 'code', true));
        if (AllergenGroup::where('code', $code)->when($a, fn ($q) => $q->where('id', '!=', $a->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $data = ['code' => $code, 'name' => $this->text($in['name'] ?? '', 60, 'name', true), 'is_active' => $this->bool($in, 'is_active', true)];
        $a = $a ? tap($a)->update($data) : AllergenGroup::create($data);
        Audit::record('allergen.save', 'allergen_group', $a->id, null, $data);

        return $a;
    }

    public function saveTagGroup(User $by, ?TagGroup $g, array $in): TagGroup
    {
        $this->need($by);
        $name = $this->text($in['name'] ?? '', 60, 'name', true);
        if (TagGroup::where('name', $name)->when($g, fn ($q) => $q->where('id', '!=', $g->id))->exists()) {
            $this->fail('name', 'That tag group already exists.');
        }
        $data = ['name' => $name, 'multiple' => $this->bool($in, 'multiple')];
        $g = $g ? tap($g)->update($data) : TagGroup::create($data);
        Audit::record('tag_group.save', 'tag_group', $g->id, null, $data);

        return $g;
    }

    public function saveTag(User $by, TagGroup $g, ?Tag $t, array $in): Tag
    {
        $this->need($by);
        $name = $this->text($in['name'] ?? '', 60, 'name', true);
        if (Tag::where('tag_group_id', $g->id)->where('name', $name)->when($t, fn ($q) => $q->where('id', '!=', $t->id))->exists()) {
            $this->fail('name', 'That tag already exists in the group.');
        }
        $data = ['tag_group_id' => $g->id, 'name' => $name, 'is_active' => $this->bool($in, 'is_active', true)];
        $t = $t ? tap($t)->update($data) : Tag::create($data);
        Audit::record('tag.save', 'tag', $t->id, null, $data);

        return $t;
    }

    /** Bulk-assign tags to many items at once (Actions > Edit custom tags). Single-choice groups keep one tag per item. */
    public function tagItems(User $by, array $itemIds, array $tagIds, string $mode): int
    {
        $this->need($by);
        if (! in_array($mode, ['add', 'remove'], true)) {
            $this->fail('mode', 'Choose add or remove.');
        }
        $tags = Tag::with('group')->whereIn('id', $tagIds)->get();
        if (! $tags->count()) {
            $this->fail('tags', 'Choose at least one tag.');
        }
        $n = 0;
        foreach (StockItem::whereIn('id', $itemIds)->get() as $i) {
            $have = collect($i->tag_ids ?? []);
            foreach ($tags as $t) {
                if ($mode === 'add') {
                    if (! $t->group->multiple) {
                        $have = $have->reject(fn ($id) => Tag::where('id', $id)->where('tag_group_id', $t->tag_group_id)->exists());
                    }
                    $have->push($t->id);
                } else {
                    $have = $have->reject(fn ($id) => $id === $t->id);
                }
            }
            $i->update(['tag_ids' => $have->unique()->values()->all()]);
            $n++;
        }
        Audit::record('tag.bulk', 'stock_item', null, null, ['items' => $n, 'mode' => $mode, 'tags' => $tags->pluck('name')->all()]);

        return $n;
    }

    // ------------------------------------------------------------ the extra fields of a stock item

    /** Validate and shape the master-data fields that are present in $in. On create, blanks take the group's defaults and the main accounting category. */
    public function extras(?StockItem $i, array $in): array
    {
        $out = [];
        if (array_key_exists('item_type', $in)) {
            isset(self::TYPES[$in['item_type']]) || $this->fail('item_type', 'Choose a type from the list.');
            $out['item_type'] = $in['item_type'];
        }
        if (array_key_exists('stock_group_id', $in)) {
            $gid = $in['stock_group_id'] === '' || $in['stock_group_id'] === null ? null : (int) $in['stock_group_id'];
            $gid && ! StockGroup::whereKey($gid)->exists() && $this->fail('stock_group_id', 'Choose an existing group.');
            $out['stock_group_id'] = $gid;
        }
        if (array_key_exists('accounting_category_id', $in)) {
            $cid = $in['accounting_category_id'] === '' || $in['accounting_category_id'] === null ? null : (int) $in['accounting_category_id'];
            $cid && ! AccountingCategory::whereKey($cid)->exists() && $this->fail('accounting_category_id', 'Choose a category from the list.');
            $out['accounting_category_id'] = $cid;
        }
        foreach (['tax_code' => 40, 'full_name' => 150, 'foreign_name' => 150, 'description' => 500] as $f => $max) {
            array_key_exists($f, $in) && $out[$f] = $this->text($in[$f], $max, $f);
        }
        if (array_key_exists('quick_code', $in)) {
            $q = $this->text($in['quick_code'], 20, 'quick_code');
            $q !== null && ! preg_match('/^[A-Za-z0-9]+$/', $q) && $this->fail('quick_code', 'Letters and digits only.');
            $q !== null && StockItem::where('quick_code', $q)->when($i, fn ($x) => $x->where('id', '!=', $i->id))->exists() && $this->fail('quick_code', 'Another item has that quick code.');
            $out['quick_code'] = $q;
        }
        array_key_exists('markup_pct', $in) && $out['markup_pct'] = $this->num($in['markup_pct'], 'markup_pct', 0, 1000);
        array_key_exists('fixed_price', $in) && $out['fixed_price'] = $this->bool($in, 'fixed_price');
        array_key_exists('shelf_life_hours', $in) && $out['shelf_life_hours'] = ($v = $this->num($in['shelf_life_hours'], 'shelf_life_hours', 0, 100000)) === null ? null : (int) $v;
        array_key_exists('density_kg_l', $in) && $out['density_kg_l'] = $in['density_kg_l'] === '' || $in['density_kg_l'] === null ? null : $this->num($in['density_kg_l'], 'density_kg_l', 0.01, 30);
        array_key_exists('unit_weight_kg', $in) && $out['unit_weight_kg'] = $this->num($in['unit_weight_kg'], 'unit_weight_kg', 0, 100000);
        array_key_exists('tracks_batches', $in) && $out['tracks_batches'] = $this->bool($in, 'tracks_batches');
        array_key_exists('temp_max_c', $in) && $out['temp_max_c'] = $this->num($in['temp_max_c'], 'temp_max_c', -60, 60);
        array_key_exists('sold_by_weight', $in) && $out['sold_by_weight'] = $this->bool($in, 'sold_by_weight');
        if (array_key_exists('estimated_cost', $in)) {
            $c = $this->num($in['estimated_cost'], 'estimated_cost', 0, 100000000);
            $out['estimated_cost_cents'] = $c === null ? null : (int) round($c * 100);
        } elseif (array_key_exists('estimated_cost_cents', $in)) {      // callers that already hold cents
            $out['estimated_cost_cents'] = $in['estimated_cost_cents'] === null || $in['estimated_cost_cents'] === '' ? null : max(0, (int) $in['estimated_cost_cents']);
        }
        array_key_exists('cold_loss_pct', $in) && $out['cold_loss_pct'] = $this->num($in['cold_loss_pct'] === '' ? 0 : $in['cold_loss_pct'], 'cold_loss_pct', 0, 99.99);
        array_key_exists('heat_loss_pct', $in) && $out['heat_loss_pct'] = $this->num($in['heat_loss_pct'] === '' ? 0 : $in['heat_loss_pct'], 'heat_loss_pct', 0, 99.99);
        if (array_key_exists('nutrition_kcal', $in) || array_key_exists('nutrition_protein', $in) || array_key_exists('nutrition_fat', $in) || array_key_exists('nutrition_carb', $in)) {
            $n = ['kcal' => $this->num($in['nutrition_kcal'] ?? null, 'nutrition_kcal', 0, 10000), 'protein_g' => $this->num($in['nutrition_protein'] ?? null, 'nutrition_protein', 0, 100),
                'fat_g' => $this->num($in['nutrition_fat'] ?? null, 'nutrition_fat', 0, 100), 'carb_g' => $this->num($in['nutrition_carb'] ?? null, 'nutrition_carb', 0, 100)];
            $out['nutrition'] = array_filter($n, fn ($v) => $v !== null) ?: null;
        }
        if (array_key_exists('allergen_ids', $in)) {
            $ids = array_values(array_unique(array_map('intval', (array) $in['allergen_ids'])));
            AllergenGroup::whereIn('id', $ids)->count() === count($ids) || $this->fail('allergen_ids', 'An allergen group does not exist.');
            $out['allergen_ids'] = $ids;
        }
        if (array_key_exists('tag_ids', $in)) {
            $ids = array_values(array_unique(array_map('intval', (array) $in['tag_ids'])));
            $tags = Tag::with('group')->whereIn('id', $ids)->get();
            $tags->count() === count($ids) || $this->fail('tag_ids', 'A tag does not exist.');
            foreach ($tags->groupBy('tag_group_id') as $g) {
                ! $g->first()->group->multiple && $g->count() > 1 && $this->fail('tag_ids', "'{$g->first()->group->name}' takes one tag only.");
            }
            $out['tag_ids'] = $ids;
        }
        $type = $out['item_type'] ?? $i?->item_type ?? 'product';
        $weigh = $out['sold_by_weight'] ?? $i?->sold_by_weight ?? false;
        $quick = array_key_exists('quick_code', $out) ? $out['quick_code'] : $i?->quick_code;
        if ($weigh && ($type === 'service' || ! preg_match('/^\d{1,5}$/', (string) $quick))) {
            $this->fail('sold_by_weight', 'An item sold by weight needs a stocked type and a numeric quick code of up to 5 digits (it goes into the scale barcode).');
        }
        if (! $i) {   // new item: take defaults from the group
            $g = isset($out['stock_group_id']) ? StockGroup::find($out['stock_group_id']) : null;
            if ($g) {
                foreach (['markup_pct', 'accounting_category_id', 'tax_code'] as $f) {
                    ($out[$f] ?? null) === null && $g->$f !== null && $out[$f] = $g->$f;
                }
                ! array_key_exists('fixed_price', $out) && $out['fixed_price'] = $g->fixed_price;
            }
            ($out['accounting_category_id'] ?? null) === null && $out['accounting_category_id'] = AccountingCategory::where('is_main', true)->value('id');
        }

        return $out;
    }

    /** Markup that applies to an item: its own, else the nearest group above that sets one. */
    public function effectiveMarkup(StockItem $i): ?float
    {
        if ($i->markup_pct !== null) {
            return (float) $i->markup_pct;
        }
        for ($g = $i->stock_group_id ? StockGroup::find($i->stock_group_id) : null, $n = 0; $g && $n < 20; $g = $g->parent_id ? StockGroup::find($g->parent_id) : null, $n++) {
            if ($g->markup_pct !== null) {
                return (float) $g->markup_pct;
            }
        }

        return null;
    }

    /** Suggested sale price (cents) from the cost in a storage and the markup; null for fixed-price items or when no cost or markup is known. */
    public function suggestedPrice(StockItem $i, ?int $storageId = null, ?int $siteId = null): ?int
    {
        if ($i->fixed_price) {
            return null;
        }
        $m = $this->effectiveMarkup($i);
        $cost = $storageId ? CostingService::unitCost($storageId, $i->id) : ($siteId ? CostingService::siteUnitCost($siteId, $i->id) : $i->estimated_cost_cents);
        if ($m === null || $cost === null) {
            return null;
        }

        return (int) round($cost * (1 + $m / 100));
    }

    // ------------------------------------------------------------ levels

    public function setLevels(User $by, StockItem $i, int $storageId, mixed $min, mixed $max): ?StockLevel
    {
        $this->need($by);
        Storage::whereKey($storageId)->exists() || $this->fail('storage_id', 'Choose a storage.');
        $min = $this->num($min, 'min_qty', 0, 1000000);
        $max = $this->num($max, 'max_qty', 0, 1000000);
        if ($min !== null && $max !== null && $min > $max) {
            $this->fail('min_qty', 'The minimum is above the maximum.');
        }
        if ($min === null && $max === null) {
            StockLevel::where('storage_id', $storageId)->where('stock_item_id', $i->id)->delete();   // blank = no control (zero would be a level)
            Audit::record('stock_level.clear', 'stock_item', $i->id, null, ['storage' => $storageId]);

            return null;
        }
        $l = StockLevel::updateOrCreate(['storage_id' => $storageId, 'stock_item_id' => $i->id], ['min_qty' => $min, 'max_qty' => $max]);
        Audit::record('stock_level.set', 'stock_item', $i->id, null, ['storage' => $storageId, 'min' => $min, 'max' => $max]);

        return $l;
    }

    // ------------------------------------------------------------ packing units and barcodes

    public function savePacking(User $by, StockItem $i, ?PackingUnit $p, array $in): PackingUnit
    {
        $this->need($by);
        $code = strtoupper($this->text($in['code'] ?? '', 20, 'code', true));
        if (PackingUnit::where('stock_item_id', $i->id)->where('code', $code)->when($p, fn ($q) => $q->where('id', '!=', $p->id))->exists()) {
            $this->fail('code', 'This item already has a packing unit with that code.');
        }
        if ($p && $p->stock_item_id !== $i->id) {
            throw new ApiError('That packing unit belongs to another item.', 'FORBIDDEN', 403);
        }
        $qty = $this->num($in['qty_base'] ?? null, 'qty_base', 0.0001, 1000000, false);
        $data = ['code' => $code, 'name' => $this->text($in['name'] ?? '', 60, 'name', true), 'qty_base' => $qty, 'weight_kg' => $this->num($in['weight_kg'] ?? null, 'weight_kg', 0, 100000),
            'is_receiving' => $this->bool($in, 'is_receiving'), 'is_active' => $this->bool($in, 'is_active', true)];

        return DB::transaction(function () use ($i, $p, $data) {
            $data['is_receiving'] && PackingUnit::where('stock_item_id', $i->id)->update(['is_receiving' => false]);
            $p = $p ? tap($p)->update($data) : PackingUnit::create($data + ['stock_item_id' => $i->id]);
            Audit::record('packing_unit.save', 'stock_item', $i->id, null, $data + ['unit' => $p->id]);

            return $p;
        });
    }

    public function addBarcode(User $by, StockItem $i, string $barcode, ?int $packingUnitId = null): ItemBarcode
    {
        $this->need($by);
        $barcode = trim($barcode);
        if (! preg_match('/^[A-Za-z0-9._-]{6,40}$/', $barcode)) {
            $this->fail('barcode', 'A barcode is 6 to 40 letters, digits, dots or dashes.');
        }
        if (ItemBarcode::where('barcode', $barcode)->exists()) {
            $this->fail('barcode', 'That barcode is already on an item.');
        }
        if ($packingUnitId && ! PackingUnit::where('id', $packingUnitId)->where('stock_item_id', $i->id)->exists()) {
            $this->fail('packing_unit_id', 'Choose one of this item\'s packing units.');
        }
        $b = ItemBarcode::create(['barcode' => $barcode, 'stock_item_id' => $i->id, 'packing_unit_id' => $packingUnitId ?: null]);
        Audit::record('barcode.add', 'stock_item', $i->id, null, ['barcode' => $barcode]);

        return $b;
    }

    public function removeBarcode(User $by, ItemBarcode $b): void
    {
        $this->need($by);
        Audit::record('barcode.remove', 'stock_item', $b->stock_item_id, ['barcode' => $b->barcode], null);
        $b->delete();
    }

    /** EAN-13 check digit for the first 12 digits. */
    public static function ean13Check(string $first12): int
    {
        $sum = 0;
        foreach (str_split($first12) as $n => $d) {
            $sum += (int) $d * ($n % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    /** Scale barcode: prefix (2) + quick code as a 5-digit PLU + weight in 10 g units (5) + check digit. Prefix 20 = by weight (default); 21 = by piece. */
    public function weighedBarcode(StockItem $i, float $kgOrPieces, bool $byPiece = false): string
    {
        if (! preg_match('/^\d{1,5}$/', (string) $i->quick_code)) {
            throw new ApiError('The item needs a numeric quick code (up to 5 digits) before a scale barcode can be made.', 'NO_PLU', 422);
        }
        $prefix = (string) (Setting::get($byPiece ? 'scale_prefix_piece' : 'scale_prefix_weight') ?: ($byPiece ? '21' : '20'));
        $qty = $byPiece ? (int) round($kgOrPieces) : (int) round($kgOrPieces * 100);
        if ($qty < 1 || $qty > 99999) {
            throw new ApiError('That quantity does not fit the barcode.', 'BAD_QTY', 422);
        }
        $first = $prefix.str_pad((string) $i->quick_code, 5, '0', STR_PAD_LEFT).str_pad((string) $qty, 5, '0', STR_PAD_LEFT);

        return $first.self::ean13Check($first);
    }

    /** Resolve a scanned code: a registered barcode, else a scale barcode. @return array{item: StockItem, qty: float|null, unit: PackingUnit|null}|null */
    public function lookup(string $code): ?array
    {
        $code = trim($code);
        if ($b = ItemBarcode::where('barcode', $code)->first()) {
            $item = StockItem::find($b->stock_item_id);

            return $item ? ['item' => $item, 'qty' => null, 'unit' => $b->packing_unit_id ? PackingUnit::find($b->packing_unit_id) : null] : null;
        }
        if (preg_match('/^\d{13}$/', $code) && self::ean13Check(substr($code, 0, 12)) === (int) $code[12]) {
            $wp = (string) (Setting::get('scale_prefix_weight') ?: '20');
            $pp = (string) (Setting::get('scale_prefix_piece') ?: '21');
            $prefix = substr($code, 0, 2);
            if (in_array($prefix, [$wp, $pp], true)) {
                $item = StockItem::where('quick_code', (string) (int) substr($code, 2, 5))->first() ?? StockItem::where('quick_code', substr($code, 2, 5))->first();
                if ($item) {
                    $n = (int) substr($code, 7, 5);

                    return ['item' => $item, 'qty' => $prefix === $wp ? $n / 100 : (float) $n, 'unit' => null];
                }
            }
        }

        return null;
    }

    // ------------------------------------------------------------ supplier products

    public function saveSupplierProduct(User $by, ?SupplierProduct $sp, array $in): SupplierProduct
    {
        $this->need($by);
        $supplier = Supplier::find((int) ($in['supplier_id'] ?? 0)) ?? $this->fail('supplier_id', 'Choose a supplier.');
        $item = StockItem::find((int) ($in['stock_item_id'] ?? 0)) ?? $this->fail('stock_item_id', 'Choose a stock item.');
        $unit = ($in['packing_unit_id'] ?? '') === '' ? null : (int) $in['packing_unit_id'];
        if ($unit && ! PackingUnit::where('id', $unit)->where('stock_item_id', $item->id)->exists()) {
            $this->fail('packing_unit_id', 'That packing unit belongs to another item.');
        }
        $code = $this->text($in['supplier_code'] ?? '', 60, 'supplier_code');
        if (SupplierProduct::where('supplier_id', $supplier->id)->where('stock_item_id', $item->id)->where('supplier_code', $code)->when($sp, fn ($q) => $q->where('id', '!=', $sp->id))->exists()) {
            $this->fail('supplier_code', 'This supplier already has that item under that code.');
        }
        $price = $this->num($in['price'] ?? null, 'price', 0, 100000000);
        $data = ['supplier_id' => $supplier->id, 'stock_item_id' => $item->id, 'supplier_name' => $this->text($in['supplier_name'] ?? '', 150, 'supplier_name', true), 'supplier_code' => $code,
            'price_cents' => $price === null ? null : (int) round($price * 100), 'packing_unit_id' => $unit, 'is_active' => $this->bool($in, 'is_active', true)];
        $sp = $sp ? tap($sp)->update($data) : SupplierProduct::create($data);
        Audit::record('supplier_product.save', 'stock_item', $item->id, null, $data);

        return $sp;
    }

    /** Find our item from what a supplier calls it (code first, then exact name). */
    public function fromSupplier(int $supplierId, ?string $code, ?string $name = null): ?SupplierProduct
    {
        $q = SupplierProduct::where('supplier_id', $supplierId)->where('is_active', true);
        if ($code !== null && trim($code) !== '' && ($r = (clone $q)->where('supplier_code', trim($code))->first())) {
            return $r;
        }

        return $name !== null && trim($name) !== '' ? (clone $q)->whereRaw('LOWER(supplier_name) = ?', [mb_strtolower(trim($name))])->first() : null;
    }
}
