<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\StockItem;
use App\Models\Supplier;
use App\Models\SupplierPriceList;
use App\Services\SupplierPriceService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Supplier price lists, their import, and the comparison report. The rules live in SupplierPriceService. */
class SupplierPriceController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly SupplierPriceService $svc) {}

    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    private function rows(Request $r): array
    {
        return array_values((array) $r->input('lines', []));
    }

    public function index(Request $r)
    {
        $rows = SupplierPriceList::when($r->filled('supplier_id'), fn ($q) => $q->where('supplier_id', (int) $r->input('supplier_id')))->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->orderByDesc('effective_from')->orderByDesc('id')->limit(300)->get();

        return view('prices.index', ['rows' => $rows, 'suppliers' => Supplier::orderBy('name')->get(['id', 'name', 'is_active']), 'statuses' => SupplierPriceService::STATUSES, 'can' => $r->user()->allows('purchasing.manage'), 'counts' => \App\Models\SupplierPriceListLine::selectRaw('supplier_price_list_id, count(*) n')->groupBy('supplier_price_list_id')->pluck('n', 'supplier_price_list_id')]);
    }

    public function create(Request $r)
    {
        abort_unless($r->user()->allows('purchasing.manage'), 403);

        return view('prices.form', ['list' => null, 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'stock' => StockItem::where('is_active', true)->orderBy('name')->get(), 'existing' => collect()]);
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->svc->save($r->user(), null, (int) $r->input('supplier_id'), (string) $r->input('name'), $r->input('effective_from'), $r->input('note'), $this->rows($r));

            return redirect()->route('spl.show', $x)->with('ok', 'Saved as a draft.');
        });
    }

    public function show(Request $r, SupplierPriceList $list)
    {
        return view('prices.show', ['list' => $list->load('lines'), 'supplier' => Supplier::find($list->supplier_id), 'items' => StockItem::get(['id', 'name', 'code', 'unit'])->keyBy('id'), 'can' => $r->user()->allows('purchasing.manage'), 'canApprove' => $r->user()->allows('purchasing.approve'),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'stock' => StockItem::where('is_active', true)->orderBy('name')->get(), 'statuses' => SupplierPriceService::STATUSES]);
    }

    public function update(Request $r, SupplierPriceList $list)
    {
        return $this->guard(function () use ($r, $list) {
            $this->svc->save($r->user(), $list, (int) $r->input('supplier_id'), (string) $r->input('name'), $r->input('effective_from'), $r->input('note'), $this->rows($r));

            return back()->with('ok', 'Saved.');
        });
    }

    public function act(Request $r, SupplierPriceList $list, string $action)
    {
        return $this->done(ucfirst($action).' done.', fn () => $this->svc->act($r->user(), $list, $action, $r->input('reason'), $r->input('effective_to')));
    }

    public function copy(Request $r, SupplierPriceList $list)
    {
        return $this->guard(function () use ($r, $list) {
            $x = $this->svc->copy($r->user(), $list, $r->input('percent'), $r->input('effective_from'), $r->input('name'));

            return redirect()->route('spl.show', $x)->with('ok', 'A draft was made from '.$list->number.'. Check the prices, then submit it.');
        });
    }

    public function export(Request $r, SupplierPriceList $list)
    {
        return response($this->svc->csv($list), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug($list->number ?: 'price-list').'.csv"']);
    }

    public function importForm(Request $r)
    {
        abort_unless($r->user()->allows('purchasing.manage'), 403);

        return view('prices.import', ['suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'result' => null]);
    }

    public function import(Request $r)
    {
        abort_unless($r->user()->allows('purchasing.manage'), 403);

        return $this->guard(function () use ($r) {
            $r->validate(['file' => ['required', 'file', 'max:2048']]);
            $res = $this->svc->import($r->user(), (int) $r->input('supplier_id'), (string) $r->input('name'), $r->input('effective_from'), (string) file_get_contents($r->file('file')->getRealPath()));
            if ($res['list']) {
                return redirect()->route('spl.show', $res['list'])->with('ok', $res['rows'].' prices imported as a draft.');
            }

            return view('prices.import', ['suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'result' => $res]);
        });
    }

    public function compare(Request $r)
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('date')) ? $r->input('date') : now()->toDateString();
        $data = $this->svc->comparison($date, $r->filled('supplier_id') ? (int) $r->input('supplier_id') : null);
        if ($r->boolean('csv')) {
            $f = fopen('php://temp', 'r+');
            fputcsv($f, array_merge(['item_code', 'item', 'unit'], $data['suppliers']->values()->all(), ['cheapest']), ',', '"', '');
            foreach ($data['rows'] as $row) {
                fputcsv($f, array_merge([$row['item']->code, \App\Services\BookingService::safe($row['item']->name), $row['item']->unit], $data['suppliers']->keys()->map(fn ($id) => isset($row['prices'][$id]) ? number_format($row['prices'][$id]['price_cents'] / 100, 2, '.', '') : '')->all(), [$row['cheapest'] ? ($data['suppliers'][$row['cheapest']] ?? '') : '']), ',', '"', '');
            }
            rewind($f);

            return response(stream_get_contents($f), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="supplier-prices-'.$date.'.csv"']);
        }

        return view('prices.compare', $data + ['filterSupplier' => $r->input('supplier_id'), 'allSuppliers' => Supplier::orderBy('name')->get(['id', 'name'])]);
    }

    public function history(Request $r, StockItem $item)
    {
        return view('prices.history', ['item' => $item, 'rows' => $this->svc->history($item->id), 'suppliers' => Supplier::pluck('name', 'id')]);
    }
}
