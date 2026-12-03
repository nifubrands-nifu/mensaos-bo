<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Site;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\BatchService;
use Illuminate\Http\Request;

/** Batches on hand: what expires when, what is held, and writing off what has gone off. */
class BatchController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->get();
        $svc = app(BatchService::class);
        $warn = $svc->warnDays();
        $show = in_array($r->query('show'), ['expiring', 'expired', 'held', 'all'], true) ? $r->query('show') : 'expiring';
        $q = StockBatch::whereIn('site_id', $sites->pluck('id'))->where('qty_left', '>', 0);
        $today = now()->toDateString();
        match ($show) {
            'expiring' => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<=', now()->addDays($warn)->toDateString()),
            'expired' => $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $today),
            'held' => $q->where('status', 'quarantined'),
            default => null,
        };
        if ($r->filled('site')) {
            $q->where('site_id', (int) $r->query('site'));
        }
        $batches = $q->orderByRaw('expiry_date is null')->orderBy('expiry_date')->limit(300)->get();

        return view('batches.index', ['batches' => $batches, 'show' => $show, 'warn' => $warn, 'sites' => $sites, 'siteId' => (int) $r->query('site'), 'items' => StockItem::whereIn('id', $batches->pluck('stock_item_id'))->get()->keyBy('id'),
            'storageNames' => Storage::pluck('name', 'id'), 'siteNames' => Site::pluck('name', 'id'), 'canAdjust' => $r->user()->allows('stock.adjust')]);
    }

    public function act(Request $r, StockBatch $batch, string $action)
    {
        return $this->guard(function () use ($r, $batch, $action) {
            $svc = app(BatchService::class);
            $reason = (string) $r->input('reason');
            match ($action) {
                'hold' => $svc->hold($r->user(), $batch, $reason),
                'release' => $svc->release($r->user(), $batch, $reason),
                'writeoff' => $svc->writeOff($r->user(), $batch, $reason),
            };

            return back()->with('ok', 'Done.');
        });
    }
}
