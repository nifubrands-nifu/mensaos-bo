<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Models\StorageRequisition;
use App\Services\StorageRequisitionService;
use Illuminate\Http\Request;

/** Revenue storages asking cost storages for stock. */
class StorageRequisitionController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();

        return view('docs.storage_requisitions', ['rows' => app(StorageRequisitionService::class)->recent($u), 'sites' => $sites, 'siteNames' => Site::pluck('name', 'id'),
            'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'storageNames' => Storage::pluck('name', 'id'),
            'stock' => StockItem::where('is_active', true)->orderBy('name')->get(), 'items' => StockItem::pluck('name', 'id')]);
    }

    private function act(string $msg, callable $fn)
    {
        return $this->guard(function () use ($msg, $fn) {
            $fn();

            return back()->with('ok', $msg);
        });
    }

    public function request(Request $r)
    {
        $lines = array_values(array_filter(array_map(fn ($l) => (array) $l, (array) $r->input('lines', [])), fn ($l) => ($l['qty'] ?? '') !== '' && ($l['stock_item_id'] ?? '') !== ''));

        return $this->act('Requisition sent.', fn () => app(StorageRequisitionService::class)->request($r->user(), (int) $r->input('site_id'), $r->input('from_storage_id'), $r->input('to_storage_id'), $lines, $r->input('note')));
    }

    public function approve(Request $r, StorageRequisition $req)
    {
        abort_unless($r->user()->canSeeSite($req->site_id), 403);

        return $this->act('Approved.', fn () => app(StorageRequisitionService::class)->approve($r->user(), $req, (array) $r->input('approved', []), $r->input('reason')));
    }

    public function close(Request $r, StorageRequisition $req, string $action)
    {
        abort_unless($r->user()->canSeeSite($req->site_id), 403);

        return $this->act($action === 'reject' ? 'Rejected.' : 'Cancelled.', fn () => app(StorageRequisitionService::class)->close($r->user(), $req, $action, (string) $r->input('reason')));
    }

    public function issue(Request $r, StorageRequisition $req)
    {
        abort_unless($r->user()->canSeeSite($req->site_id), 403);

        return $this->act('Stock issued.', fn () => app(StorageRequisitionService::class)->issue($r->user(), $req));
    }
}
