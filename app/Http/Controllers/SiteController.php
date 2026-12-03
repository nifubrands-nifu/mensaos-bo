<?php

namespace App\Http\Controllers;

use App\Models\ConfigPackage;
use App\Models\Site;
use App\Services\Audit;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function index(Request $r)
    {
        return view('sites.index', ['sites' => Site::visibleTo($r->user())->with('terminals')->orderBy('name')->get(), 'live' => ConfigPackage::latestPublished(true)]);
    }

    public function create()
    {
        return view('sites.form', ['site' => null]);
    }

    public function store(Request $r)
    {
        if ($why = \App\Services\LicenseGate::blocks('site')) {
            return back()->withErrors(['code' => $why])->withInput();
        }
        $in = $this->rules($r, null);
        $site = Site::create($in + ['is_active' => true]);
        $token = $site->issueToken();
        Audit::record('site.created', 'site', $site->code, null, ['name' => $site->name], null, $site->id);

        return redirect()->route('sites.index')->with('token', ['site' => $site->name, 'value' => $token]);
    }

    public function edit(Site $site)
    {
        return view('sites.form', ['site' => $site]);
    }

    public function update(Request $r, Site $site)
    {
        $before = $site->only(['name', 'timezone', 'currency', 'is_active']);
        $site->update($this->rules($r, $site) + ['is_active' => $r->boolean('is_active')]);
        Audit::record('site.updated', 'site', $site->code, $before, $site->only(['name', 'timezone', 'currency', 'is_active']), null, $site->id);

        return redirect()->route('sites.index')->with('ok', 'Saved.');
    }

    public function rotate(Site $site)
    {
        $token = $site->issueToken();
        Audit::record('site.token_rotated', 'site', $site->code, null, null, null, $site->id);

        return redirect()->route('sites.index')->with('token', ['site' => $site->name, 'value' => $token]);
    }

    public function activationCode(Request $r, Site $site)
    {
        abort_unless($site->is_active, 422, 'This site is switched off.');
        $code = \App\Models\ActivationCode::issue($site, $r->user()->id);
        Audit::record('site.activation_code_issued', 'site', $site->code, null, null, null, $site->id);

        // The address the person used to open this Back Office is the one the till can reach; it goes inside the sync code.
        $sync = \App\Models\ActivationCode::syncCode($r->getSchemeAndHttpHost(), $code, $site->code);

        return redirect()->route('sites.index')->with('activation', ['site' => $site->name, 'value' => $code, 'sync' => $sync, 'address' => $r->getSchemeAndHttpHost()]);
    }

    /** @return array<string, mixed> */
    private function rules(Request $r, ?Site $site): array
    {
        return $r->validate([
            'code' => $site ? ['prohibited'] : ['required', 'regex:/^[A-Za-z0-9_-]{1,30}$/', 'unique:sites,code'],
            'name' => ['required', 'string', 'max:100'], 'timezone' => ['required', 'timezone'], 'currency' => ['required', 'string', 'max:10'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
    }
}
