<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Smart Control phone app: the live picture each till sends with its heartbeat. Read-only, limited to the person's sites. */
class ControlAppController extends Controller
{
    private function sites(Request $r): \Illuminate\Support\Collection
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
        if ($r->filled('site')) {
            $one = $sites->firstWhere('id', (int) $r->query('site')) ?? throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            $sites = collect([$one]);
        }

        return $sites;
    }

    /** @return array<int, array{site: Site, snap: ?array, age: ?int}> */
    private function snaps(\Illuminate\Support\Collection $sites): array
    {
        $rows = DB::table('site_live_snapshots')->whereIn('site_id', $sites->pluck('id'))->get()->keyBy('site_id');
        $out = [];
        foreach ($sites as $s) {
            $row = $rows[$s->id] ?? null;
            $out[] = ['site' => $s, 'snap' => $row ? json_decode($row->payload, true) : null, 'age' => $row ? max(0, (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($row->received_at), true)) : null];
        }

        return $out;
    }

    public function live(Request $r): JsonResponse
    {
        $r->user()->allows('sales.view') || throw new ApiError('Your role cannot see this.', 'FORBIDDEN', 403);
        $all = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $sites = [];
        $tot = ['open_cents' => 0, 'closed_cents' => 0, 'expected_cents' => 0, 'open' => 0, 'closed' => 0, 'busy' => 0, 'tables' => 0, 'guests' => 0, 'on_shift' => 0, 'danger' => 0, 'bookings' => 0];
        $cur = null;
        foreach ($this->snaps($this->sites($r)) as $x) {
            $s = $x['snap'];
            $row = ['id' => $x['site']->id, 'name' => $x['site']->name, 'age' => $x['age'], 'state' => $s === null ? 'never' : ($x['age'] > 300 ? 'offline' : ($x['age'] > 30 ? 'delayed' : 'live'))];
            if ($s) {
                $cur ??= $s['symbol'] ?? $s['currency'] ?? '';
                $row += ['revenue' => $s['revenue'], 'channels' => $s['channels'], 'hall' => $s['hall'], 'staff' => $s['staff'], 'people' => $s['people'], 'bookings' => $s['bookings'], 'danger' => $s['danger'], 'since' => $s['since'], 'orders' => $s['orders'] ?? []];
                foreach (['open_cents', 'closed_cents', 'expected_cents', 'open', 'closed'] as $k) {
                    $tot[$k] += (int) ($s['revenue'][$k] ?? 0);
                }
                $tot['busy'] += (int) $s['hall']['busy'];
                $tot['tables'] += (int) $s['hall']['tables'];
                $tot['guests'] += (int) $s['hall']['guests'];
                $tot['on_shift'] += (int) $s['people']['on_shift'];
                $tot['danger'] += (int) $s['danger']['count'];
                $tot['bookings'] += (int) $s['bookings']['expected'];
            }
            $sites[] = $row;
        }
        $tot['occupancy_pct'] = $tot['tables'] ? (int) round($tot['busy'] / $tot['tables'] * 100) : 0;

        return response()->json(['ok' => true, 'symbol' => $cur ?? '', 'totals' => $tot, 'sites' => $sites, 'sites_all' => $all, 'server_time' => now()->toIso8601String()]);
    }

    /** The events of the current shift for one site, newest first; `group` narrows to one type, `danger=1` to dangerous operations only. */
    public function events(Request $r): JsonResponse
    {
        $r->user()->allows('audit.view') || throw new ApiError('Your role cannot see events.', 'FORBIDDEN', 403);
        $r->filled('site') || throw new ApiError('Choose a site.', 'SITE_REQUIRED', 422);
        $x = $this->snaps($this->sites($r))[0];
        $s = $x['snap'];
        $ev = collect($s['events'] ?? []);
        $group = (string) $r->query('group', '');
        $ev = $ev->when($group !== '', fn ($c) => $c->where('group', $group))->when($r->boolean('danger'), fn ($c) => $c->where('danger', true))->values();
        $counts = collect($s['events'] ?? [])->groupBy('group')->map->count()->all();

        return response()->json(['ok' => true, 'site' => ['id' => $x['site']->id, 'name' => $x['site']->name], 'age' => $x['age'], 'groups' => $s['groups'] ?? [], 'counts' => $counts, 'danger_by_group' => $s['danger']['by_group'] ?? [], 'symbol' => $s['symbol'] ?? '', 'events' => $ev->take(200)->all(), 'server_time' => now()->toIso8601String()]);
    }
}
