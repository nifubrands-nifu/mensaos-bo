<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stock comes out when each sale syncs. A closed sale takes each sold menu item's recipe (at the sale's date) times the quantity out of the revenue storage
 * it deducts from, at that storage's cost. Which storage: one that deducts for the sale's terminal and category, else one that sells the category, else the
 * only revenue storage with no list. The sale is the unit of work, so a re-sent sale only posts the difference, a voided sale puts everything back, and
 * nothing is posted twice. The books follow the stock ledger (cost of sales is posted from the movements), so accounting is unchanged by when stock comes out.
 * Sales with no recipe or no storage to take them are counted and left out. A revenue storage may go below zero, because the till cannot refuse a sale; the count shows it.
 */
class SaleDepletionService
{
    public const REF = 'sale_sync';

    /** Does this storage list (comma separated) contain the value? A blank list contains nothing. */
    private static function listed(?string $list, ?string $v): bool
    {
        $v = mb_strtolower(trim((string) $v));

        return $v !== '' && collect(explode(',', (string) $list))->map(fn ($x) => mb_strtolower(trim($x)))->filter()->contains($v);
    }

    /** @var array<string, string>|null production place code (lower case) => its type (kitchen, bar…) */
    private ?array $placeTypes = null;

    private function placeType(?string $code): string
    {
        $this->placeTypes ??= \App\Models\ConfigEntry::where('entity', 'production_place')->get()->mapWithKeys(fn ($e) => [mb_strtolower($e->code) => (string) ($e->data['type'] ?? '')])->all();

        return $this->placeTypes[mb_strtolower(trim((string) $code))] ?? '';
    }

    /** @var \Illuminate\Support\Collection<int, \App\Models\ConfigEntry>|null */
    private $setups = null;

    /** The store code a production place setup gives this place at this site, or null. A setup for the site itself beats one for every site. */
    private function setupStorage(int $siteId, string $place): ?string
    {
        $this->setups ??= \App\Models\ConfigEntry::where('entity', 'place_setup')->where('is_active', true)->get();
        $mine = $this->setups->filter(fn ($e) => ($e->data['target'] ?? '') === 'place' && mb_strtolower((string) ($e->data['place'] ?? '')) === mb_strtolower($place) && trim((string) ($e->data['storage'] ?? '')) !== ''
            && (! $e->site_ids || in_array($siteId, array_map('intval', $e->site_ids), true)));
        $one = $mine->first(fn ($e) => $e->site_ids) ?? $mine->first();

        return $one ? trim((string) $one->data['storage']) : null;
    }

    /** Does this storage list (place codes, or `type:bar`) take that production place? */
    private function takesPlace(?string $list, string $place): bool
    {
        $type = $this->placeType($place);

        return collect(explode(',', (string) $list))->map(fn ($x) => mb_strtolower(trim($x)))->filter()->contains(fn ($x) => $x === mb_strtolower($place) || ($type !== '' && $x === 'type:'.$type));
    }

    /**
     * The revenue storage a sale deducts from, decided only by the production place of the item (or of the modifier option): a storage lists the
     * places, or the types of place (`type:bar`), it serves. A storage with no list serves every place no other storage claims. A line with no
     * production place (a sale from an old till) takes nothing and is counted as skipped. Null when none or several could.
     */
    public function storageFor(int $siteId, ?string $place, ?string $terminal = null): ?Storage
    {
        $place = trim((string) $place);
        if ($place === '') {
            return null;
        }
        $all = Storage::where('site_id', $siteId)->where('purpose', 'revenue')->where('is_active', true)->orderBy('id')->get();
        // The production place's own setup for this site (Tools > Production place setup) names its store, and wins over the stores' lists.
        if (($code = $this->setupStorage($siteId, $place)) && ($named = $all->first(fn ($s) => mb_strtolower($s->code) === mb_strtolower($code)))) {
            return $named;
        }
        foreach ($all as $s) {      // a storage that names this terminal (and, if it lists places, this one)
            if (self::listed($s->sale_terminals, $terminal) && (trim((string) $s->production_places) === '' || $this->takesPlace($s->production_places, $place))) {
                return $s;
            }
        }
        foreach ($all as $s) {      // a storage that serves this place, for any terminal
            if (trim((string) $s->sale_terminals) === '' && $this->takesPlace($s->production_places, $place)) {
                return $s;
            }
        }
        $open = $all->filter(fn ($s) => trim((string) $s->production_places) === '' && trim((string) $s->sale_terminals) === '');

        return $open->count() === 1 ? $open->first() : null;
    }

    /** @var array<string, string>|null item code (lower case) => production place, from the item configuration */
    private ?array $itemPlaces = null;

    /** The place an item is configured to be made at, for lines an old till sent without one. */
    private function placeOfSku(?string $sku): ?string
    {
        $this->itemPlaces ??= \App\Models\ConfigEntry::where('entity', 'item')->where('is_active', true)->get(['code', 'data'])
            ->mapWithKeys(fn ($e) => [mb_strtolower((string) $e->code) => trim((string) ($e->data['production_place'] ?? ''))])->filter()->all();

        return $this->itemPlaces[mb_strtolower(trim((string) $sku))] ?? null;
    }

    /**
     * What a sale uses, per storage and stock item.
     *
     * @return array{use: array<string, array{storage: int, item: int, qty: float}>, skipped: int}
     */
    public function usageOf(Sale $sale): array
    {
        $rows = DB::table('sale_lines')->where('sale_lines.sale_id', $sale->id)
            ->leftJoin('recipe_versions', function ($j) use ($sale) {
                $date = ($sale->business_date ?? $sale->closed_at)?->toDateString() ?? now()->toDateString();
                $j->where('recipe_versions.scope', 'menu')->whereRaw('lower(recipe_versions.item_sku) = lower(sale_lines.sku)')
                    ->whereRaw('recipe_versions.effective_from = (select max(v2.effective_from) from recipe_versions v2 where v2.scope_key = recipe_versions.scope_key and v2.effective_from <= ?)', [$date]);
            })->leftJoin('recipe_lines', function ($j) {
                $j->on('recipe_lines.recipe_version_id', '=', 'recipe_versions.id')->where(fn ($w) => $w->whereNull('recipe_lines.size')->orWhereRaw('lower(recipe_lines.size) = lower(coalesce(sale_lines.size, \'\'))'));
            })->get(['sale_lines.production_place as place', 'sale_lines.qty as sold', 'recipe_lines.stock_item_id as item', 'recipe_lines.qty as per', 'recipe_versions.writeoff_method as method', 'sale_lines.sku as sku', 'sale_lines.id as lid', 'recipe_versions.scope_key as sk']);
        $use = [];
        $skipped = 0;
        // A line an old till sent without a production place is given the place its item is configured with.
        foreach ($rows as $r) {
            if (trim((string) $r->place) === '') {
                $r->place = $this->placeOfSku($r->sku);
            }
        }
        // Ingredients by store: what this site does not use of a recipe, and the write-off method it uses instead of the recipe's own.
        $rules = \App\Models\RecipeStoreRule::where('site_id', $sale->site_id)->whereIn('scope_key', $rows->pluck('sk')->filter()->unique())->get();
        $off = $rules->whereNotNull('stock_item_id')->mapWithKeys(fn ($r) => [$r->scope_key.'|'.$r->stock_item_id => true])->all();
        $methodAt = $rules->whereNull('stock_item_id')->pluck('writeoff_method', 'scope_key')->all();
        foreach ($rows as $r) {
            if ($r->sk && isset($methodAt[$r->sk])) {
                $r->method = $methodAt[$r->sk];
            }
        }
        $rows = $rows->reject(fn ($r) => $r->item && $r->method !== 'ready' && isset($off[$r->sk.'|'.$r->item]))->values();
        // A recipe written off as "the ready item" takes the finished product itself (the stock item coded like the menu item, made in advance) instead of its
        // ingredients. Without such a stock item it falls back to the ingredients, so stock never silently stays put.
        $ready = [];
        foreach ($rows->where('method', 'ready')->pluck('sku')->unique() as $sku) {
            $id = \App\Models\StockItem::whereRaw('lower(code) = ?', [mb_strtolower((string) $sku)])->value('id');
            $id && $ready[mb_strtolower((string) $sku)] = (int) $id;
        }
        $done = [];
        foreach ($rows as $r) {
            if ($r->method === 'ready' && isset($ready[mb_strtolower((string) $r->sku)])) {
                $rid = $ready[mb_strtolower((string) $r->sku)];
                $st = $this->storageFor($sale->site_id, $r->place, $sale->terminal_code);
                if (! $st) {
                    $skipped++;

                    continue;
                }
                $mark = $r->lid;
                $done[$mark] = ($done[$mark] ?? 0) + 1;
                if ($done[$mark] > 1) {
                    continue;      // one line per sold row, not per ingredient row
                }
                $k = $st->id.':'.$rid;
                $use[$k] = ['storage' => $st->id, 'item' => $rid, 'qty' => ($use[$k]['qty'] ?? 0) + (float) $r->sold];

                continue;
            }
            $st = $r->item ? $this->storageFor($sale->site_id, $r->place, $sale->terminal_code) : null;
            if (! $r->item || ! $st) {
                $skipped++;

                continue;
            }
            $k = $st->id.':'.$r->item;
            $use[$k] = ['storage' => $st->id, 'item' => (int) $r->item, 'qty' => ($use[$k]['qty'] ?? 0) + (float) $r->sold * (float) $r->per];
        }

        // The choices made on each line (toppings, extras, ingredients taken off) take their own stock: the portions above what the item includes, times the quantity sold.
        $map = $this->modifierStock();
        if ($map) {
            foreach (DB::table('sale_lines')->where('sale_id', $sale->id)->whereNotNull('modifiers')->get(['production_place', 'sku', 'qty', 'modifiers']) as $line) {
                $line->production_place = trim((string) $line->production_place) !== '' ? $line->production_place : $this->placeOfSku($line->sku);
                foreach ((array) json_decode((string) $line->modifiers, true) as $m) {
                    // an option made with the main item comes out of the item's store; one made at its own place comes out of that place's store
                    $st = $this->storageFor($sale->site_id, ($m['production_place'] ?? null) ?: $line->production_place, $sale->terminal_code);
                    if (! $st) {
                        continue;
                    }
                    $hits = $map[mb_strtolower(trim((string) ($m['name'] ?? '')))] ?? [];
                    $portions = ((float) ($m['qty'] ?? 1) - (float) ($m['default_qty'] ?? 0)) * (! empty($m['half']) ? 0.5 : 1);
                    if (abs($portions) < 0.00001) {
                        continue;
                    }
                    // an option can use several stock items (and a negative line puts stock back: choosing oat milk instead of the default milk)
                    foreach (array_values($hits) as $hit) {
                        $k = $st->id.':'.$hit['item'];
                        $use[$k] = ['storage' => $st->id, 'item' => $hit['item'], 'qty' => round(($use[$k]['qty'] ?? 0) + $portions * $hit['qty'] * (float) $line->qty, 4)];
                    }
                }
            }
        }

        return ['use' => $use, 'skipped' => $skipped];
    }

    /**
     * The stock each modifier option uses, from the modifier groups' "stock use" lines (`Option | STOCKCODE | quantity`), by lower-case option name.
     *
     * @return array<string, list<array{item: int, qty: float}>>
     */
    public function modifierStock(): array
    {
        $out = [];
        $codes = null;
        foreach (\App\Models\ConfigEntry::where('entity', 'modifier_group')->where('is_active', true)->get() as $g) {
            foreach (preg_split('/\R/', (string) ($g->data['stock_use'] ?? '')) as $line) {
                $p = array_map('trim', explode('|', $line));
                if (count($p) < 3 || $p[0] === '' || ! is_numeric($p[2])) {
                    continue;
                }
                $codes ??= \App\Models\StockItem::pluck('id', 'code')->mapWithKeys(fn ($id, $c) => [mb_strtolower((string) $c) => (int) $id])->all();
                $id = $codes[mb_strtolower($p[1])] ?? null;
                $id && $out[mb_strtolower($p[0])][$id.'@'.$g->id.'@'.$p[2]] = ['item' => $id, 'qty' => (float) $p[2]];
            }
        }

        return $out;
    }

    /** Stock already taken for a sale, net, per storage and item (negative = taken out). */
    private function taken(Sale $sale): array
    {
        $out = [];
        foreach (StockLedger::where('ref_type', self::REF)->where('ref_id', $sale->id)->get(['storage_id', 'stock_item_id', 'qty']) as $r) {
            $k = $r->storage_id.':'.$r->stock_item_id;
            $out[$k] = round(($out[$k] ?? 0) + (float) $r->qty, 3);
        }

        return $out;
    }

    /**
     * Make the stock taken for a sale match what the sale uses now: nothing for a voided sale. Returns the number of stock movements made.
     * Sales of a shift that was accepted under the old way (stock taken at acceptance) are left alone.
     */
    public function sync(Sale $sale, ?User $by = null): int
    {
        if ($sale->pos_shift_id && StockLedger::where('ref_type', 'shift_sales')->whereIn('ref_id', DB::table('shifts')->where('site_id', $sale->site_id)->where('pos_shift_id', $sale->pos_shift_id)->pluck('id'))->exists()) {
            return 0;
        }
        $want = $sale->status === 'closed' ? $this->usageOf($sale)['use'] : [];
        $have = $this->taken($sale);
        $n = 0;
        foreach (array_unique(array_merge(array_keys($want), array_keys($have))) as $k) {
            [$storage, $item] = array_map('intval', explode(':', $k));
            $delta = round(-(float) ($want[$k]['qty'] ?? 0) - (float) ($have[$k] ?? 0), 3);     // what must still be added to the ledger
            if (abs($delta) < 0.0005) {
                continue;
            }
            $cost = $delta > 0 ? StockLedger::where('ref_type', self::REF)->where('ref_id', $sale->id)->where('storage_id', $storage)->where('stock_item_id', $item)->where('qty', '<', 0)->orderByDesc('id')->value('unit_cost_cents') : null;   // back at the cost it left at
            StockLedger::create(['site_id' => $sale->site_id, 'storage_id' => $storage, 'stock_item_id' => $item, 'qty' => $delta, 'unit_cost_cents' => $cost, 'type' => 'sale', 'ref_type' => self::REF, 'ref_id' => $sale->id,
                'reason' => ($delta < 0 ? 'Sale ' : 'Sale put back ').'#'.$sale->pos_order_id, 'user_id' => $by?->id]);
            $n++;
        }

        return $n;
    }
}
