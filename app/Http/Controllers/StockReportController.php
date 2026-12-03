<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\SavedReport;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\StockReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Stock and purchasing reports, CSV export and the report builder (saved reports). */
class StockReportController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly StockReportService $svc) {}

    private function filters(Request $r): array
    {
        return $r->only(['site', 'storage', 'from', 'to', 'item', 'move_type', 'days', 'method', 'interval', 'a_cut', 'b_cut', 'x_cv', 'y_cv', 'basis']) + ['only_problems' => $r->boolean('only_problems')];
    }

    private function lookups(Request $r): array
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();

        return ['sites' => $sites, 'storages' => Storage::whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'stock' => StockItem::orderBy('name')->get(['id', 'name', 'code']), 'moveTypes' => StockReportService::MOVE_TYPES];
    }

    public function setMethod(Request $r)
    {
        return $this->guard(function () use ($r) {
            $m = (string) $r->input('method');
            isset(\App\Services\CostMethodService::METHODS[$m]) || throw new \App\Support\ApiError('Choose a cost method from the list.', 'BAD_VALUE', 422);
            \App\Services\CostMethodService::setDefault($m);
            \App\Services\Audit::record('settings.cost_method', 'setting', 'cost_method', null, ['method' => $m]);

            return back()->with('ok', 'Reports now start on '.\App\Services\CostMethodService::METHODS[$m][0].'.');
        });
    }

    public function index(Request $r)
    {
        return view('stockreports.index', ['types' => StockReportService::TYPES, 'saved' => $this->svc->visibleSaved($r->user())]);
    }

    public function show(Request $r, string $type)
    {
        abort_unless(isset(StockReportService::TYPES[$type]), 404);
        $f = $this->filters($r);
        try {
            $res = $this->svc->run($r->user(), $type, $f);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        }
        if ($r->boolean('csv')) {
            return response($this->svc->csv($res), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug(StockReportService::TYPES[$type][0]).'.csv"']);
        }

        return view('stockreports.show', $this->lookups($r) + ['type' => $type, 'meta' => StockReportService::TYPES[$type], 'f' => $f, 'res' => $res, 'title' => StockReportService::TYPES[$type][0], 'saved' => null]);
    }

    public function builder(Request $r)
    {
        $type = isset(StockReportService::TYPES[$r->input('type')]) ? $r->input('type') : 'stock_balance';

        return view('stockreports.builder', $this->lookups($r) + ['types' => StockReportService::TYPES, 'type' => $type, 'columns' => $this->svc->run($r->user(), $type, [])['columns'], 'edit' => null]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            $edit = $r->filled('id') ? SavedReport::findOrFail((int) $r->input('id')) : null;
            $s = $this->svc->save($r->user(), $edit, (string) $r->input('name', ''), (string) $r->input('type', ''), $this->filters($r), $r->input('columns') ? array_values((array) $r->input('columns')) : null, $r->input('sort_col'), (string) $r->input('sort_dir', 'asc'), $r->boolean('shared'));

            return redirect()->route('stockreports.saved', $s)->with('ok', 'Report saved.');
        });
    }

    public function saved(Request $r, SavedReport $saved)
    {
        $dates = $r->only(['from', 'to']);
        try {
            $res = $this->svc->runSaved($r->user(), $saved, $dates);
        } catch (ValidationException $e) {
            return back()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        }
        if ($r->boolean('csv')) {
            return response($this->svc->csv($res), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug($saved->name).'.csv"']);
        }
        $f = ($saved->params ?? []) + $dates;

        return view('stockreports.show', $this->lookups($r) + ['type' => $saved->type, 'meta' => StockReportService::TYPES[$saved->type], 'f' => $f, 'res' => $res, 'title' => $saved->name, 'saved' => $saved]);
    }

    public function delete(Request $r, SavedReport $saved)
    {
        return $this->guard(function () use ($r, $saved) {
            $this->svc->delete($r->user(), $saved);

            return redirect()->route('stockreports.index')->with('ok', 'Report deleted.');
        });
    }
}
