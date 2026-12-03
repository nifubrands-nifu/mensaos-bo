<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Site;
use App\Services\PostingService;
use App\Services\StockReconService;
use Illuminate\Http\Request;

/** Stock records against the inventory accounts, with the difference explained and a signed record. */
class StockReconController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly StockReconService $recon) {}

    public function index(Request $r)
    {
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->query('to')) ? $r->query('to') : now()->toDateString();
        $site = $r->filled('site') ? (int) $r->query('site') : null;
        $u = $r->user();
        $x = $this->recon->reconcile($u, $to, $site);
        $ex = $this->recon->run($u, 'stock_recon_exceptions', ['to' => $to, 'site' => $site]);
        $hist = $this->recon->run($u, 'stock_recon_history', ['site' => $site]);

        return view('finclose.stockrecon', ['x' => $x, 'to' => $to, 'site' => $site, 'sites' => Site::orderBy('name')->get(), 'ex' => array_slice($ex['rows'], 0, 60), 'exCount' => count($ex['rows']), 'hist' => array_slice($hist['rows'], 0, 15), 'canManage' => $u->allows('accounting.manage'), 'required' => \App\Models\Setting::get('stock_recon_required') === '1', 'canPost' => $u->allows('accounting.post') && $u->siteIds() === null]);
    }

    public function sign(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->recon->signOff($r->user(), (string) $r->input('to'), $r->filled('site') ? (int) $r->input('site') : null, $r->input('explanation'));

            return redirect()->route('finclose.stockrecon', ['to' => $r->input('to'), 'site' => $r->input('site')])->with('ok', 'Reconciliation signed.');
        });
    }

    public function settings(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->user()->allows('accounting.manage'), 403);
            $tol = trim(str_replace(',', '', (string) $r->input('tolerance', '1.00')));
            if (! preg_match('/^\d{1,6}(\.\d{1,2})?$/', $tol)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['tolerance' => 'Enter an amount like 1.00.']);
            }
            \App\Models\Setting::put('stock_recon_tolerance_cents', (string) (int) round((float) $tol * 100));
            \App\Models\Setting::put('stock_recon_required', $r->boolean('required') ? '1' : '0');
            \App\Services\Audit::record('stock_recon.settings', 'setting', 'stock_recon', null, ['tolerance' => $tol, 'required' => $r->boolean('required')]);

            return back()->with('ok', 'Saved.');
        });
    }

    public function post(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = app(PostingService::class)->sync($r->user());

            return redirect()->route('finclose.stockrecon', ['to' => $r->input('to'), 'site' => $r->input('site')])->with('ok', 'Posted to the ledger.');
        });
    }
}
