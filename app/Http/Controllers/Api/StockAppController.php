<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\Storage;
use App\Services\StockControlService;
use App\Services\StockTakePlanService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The stock-count app. A count is blind: while it is open the counter never sees the expected quantity, so they count what is
 * on the shelf instead of confirming a number. Expected figures and variances appear once it is submitted. Approving stays
 * with a second person in the Back Office (or the owner app), as the website does.
 */
class StockAppController extends Controller
{
    public function __construct(private readonly StockControlService $svc, private readonly StockTakePlanService $plan) {}

    private function count(Request $r, int $id): StockCount
    {
        $c = StockCount::findOrFail($id);
        abort_unless($r->user()->canSeeSite($c->site_id), 403);

        return $c;
    }

    private function wrap(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            throw new ApiError((string) collect($e->errors())->flatten()->first(), 'VALIDATION_FAILED', 422);
        }
    }

    public function sites(Request $r): JsonResponse
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $storages = Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(['id', 'site_id', 'name']);

        return response()->json(['ok' => true, 'sites' => $sites->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'storages' => $storages->where('site_id', $s->id)->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values()])]);
    }

    public function counts(Request $r): JsonResponse
    {
        $q = StockCount::orderByDesc('id')->limit(60);
        if (($ids = $r->user()->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }
        $r->filled('status') && $q->whereIn('status', array_filter(explode(',', (string) $r->query('status'))));
        $names = Site::pluck('name', 'id');
        $rows = $q->get()->map(fn ($c) => ['id' => $c->id, 'number' => $c->number, 'site_id' => $c->site_id, 'site' => $names[$c->site_id] ?? '', 'status' => $c->status, 'notes' => $c->notes, 'created_at' => $c->created_at?->toIso8601String(),
            'counted' => StockCountLine::where('stock_count_id', $c->id)->whereNotNull('counted_qty')->count(), 'total' => StockCountLine::where('stock_count_id', $c->id)->count()]);

        return response()->json(['ok' => true, 'counts' => $rows]);
    }

    /** The shifts this person is responsible for, which are running now and how many counts are done against how many required. */
    public function plan(Request $r): JsonResponse
    {
        $rows = $this->plan->forUser($r->user());

        return response()->json(['ok' => true, 'shifts' => $rows, 'configured' => \App\Models\StockTakeRule::where('is_active', true)->when($r->user()->siteIds() !== null, fn ($q) => $q->whereIn('site_id', $r->user()->siteIds()))->exists()]);
    }

    /** A count is always started against a shift of the stock take plan: the plan decides who, when, where and how many. */
    public function start(Request $r): JsonResponse
    {
        $in = $r->validate(['site' => ['required', 'integer'], 'rule_id' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:255']]);

        return $this->wrap(function () use ($r, $in) {
            $a = $this->plan->authorise($r->user(), (int) $in['rule_id'], (int) $in['site']);
            $rule = $a['rule'];
            $note = $rule->name.' count, take '.$a['take'].' of '.$rule->takes.($in['notes'] ?? '' ? ' · '.$in['notes'] : '');
            $c = $this->svc->startCount($r->user(), (int) $in['site'], $note, $rule->storage_id, $rule->id, $a['date']);

            return response()->json(['ok' => true, 'count' => $this->present($c, $r)]);
        });
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return response()->json(['ok' => true, 'count' => $this->present($this->count($r, $id), $r)]);
    }

    /** @return array<string, mixed> */
    private function present(StockCount $c, Request $r): array
    {
        $blind = $c->status === 'open';
        $lines = StockCountLine::where('stock_count_id', $c->id)->with('item')->get();
        $codes = DB::table('item_barcodes')->whereIn('stock_item_id', $lines->pluck('stock_item_id'))->get()->groupBy('stock_item_id');

        return ['id' => $c->id, 'number' => $c->number, 'site_id' => $c->site_id, 'status' => $c->status, 'notes' => $c->notes, 'blind' => $blind,
            'lines' => $lines->sortBy(fn ($l) => mb_strtolower($l->item->name))->values()->map(fn ($l) => [
                'id' => $l->id, 'item_id' => $l->stock_item_id, 'code' => $l->item->code, 'name' => $l->item->name, 'unit' => $l->item->unit,
                'barcodes' => ($codes[$l->stock_item_id] ?? collect())->pluck('barcode')->values(), 'counted' => $l->counted_qty,
            ] + ($blind ? [] : ['expected' => $l->expected_qty, 'variance' => $l->counted_qty === null ? null : round($l->counted_qty - $l->expected_qty, 3)]))];
    }

    /** Set quantities (idempotent: sending the same values twice changes nothing, so the app can safely replay after a drop). */
    public function save(Request $r, int $id): JsonResponse
    {
        $in = $r->validate(['counts' => ['required', 'array', 'max:2000']]);

        return $this->wrap(function () use ($r, $id, $in) {
            $c = $this->count($r, $id);
            $this->svc->saveCounts($r->user(), $c, $in['counts']);

            return response()->json(['ok' => true, 'counted' => StockCountLine::where('stock_count_id', $c->id)->whereNotNull('counted_qty')->count()]);
        });
    }

    public function submit(Request $r, int $id): JsonResponse
    {
        return $this->wrap(function () use ($r, $id) {
            $c = $this->count($r, $id);
            if ($r->has('counts')) {
                $this->svc->saveCounts($r->user(), $c, (array) $r->input('counts'));
            }
            $this->svc->countAction($r->user(), $c, 'submit');

            return response()->json(['ok' => true, 'count' => $this->present($c->refresh(), $r)]);
        });
    }
}
