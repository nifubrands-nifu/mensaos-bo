<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Requisition;
use App\Models\Site;
use App\Models\StockItem;
use App\Services\RequisitionService;
use Illuminate\Http\Request;

/** Requisitions between sites. The rules live in RequisitionService. */
class RequisitionController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly RequisitionService $svc) {}

    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    private function lines(Request $r): array
    {
        return array_values((array) $r->input('lines', []));
    }

    public function index(Request $r)
    {
        $dr = \App\Support\DateRange::parse($r->all());
        $rows = $this->svc->recent($r->user(), $r->input('status') ?: null, 200, $dr);

        return view('requisitions.index', ['dr' => $dr, 'rows' => $rows, 'siteNames' => Site::pluck('code', 'id'), 'can' => $r->user()->allows('requisitions.manage'), 'statuses' => RequisitionService::STATUSES]);
    }

    public function create(Request $r)
    {
        abort_unless($r->user()->allows('requisitions.manage'), 403);
        $ids = $r->user()->siteIds();

        return view('requisitions.form', ['req' => null, 'mine' => Site::where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get(), 'sites' => Site::where('is_active', true)->orderBy('code')->get(), 'stock' => StockItem::where('is_active', true)->orderBy('name')->get(), 'existing' => collect()]);
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->svc->save($r->user(), null, (int) $r->input('requesting_site_id'), (int) $r->input('supplying_site_id'), $r->input('needed_by'), $r->input('notes'), $this->lines($r));

            return redirect()->route('req.show', $x)->with('ok', 'Saved as a draft.');
        });
    }

    public function show(Request $r, Requisition $req)
    {
        $this->svc->visible($r->user(), $req);
        $u = $r->user();
        $ids = $u->siteIds();

        return view('requisitions.show', ['req' => $req->load('lines'), 'siteNames' => Site::pluck('name', 'id'), 'items' => StockItem::pluck('name', 'id'), 'units' => StockItem::pluck('unit', 'id'), 'transfer' => $this->svc->transferOf($req),
            'canRequest' => $u->allows('requisitions.manage') && $u->canSeeSite($req->requesting_site_id), 'canDecide' => $u->allows('requisitions.approve') && $u->canSeeSite($req->supplying_site_id), 'canMove' => $u->allows('stock.transfer'),
            'mine' => Site::where('is_active', true)->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('code')->get(), 'sites' => Site::where('is_active', true)->orderBy('code')->get(), 'stock' => StockItem::where('is_active', true)->orderBy('name')->get()]);
    }

    public function update(Request $r, Requisition $req)
    {
        return $this->guard(function () use ($r, $req) {
            $this->svc->save($r->user(), $req, (int) $r->input('requesting_site_id'), (int) $r->input('supplying_site_id'), $r->input('needed_by'), $r->input('notes'), $this->lines($r));

            return back()->with('ok', 'Saved.');
        });
    }

    public function act(Request $r, Requisition $req, string $action)
    {
        return $this->done(ucfirst($action).' done.', fn () => match ($action) {
            'submit' => $this->svc->submit($r->user(), $req),
            'approve' => $this->svc->approve($r->user(), $req, (array) $r->input('approved', []), $r->input('reason')),
            'reject' => $this->svc->reject($r->user(), $req, (string) $r->input('reason')),
            'cancel' => $this->svc->cancel($r->user(), $req, (string) $r->input('reason')),
            'fulfil' => $this->svc->fulfil($r->user(), $req),
        });
    }
}
