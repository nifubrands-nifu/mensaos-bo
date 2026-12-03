<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\CustodyPeriod;
use App\Models\Employee;
use App\Models\Handover;
use App\Models\Site;
use App\Models\Storage;
use App\Services\CustodyService;
use Illuminate\Http\Request;

/** Who has each storage in their care, and handovers between them. */
class CustodyController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $u = $r->user();
        $svc = app(CustodyService::class);
        $sites = Site::visibleTo($u)->where('is_active', true)->get();
        $storages = Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get();
        $holding = $storages->mapWithKeys(fn ($s) => [$s->id => $svc->custodians($svc->current($s->id))]);

        return view('custody.index', ['storages' => $storages, 'holding' => $holding, 'siteNames' => Site::pluck('name', 'id'), 'names' => Employee::pluck('display_name', 'id'),
            'employees' => Employee::whereIn('status', ['active', 'suspended'])->orderBy('display_name')->get(['id', 'display_name']),
            'handovers' => Handover::whereIn('site_id', $sites->pluck('id'))->orderByDesc('id')->limit(60)->get(), 'storageNames' => Storage::pluck('name', 'id'),
            'since' => CustodyPeriod::whereNull('closed_at')->pluck('opened_at', 'storage_id')]);
    }

    private function act(string $msg, callable $fn)
    {
        return $this->guard(function () use ($msg, $fn) {
            $fn();

            return back()->with('ok', $msg);
        });
    }

    public function set(Request $r)
    {
        $st = Storage::findOrFail((int) $r->input('storage_id'));

        return $this->act('Custody set.', fn () => app(CustodyService::class)->setInitial($r->user(), $st, (array) $r->input('employee_ids', [])));
    }

    public function start(Request $r)
    {
        $st = Storage::findOrFail((int) $r->input('storage_id'));

        return $this->guard(function () use ($r, $st) {
            $h = app(CustodyService::class)->start($r->user(), $st, (array) $r->input('incoming_ids', []), $r->input('note'));

            return redirect()->route('stockctl.count', $h->stock_count_id)->with('ok', 'Handover started. Count the storage, submit the count, then sign the handover.');
        });
    }

    public function sign(Request $r, Handover $handover)
    {
        return $this->act('Handover signed. Custody has moved.', fn () => app(CustodyService::class)->sign($r->user(), $handover));
    }

    public function cancel(Request $r, Handover $handover)
    {
        return $this->act('Handover cancelled.', fn () => app(CustodyService::class)->cancel($r->user(), $handover, (string) $r->input('reason')));
    }
}
