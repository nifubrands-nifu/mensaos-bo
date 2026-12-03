<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Company;
use App\Models\Currency;
use App\Models\IcTransaction;
use App\Models\Site;
use App\Services\CompanyService;
use App\Services\GroupReportService;
use App\Services\IntercompanyService;
use Illuminate\Http\Request;

/** Companies, their sites, and charges and loans between them. The group reports are under Finance Reports. */
class GroupController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $co = Company::orderBy('code')->get();

        return view('group.index', ['companies' => $co, 'edit' => $r->filled('edit') ? Company::find($r->query('edit')) : null, 'sites' => Site::orderBy('name')->get(), 'currencies' => Currency::orderBy('code')->pluck('code'),
            'tx' => IcTransaction::orderByDesc('id')->limit(100)->get(), 'names' => $co->pluck('code', 'id'), 'kinds' => IntercompanyService::KINDS, 'group' => app(GroupReportService::class)->group(), 'can' => $r->user()->allows('accounting.manage'), 'canPost' => $r->user()->allows('accounting.post')]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            app(CompanyService::class)->save($r->user(), $r->filled('id') ? Company::findOrFail($r->input('id')) : null, $r->all());

            return redirect()->route('group.index')->with('ok', 'Company saved.');
        });
    }

    public function assign(Request $r)
    {
        return $this->guard(function () use ($r) {
            $svc = app(CompanyService::class);
            foreach ((array) $r->input('site', []) as $siteId => $companyId) {
                $svc->assignSite($r->user(), Site::findOrFail((int) $siteId), $companyId === '' ? null : Company::findOrFail((int) $companyId));
            }

            return redirect()->route('group.index')->with('ok', 'Sites saved.');
        });
    }

    public function charge(Request $r)
    {
        return $this->guard(function () use ($r) {
            $t = app(IntercompanyService::class)->create($r->user(), $r->all());

            return redirect()->route('group.index')->with('ok', $t->number.' posted in both companies.');
        });
    }

    public function settle(Request $r, IcTransaction $tx)
    {
        return $this->guard(function () use ($r, $tx) {
            app(IntercompanyService::class)->settle($r->user(), $tx, $r->input('date'));

            return redirect()->route('group.index')->with('ok', $tx->number.' settled.');
        });
    }
}
