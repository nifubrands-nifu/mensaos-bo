<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\Site;
use App\Services\Audit;
use App\Services\SmartOps;
use Illuminate\Http\Request;

/** Administration > Smart Ops: switch the Owner app plugin on or off, set what counts as stale or long open, and look at what the tills are sending. */
class SmartOpsController extends Controller
{
    public function index(Request $r, SmartOps $svc)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();

        return view('smartops.index', ['cfg' => SmartOps::settings(), 'kinds' => SmartOps::KINDS, 'live' => $svc->live($sites), 'ev' => $svc->events($sites->pluck('id')->all(), 7, null, null), 'can' => $r->user()->allows('integrations.manage')]);
    }

    public function save(Request $r)
    {
        $in = $r->validate(['enabled' => ['nullable', 'boolean'], 'stale_minutes' => ['required', 'integer', 'between:1,60'], 'long_open_minutes' => ['required', 'integer', 'between:15,1440'],
            'hide_kinds' => ['nullable', 'array'], 'hide_kinds.*' => ['string', 'in:'.implode(',', array_keys(SmartOps::KINDS))]]);
        $before = SmartOps::settings();
        $new = ['enabled' => (bool) ($in['enabled'] ?? false), 'stale_minutes' => (int) $in['stale_minutes'], 'long_open_minutes' => (int) $in['long_open_minutes'], 'hide_kinds' => array_values($in['hide_kinds'] ?? [])];
        Setting::put('plugin.smart_ops', $new);
        Audit::record('smart_ops.settings', 'setting', 0, $before, $new, null, null, $r->user()->id);

        return back()->with('ok', 'Smart Ops saved. '.($new['enabled'] ? 'The Owner app shows a Smart Ops tab.' : 'The Owner app no longer shows Smart Ops.'));
    }
}
