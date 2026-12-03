<?php

namespace App\Http\Controllers;

use App\Models\ConfigPackage;
use App\Models\Site;
use App\Services\Audit;
use Illuminate\Http\Request;

/** Sync status per site and till, and the "Force sync" button (delivered to the tills on their next heartbeat). */
class SyncStatusController extends Controller
{
    public function index(Request $r)
    {
        return view('sync.index', ['sites' => Site::visibleTo($r->user())->with('terminals')->orderBy('name')->get(), 'live' => ConfigPackage::latestPublished(true)]);
    }

    public function force(Request $r, Site $site)
    {
        abort_unless(Site::visibleTo($r->user())->whereKey($site->id)->exists(), 404);
        $site->forceFill(['force_sync_requested_at' => now()])->save();
        Audit::record('site.force_sync', 'site', $site->code, null, [], null, $site->id);

        return back()->with('ok', 'Force sync sent to '.$site->name.'. Its tills sync within a minute.');
    }
}
