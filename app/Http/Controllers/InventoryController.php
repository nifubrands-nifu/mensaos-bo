<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AccountingCategory;
use App\Models\AllergenGroup;
use App\Models\Employee;
use App\Models\ItemBarcode;
use App\Models\PackingUnit;
use App\Models\Site;
use App\Models\StockBalance;
use App\Models\StockGroup;
use App\Models\StockItem;
use App\Models\StockLevel;
use App\Models\Storage;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\Tag;
use App\Models\TagGroup;
use App\Services\ItemMasterService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use App\Support\TreeRows;
use Illuminate\Http\Request;

/** Item master and storages: items in full, groups, categories, allergens, tags, packing units, barcodes, supplier products, levels. */
class InventoryController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ItemMasterService $master, private readonly StorageService $storages, private readonly PurchasingService $purchasing) {}

    private function done(string $message, callable $fn, ?string $to = null)
    {
        return $this->guard(function () use ($message, $fn, $to) {
            $fn();

            return ($to ? redirect($to) : back())->with('ok', $message);
        });
    }

    public function items(Request $r)
    {
        $q = StockItem::query()->orderBy('name');
        $r->filled('q') && $q->where(fn ($w) => $w->where('name', 'like', '%'.$r->input('q').'%')->orWhere('code', 'like', '%'.$r->input('q').'%')->orWhere('quick_code', $r->input('q'))
            ->orWhereIn('id', ItemBarcode::where('barcode', $r->input('q'))->select('stock_item_id')));
        if ($r->filled('group')) {
            $q->whereIn('stock_group_id', $this->master->descendants((int) $r->input('group')));
        }
        $r->filled('type') && $q->where('item_type', $r->input('type'));
        $r->filled('tag') && $q->whereJsonContains('tag_ids', (int) $r->input('tag'));

        $rows = $q->limit(2000)->get();
        $flat = $r->input('view') === 'flat';
        $leaves = [];
        foreach ($rows as $i) {
            $leaves[(int) $i->stock_group_id][] = ['i' => $i, 'qty' => 1];
        }
        $branch = $r->filled('group') ? $this->master->descendants((int) $r->input('group')) : null;
        $groups = StockGroup::orderBy('position')->orderBy('name')->get()->when($branch, fn ($c) => $c->filter(fn ($g) => in_array($g->id, $branch, true)));
        $nodes = $flat ? [] : TreeRows::build($groups, $leaves, [], 'No group');

        return view('inventory.items', ['rows' => $rows, 'nodes' => $nodes, 'flat' => $flat, 'tree' => $this->master->tree(), 'types' => ItemMasterService::TYPES, 'tags' => Tag::with('group')->orderBy('name')->get(), 'f' => $r->only(['q', 'group', 'type', 'tag', 'view']),
            'groupNames' => StockGroup::pluck('name', 'id'), 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    public function item(Request $r, StockItem $item)
    {
        $storageIds = Storage::where('is_active', true)->get();
        $balances = StockBalance::where('stock_item_id', $item->id)->get()->keyBy('storage_id');

        return view('inventory.item', [
            'i' => $item, 'tree' => $this->master->tree(), 'types' => ItemMasterService::TYPES, 'units' => PurchasingService::UNITS, 'categories' => AccountingCategory::where('is_active', true)->orderBy('name')->get(), 'allergens' => AllergenGroup::where('is_active', true)->orderBy('name')->get(),
            'tagGroups' => TagGroup::with(['tags' => fn ($q) => $q->where('is_active', true)->orderBy('name')])->orderBy('name')->get(), 'packing' => PackingUnit::where('stock_item_id', $item->id)->orderBy('id')->get(), 'barcodes' => ItemBarcode::where('stock_item_id', $item->id)->get(),
            'supplierProducts' => SupplierProduct::where('stock_item_id', $item->id)->get(), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'supplierNames' => Supplier::pluck('name', 'id'), 'storages' => $storageIds, 'siteNames' => Site::pluck('name', 'id'),
            'balances' => $balances, 'levels' => StockLevel::where('stock_item_id', $item->id)->get()->keyBy('storage_id'), 'markup' => $this->master->effectiveMarkup($item), 'canEdit' => $r->user()->allows('purchasing.manage'),
            'suggested' => $storageIds->mapWithKeys(fn ($s) => [$s->id => $this->master->suggestedPrice($item, $s->id)]),
        ]);
    }

    public function saveItem(Request $r, ?StockItem $item = null)
    {
        return $this->guard(function () use ($r, $item) {
            $in = $r->all() + ['is_active' => $r->boolean('is_active')];
            foreach (['fixed_price', 'sold_by_weight', 'tracks_batches'] as $b) {
                $in[$b] = $r->boolean($b);
            }
            $in['allergen_ids'] = (array) $r->input('allergen_ids', []);
            $in['tag_ids'] = array_values(array_filter((array) $r->input('tag_ids', [])));
            $i = $this->purchasing->saveStockItem($r->user(), $item, $in);

            return redirect()->route('inventory.item', $i)->with('ok', 'Saved.');
        });
    }

    public function levels(Request $r, StockItem $item)
    {
        return $this->done('Levels saved.', function () use ($r, $item) {
            foreach ((array) $r->input('levels', []) as $storageId => $v) {
                $this->master->setLevels($r->user(), $item, (int) $storageId, $v['min'] ?? null, $v['max'] ?? null);
            }
        });
    }

    public function packing(Request $r, StockItem $item)
    {
        return $this->done('Packing unit saved.', fn () => $this->master->savePacking($r->user(), $item, $r->filled('id') ? PackingUnit::findOrFail($r->input('id')) : null, $r->all() + ['is_receiving' => $r->boolean('is_receiving'), 'is_active' => ! $r->has('id') || $r->boolean('is_active')]));
    }

    public function barcode(Request $r, StockItem $item)
    {
        return $this->done('Barcode added.', function () use ($r, $item) {
            $code = (string) $r->input('barcode');
            if ($r->boolean('generate')) {
                $code = $this->master->weighedBarcode($item, (float) $r->input('qty', 1), $r->input('mode') === 'piece');
            }
            $this->master->addBarcode($r->user(), $item, $code, $r->filled('packing_unit_id') ? (int) $r->input('packing_unit_id') : null);
        });
    }

    public function removeBarcode(Request $r, ItemBarcode $barcode)
    {
        return $this->done('Barcode removed.', fn () => $this->master->removeBarcode($r->user(), $barcode));
    }

    public function supplierProduct(Request $r, StockItem $item)
    {
        return $this->done('Saved.', fn () => $this->master->saveSupplierProduct($r->user(), $r->filled('id') ? SupplierProduct::findOrFail($r->input('id')) : null, $r->all() + ['stock_item_id' => $item->id, 'is_active' => ! $r->has('id') || $r->boolean('is_active')]));
    }

    public function lookup(Request $r)
    {
        $hit = $this->master->lookup((string) $r->input('code'));

        return response()->json($hit ? ['item' => $hit['item']->only(['id', 'code', 'name', 'unit']), 'qty' => $hit['qty'], 'unit' => $hit['unit']?->only(['code', 'name', 'qty_base'])] : ['item' => null]);
    }

    public function tagBulk(Request $r)
    {
        return $this->done('Tags updated.', fn () => $this->master->tagItems($r->user(), array_map('intval', (array) $r->input('items', [])), array_map('intval', (array) $r->input('tags', [])), (string) $r->input('mode')));
    }

    // ---- groups and small books

    public function groups(Request $r)
    {
        $all = StockGroup::orderBy('position')->orderBy('name')->get();
        $counts = StockItem::selectRaw('stock_group_id, count(*) c')->groupBy('stock_group_id')->pluck('c', 'stock_group_id');
        $leaves = [];
        foreach ($counts as $gid => $c) {
            $leaves[(int) $gid] = array_fill(0, (int) $c, []);   // only the number matters on this page
        }
        $nodes = array_values(array_filter(TreeRows::build($all, $leaves), fn ($n) => $n['kind'] === 'group' && $n['group']->id !== 0));
        $new = $r->filled('parent') ? (int) $r->input('parent') : null;

        return view('inventory.groups', ['nodes' => $nodes, 'newParent' => $new, 'tree' => $this->master->tree(), 'edit' => $r->filled('edit') ? StockGroup::find($r->input('edit')) : null, 'categories' => AccountingCategory::where('is_active', true)->orderBy('name')->get(),
            'counts' => StockItem::selectRaw('stock_group_id, count(*) c')->groupBy('stock_group_id')->pluck('c', 'stock_group_id'), 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    public function saveGroup(Request $r)
    {
        return $this->done('Group saved.', fn () => $this->master->saveGroup($r->user(), $r->filled('id') ? StockGroup::findOrFail($r->input('id')) : null, $r->all() + ['fixed_price' => $r->boolean('fixed_price'), 'is_active' => $r->boolean('is_active')]), route('inventory.groups'));
    }

    public function applyGroup(Request $r, StockGroup $group)
    {
        return $this->guard(function () use ($r, $group) {
            $res = $this->master->applyGroup($r->user(), $group, (array) $r->input('fields', []), $r->boolean('replace'));

            return back()->with('ok', "Applied to {$res['items']} item(s); {$res['changed']} changed.");
        });
    }

    public function setup(Request $r)
    {
        return view('inventory.setup', ['categories' => AccountingCategory::orderBy('name')->get(), 'allergens' => AllergenGroup::orderBy('name')->get(), 'tagGroups' => TagGroup::with('tags')->orderBy('name')->get(), 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    public function saveCategory(Request $r)
    {
        return $this->done('Saved.', fn () => $this->master->saveCategory($r->user(), $r->filled('id') ? AccountingCategory::findOrFail($r->input('id')) : null, $r->all() + ['is_main' => $r->boolean('is_main'), 'is_active' => ! $r->has('id') || $r->boolean('is_active')]));
    }

    public function saveAllergen(Request $r)
    {
        return $this->done('Saved.', fn () => $this->master->saveAllergen($r->user(), $r->filled('id') ? AllergenGroup::findOrFail($r->input('id')) : null, $r->all() + ['is_active' => ! $r->has('id') || $r->boolean('is_active')]));
    }

    public function saveTagGroup(Request $r)
    {
        return $this->done('Saved.', fn () => $this->master->saveTagGroup($r->user(), $r->filled('id') ? TagGroup::findOrFail($r->input('id')) : null, $r->all() + ['multiple' => $r->boolean('multiple')]));
    }

    public function saveTag(Request $r, TagGroup $group)
    {
        return $this->done('Saved.', fn () => $this->master->saveTag($r->user(), $group, $r->filled('id') ? Tag::findOrFail($r->input('id')) : null, $r->all() + ['is_active' => ! $r->has('id') || $r->boolean('is_active')]));
    }

    // ---- storages

    public function storageIndex(Request $r)
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();

        return view('inventory.storages', ['sites' => $sites, 'rows' => Storage::whereIn('site_id', $sites->pluck('id'))->orderBy('site_id')->orderBy('code')->get(), 'kinds' => StorageService::KINDS,
            'edit' => $r->filled('edit') ? Storage::find($r->input('edit')) : null, 'employees' => Employee::whereIn('status', ['active', 'suspended'])->orderBy('display_name')->get(['id', 'display_name']),
            'resp' => \Illuminate\Support\Facades\DB::table('storage_responsibles')->get()->groupBy('storage_id'), 'names' => Employee::pluck('display_name', 'id'),
            'value' => StockBalance::selectRaw('storage_id, sum(qty * avg_cost) v')->groupBy('storage_id')->pluck('v', 'storage_id'), 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    public function saveStorage(Request $r)
    {
        return $this->done('Storage saved.', fn () => $this->storages->save($r->user(), $r->filled('id') ? Storage::findOrFail($r->input('id')) : null, $r->all() + ['is_default' => $r->boolean('is_default'), 'is_active' => ! $r->has('id') || $r->boolean('is_active')]), route('inventory.storages'));
    }

    public function responsible(Request $r, Storage $storage)
    {
        return $this->done('Done.', fn () => $r->input('remove')
            ? $this->storages->removeResponsible($r->user(), $storage, (int) $r->input('employee_id'))
            : $this->storages->addResponsible($r->user(), $storage, (int) $r->input('employee_id')));
    }
}
