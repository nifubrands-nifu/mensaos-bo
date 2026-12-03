<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\OverviewService;
use App\Services\SmartOps;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner app, Smart Ops plugin: the live floor and the sensitive operations. Read-only, limited to the person's sites. */
class OwnerSmartOpsController extends Controller
{
    private function gate(Request $r, string $perm): \Illuminate\Support\Collection
    {
        SmartOps::enabled() || throw new ApiError('Smart Ops is not switched on. Turn it on in the Back Office under Smart Ops.', 'PLUGIN_OFF', 403);
        $r->user()->allows($perm) || throw new ApiError('Your role cannot see this section.', 'FORBIDDEN', 403);
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
        if ($r->filled('site')) {
            $one = $sites->firstWhere('id', (int) $r->query('site')) ?? throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            $sites = collect([$one]);
        }

        return $sites;
    }

    public function live(Request $r, SmartOps $svc): JsonResponse
    {
        $sites = $this->gate($r, 'sales.view');
        $cur = app(OverviewService::class)->currency($sites);

        return response()->json(['ok' => true, 'currency' => $cur, 'sites' => $svc->live($sites), 'server_time' => now()->toIso8601String(), 'sites_all' => Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(['id', 'name'])]);
    }

    public function events(Request $r, SmartOps $svc): JsonResponse
    {
        $sites = $this->gate($r, 'audit.view');
        $kind = $r->query('kind');
        $sev = $r->query('severity');

        return response()->json(['ok' => true, 'currency' => app(OverviewService::class)->currency($sites), 'kinds' => SmartOps::KINDS]
            + $svc->events($sites->pluck('id')->map(fn ($i) => (int) $i)->all(), (int) $r->query('days', 7), is_string($kind) && isset(SmartOps::KINDS[$kind]) ? $kind : null, in_array($sev, ['low', 'medium', 'high'], true) ? $sev : null));
    }
}
