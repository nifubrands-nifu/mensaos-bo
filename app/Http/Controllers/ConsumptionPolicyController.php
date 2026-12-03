<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\ConsumptionPolicy;
use App\Models\GlAccount;
use App\Models\Site;
use App\Models\Storage;
use App\Services\ConsumptionPolicyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What stock issued to a storage turns into: it stays inventory there, or is expensed on issue. */
class ConsumptionPolicyController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->get();

        return view('policy.index', ['policies' => ConsumptionPolicy::whereIn('site_id', $sites->pluck('id'))->orderByDesc('is_active')->orderBy('storage_id')->get(), 'siteNames' => Site::pluck('name', 'id'),
            'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'storageNames' => Storage::pluck('name', 'id'),
            'groups' => DB::table('stock_groups')->orderBy('name')->pluck('name', 'id'), 'accounts' => GlAccount::where('type', 'expense')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'accountNames' => GlAccount::pluck('name', 'id'), 'treatments' => ConsumptionPolicyService::TREATMENTS]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            app(ConsumptionPolicyService::class)->save($r->user(), $r->filled('policy_id') ? ConsumptionPolicy::findOrFail((int) $r->input('policy_id')) : null, $r->all());

            return back()->with('ok', 'Policy saved.');
        });
    }

    public function toggle(Request $r, ConsumptionPolicy $policy)
    {
        return $this->guard(function () use ($r, $policy) {
            app(ConsumptionPolicyService::class)->toggle($r->user(), $policy);

            return back()->with('ok', 'Updated.');
        });
    }
}
