<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\ConfigEntry;
use App\Models\RecipeVersion;
use App\Models\Site;
use App\Models\StockItem;
use App\Services\RecipeService;
use Illuminate\Http\Request;

/** Recipes (menu items and semi-finished items), their cost and contents, where an ingredient is used, and the theoretical-usage report. */
class RecipeController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly RecipeService $svc) {}

    public function index(Request $r)
    {
        $today = now()->toDateString();
        $counts = [];
        foreach (RecipeVersion::with('lines')->orderBy('effective_from')->get()->groupBy('scope_key') as $key => $vs) {
            $cur = $vs->filter(fn ($v) => $v->effective_from->toDateString() <= $today)->last();
            $counts[$key] = ['n' => $cur?->lines->count() ?? 0, 'next' => $vs->first(fn ($v) => $v->effective_from->toDateString() > $today)?->effective_from->toDateString()];
        }

        return view('recipes.index', ['items' => ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get(), 'counts' => $counts,
            'semis' => StockItem::where('item_type', 'semi_finished')->where('is_active', true)->orderBy('name')->get()]);
    }

    public function edit(Request $r, string $sku)
    {
        $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($sku)])->firstOrFail();
        $sizes = $this->svc->sizesOf($item->code) ?: [null];
        $derived = [];
        foreach ($sizes as $s) {
            $d = $this->svc->derive($item->code, $s);
            $d && $derived[] = ['size' => $s, 'facts' => $d, 'price' => $this->svc->priceRange($item->code, $s)];
        }
        $key = RecipeService::key($item->code);
        // cost of one portion at each store (its own ingredient costs, minus what it does not use)
        $siteCosts = [];
        $allSites = \App\Models\Site::where('is_active', true)->orderBy('name')->get();
        if ($allSites->count() > 1) {
            foreach ($allSites as $st) {
                foreach ($sizes as $s) {
                    $d = $this->svc->deriveAt($st->id, $item->code, $s);
                    $d && $siteCosts[] = ['site' => $st->name, 'size' => $s, 'cost' => $d['cost'], 'complete' => $d['complete'], 'price' => $this->svc->priceRange($item->code, $s)];
                }
            }
        }

        return view('recipes.edit', ['siteCosts' => $siteCosts, 'item' => $item, 'text' => old('recipe', $this->svc->toText($item->code)), 'canEdit' => $r->user()->allows('purchasing.manage'),
            'stock' => StockItem::where('is_active', true)->orderBy('name')->get(), 'history' => $this->svc->history($key), 'derived' => $derived, 'target' => route('recipes.save', $item->code), 'tech' => $this->svc->versionOn($key, now()->toDateString()),
            'sites' => \App\Models\Site::orderBy('name')->get(), 'storeRules' => \App\Models\RecipeStoreRule::where('scope_key', $key)->get(), 'ingredients' => ($this->svc->versionOn($key)?->lines ?? collect())->map(fn ($l) => ['id' => $l->stock_item_id, 'name' => StockItem::find($l->stock_item_id)?->name])->unique('id')->values(), 'back' => route('recipes.index'),
            'heading' => e($item->name).' <code>'.e($item->code).'</code>', 'yield' => null, 'unit' => null]);
    }

    public function save(Request $r, string $sku)
    {
        return $this->guard(function () use ($r, $sku) {
            $n = $this->svc->save($r->user(), $sku, (string) $r->input('recipe', ''), $r->input('effective_from'), $r->input('reason'), $r->only(['usage_norm', 'output_norm', 'writeoff_method', 'instructions', 'organoleptic', 'serving', 'cook_minutes', 'cook_minutes_peak']));

            return redirect()->route('recipes.edit', $sku)->with('ok', "Recipe saved ($n ingredient".($n === 1 ? '' : 's').').');
        });
    }

    public function storeRules(Request $r, string $sku)
    {
        return $this->guard(function () use ($r, $sku) {
            $n = $this->svc->saveStoreRules($r->user(), $sku, (array) $r->input('site', []));

            return redirect()->route('recipes.edit', $sku)->with('ok', $n ? 'Store settings saved.' : 'Every store now uses the recipe as it is.');
        });
    }

    public function stockEdit(Request $r, StockItem $item)
    {
        $key = 'stock:'.$item->id;
        $v = $this->svc->versionOn($key);
        $f = $v ? $this->svc->facts($v->lines->all(), 1 / max($v->yield_qty, 0.0001), now()->toDateString()) : null;
        if ($f) {
            $f['allergens'] = \App\Models\AllergenGroup::whereIn('id', $f['allergens'])->orderBy('name')->pluck('name')->all();
            $f['effective_from'] = $v->effective_from->toDateString();
        }

        return view('recipes.edit', ['item' => $item, 'text' => old('recipe', $v ? $this->svc->linesText($v) : ''), 'canEdit' => $r->user()->allows('purchasing.manage'),
            'stock' => StockItem::where('is_active', true)->where('id', '!=', $item->id)->orderBy('name')->get(), 'history' => $this->svc->history($key), 'derived' => $f ? [['size' => null, 'facts' => $f, 'price' => null]] : [],
            'target' => route('recipes.stock.save', $item), 'back' => route('recipes.index'), 'heading' => e($item->name).' <code>'.e($item->code).'</code> (per 1 '.e($item->unit).')',
            'yield' => old('yield', $v?->yield_qty), 'unit' => $item->unit, 'semi' => $item->item_type === 'semi_finished']);
    }

    public function stockSave(Request $r, StockItem $item)
    {
        return $this->guard(function () use ($r, $item) {
            $n = $this->svc->saveStock($r->user(), $item, (string) $r->input('recipe', ''), $r->input('yield'), $r->input('effective_from'), $r->input('reason'));

            return redirect()->route('recipes.stock', $item)->with('ok', "Production recipe saved ($n ingredient".($n === 1 ? '' : 's').').');
        });
    }

    public function whereUsed(Request $r)
    {
        $item = $r->filled('item') ? StockItem::find((int) $r->input('item')) : null;

        return view('recipes.where_used', ['stock' => StockItem::orderBy('name')->get(), 'item' => $item, 'used' => $item ? $this->svc->whereUsed($item->id) : []]);
    }

    public function usage(Request $r)
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : now()->subDays(6)->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : now()->toDateString();
        $siteId = $r->filled('site') ? (int) $r->input('site') : null;

        return view('recipes.usage', ['sites' => $sites, 'from' => $from, 'to' => $to, 'siteId' => $siteId] + $this->svc->usage($r->user(), $from, $to, $siteId));
    }
}
