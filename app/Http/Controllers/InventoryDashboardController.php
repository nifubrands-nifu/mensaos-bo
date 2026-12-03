<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\InventoryDashboardService;
use Illuminate\Http\Request;

class InventoryDashboardController extends Controller
{
    public function index(Request $r, InventoryDashboardService $svc)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();
        $siteId = $r->filled('site') ? (int) $r->query('site') : null;

        return view('inventory.dashboard', ['t' => $svc->tiles($r->user(), $siteId), 'sites' => $sites, 'siteId' => $siteId, 'siteNames' => Site::pluck('name', 'id')]);
    }
}
