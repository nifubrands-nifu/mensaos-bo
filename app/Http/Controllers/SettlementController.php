<?php

namespace App\Http\Controllers;

use App\Models\ProviderTransaction;
use App\Models\SettlementImport;
use App\Models\Site;
use App\Services\ReconciliationService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Provider settlement statements and their reconciliation against POS payments. */
class SettlementController extends Controller
{
    public function __construct(private readonly ReconciliationService $svc) {}

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }

    public function index(Request $r)
    {
        $q = SettlementImport::orderByDesc('id')->limit(100);
        if (($ids = $r->user()->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }
        $rows = $q->get();

        return view('settlements.index', ['rows' => $rows, 'totals' => $rows->mapWithKeys(fn ($i) => [$i->id => $this->svc->totals($i)]), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'siteNames' => Site::pluck('name', 'id'),
            'can' => $r->user()->allows('finance.manage'), 'result' => session('import_result')]);
    }

    /** Preview (nothing saved) or import a pasted/uploaded statement. */
    public function import(Request $r)
    {
        return $this->guard(function () use ($r) {
            $text = (string) $r->input('statement', '');
            $name = null;
            if ($r->hasFile('file') && $r->file('file')->isValid()) {
                abort_if($r->file('file')->getSize() > 2_000_000, 413, 'That file is too large.');
                $text = (string) file_get_contents($r->file('file')->getRealPath());
                $name = $r->file('file')->getClientOriginalName();
            }
            $apply = $r->input('do') === 'import';
            $res = $this->svc->import($r->user(), (int) $r->input('site'), (string) $r->input('provider'), (string) $r->input('pos_tender'), $text, $name, $apply);
            if ($apply) {
                return redirect()->route('settlements.show', $res['import'])->with('ok', "Imported {$res['new']} line(s): {$res['matched']} matched, {$res['exceptions']} need a look.".($res['duplicates'] ? " {$res['duplicates']} already imported." : ''));
            }

            return redirect()->route('settlements.index')->withInput(['site' => $r->input('site'), 'provider' => $r->input('provider'), 'pos_tender' => $r->input('pos_tender'), 'statement' => $text])->with('import_result', $res);
        });
    }

    public function show(Request $r, SettlementImport $import)
    {
        abort_unless($r->user()->canSeeSite($import->site_id), 403);
        $q = ProviderTransaction::where('settlement_import_id', $import->id)->orderByRaw("case status when 'exception' then 0 when 'accepted' then 1 else 2 end")->orderBy('id');
        if ($r->filled('status')) {
            $q->where('status', $r->input('status'));
        }

        return view('settlements.show', ['i' => $import, 'rows' => $q->limit(500)->get(), 'totals' => $this->svc->totals($import), 'site' => Site::find($import->site_id), 'status' => $r->input('status'), 'u' => $r->user()]);
    }

    public function rematch(Request $r, SettlementImport $import)
    {
        return $this->guard(function () use ($r, $import) {
            $res = $this->svc->rematch($r->user(), $import);

            return redirect()->route('settlements.show', $import)->with('ok', "{$res['matched']} more matched, {$res['still_open']} still open.");
        });
    }

    public function link(Request $r, ProviderTransaction $tx)
    {
        return $this->guard(function () use ($r, $tx) {
            $this->svc->linkManually($r->user(), $tx, (int) $r->input('payment'));

            return redirect()->route('settlements.show', $tx->settlement_import_id)->with('ok', 'Linked.');
        });
    }

    public function accept(Request $r, ProviderTransaction $tx)
    {
        return $this->guard(function () use ($r, $tx) {
            $this->svc->accept($r->user(), $tx, (string) $r->input('note'));

            return redirect()->route('settlements.show', $tx->settlement_import_id)->with('ok', 'Accepted.');
        });
    }

    public function missing(Request $r)
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $siteId = (int) $r->input('site', $sites->first()?->id);
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : now()->subDays(7)->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : now()->toDateString();
        $tender = trim((string) $r->input('tender', 'card'));
        $rows = $siteId && $sites->contains('id', $siteId) ? $this->svc->missingFromProvider($r->user(), $siteId, $tender, $from, $to) : [];

        return view('settlements.missing', ['sites' => $sites, 'siteId' => $siteId, 'from' => $from, 'to' => $to, 'tender' => $tender, 'rows' => $rows]);
    }
}
