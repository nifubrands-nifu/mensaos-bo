<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Currency;
use App\Models\FxRate;
use App\Models\Site;
use App\Models\User;
use App\Services\FxService;
use Illuminate\Http\Request;

/** Currencies, exchange rates and the sale conversion report. The rules live in FxService. */
class FxController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly FxService $svc) {}

    private function done(string $message, callable $fn)
    {
        return $this->guard(function () use ($message, $fn) {
            $fn();

            return back()->with('ok', $message);
        });
    }

    public function index(Request $r)
    {
        $rows = FxRate::when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->when($r->filled('base'), fn ($q) => $q->where('base', strtoupper((string) $r->input('base'))))
            ->when($r->filled('quote'), fn ($q) => $q->where('quote', strtoupper((string) $r->input('quote'))))->orderByDesc('effective_at')->orderByDesc('id')->limit(300)->get();
        $u = $r->user();

        return view('fx.index', ['rows' => $rows, 'currencies' => Currency::where('is_active', true)->orderBy('code')->get(), 'users' => User::pluck('name', 'id'), 'statuses' => FxService::STATUSES, 'kinds' => FxService::KINDS,
            'can' => $u->allows('finance.manage'), 'canApprove' => $u->allows('finance.approve'), 'reporting' => FxService::reporting(), 'tz' => \App\Models\Setting::get('fx_timezone')]);
    }

    public function propose(Request $r)
    {
        return $this->done('Rate entered. Someone else must approve it before it is used.', fn () => $this->svc->propose($r->user(), (string) $r->input('base'), (string) $r->input('quote'), $r->input('rate'), (string) $r->input('kind', 'reference'), $r->input('effective_at'), $r->input('expires_at'), $r->input('note')));
    }

    public function act(Request $r, FxRate $rate, string $action)
    {
        return $this->done(['approve' => 'Rate approved.', 'reject' => 'Rate rejected.', 'withdraw' => 'Rate withdrawn.'][$action], fn () => $this->svc->act($r->user(), $rate, $action, $r->input('note')));
    }

    public function expire(Request $r, FxRate $rate)
    {
        return $this->done('The rate now ends at that time.', fn () => $this->svc->expire($r->user(), $rate, $r->input('expires_at'), $r->input('reason')));
    }

    public function importForm(Request $r)
    {
        return view('fx.import', ['result' => null, 'tz' => \App\Models\Setting::get('fx_timezone')]);
    }

    public function import(Request $r)
    {
        return $this->guard(function () use ($r) {
            $r->validate(['file' => ['required', 'file', 'max:1024']]);
            $res = $this->svc->import($r->user(), (string) file_get_contents($r->file('file')->getRealPath()));
            if (! $res['errors']) {
                return redirect()->route('fx.index', ['status' => 'pending'])->with('ok', $res['created'].' rates imported and waiting for approval.');
            }

            return view('fx.import', ['result' => $res, 'tz' => \App\Models\Setting::get('fx_timezone')]);
        });
    }

    public function export(Request $r)
    {
        return response($this->svc->csv($r->input('base'), $r->input('quote')), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="exchange-rates.csv"']);
    }

    public function currencies(Request $r)
    {
        $u = $r->user();

        return view('fx.currencies', ['rows' => Currency::orderBy('code')->get(), 'reporting' => FxService::reporting(), 'can' => $u->allows('finance.manage'), 'canApprove' => $u->allows('finance.approve'),
            'settings' => ['fx_rounding' => \App\Models\Setting::get('fx_rounding'), 'fx_rate_kind' => \App\Models\Setting::get('fx_rate_kind'), 'fx_max_move_pct' => \App\Models\Setting::get('fx_max_move_pct'), 'fx_timezone' => \App\Models\Setting::get('fx_timezone')],
            'rounding' => FxService::ROUNDING, 'kinds' => FxService::KINDS]);
    }

    public function saveCurrency(Request $r)
    {
        return $this->done('Currency saved.', fn () => $this->svc->saveCurrency($r->user(), $r->only(['code', 'name', 'symbol', 'minor_units']) + ['is_active' => $r->boolean('is_active')]));
    }

    public function reporting(Request $r)
    {
        return $this->done('Reporting currency changed. It applies to sales converted from now on.', fn () => $this->svc->setReporting($r->user(), (string) $r->input('code'), $r->input('reason')));
    }

    public function settings(Request $r)
    {
        return $this->done('Rules saved.', fn () => $this->svc->saveSettings($r->user(), $r->all()));
    }

    public function report(Request $r)
    {
        $from = $r->input('from', now()->subDays(30)->toDateString());
        $to = $r->input('to', now()->toDateString());
        $u = $r->user();
        try {
            $rep = $this->svc->report($u, $from, $to, $r->filled('site_id') ? (int) $r->input('site_id') : null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        }

        return view('fx.report', ['rep' => $rep, 'from' => $from, 'to' => $to, 'sites' => Site::orderBy('name')->pluck('name', 'id'), 'missing' => $this->svc->missing($u), 'can' => $u->allows('finance.manage')]);
    }

    public function resolve(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = $this->svc->resolveMissing($r->user(), $r->input('from'), $r->input('to'), $r->input('reason'));

            return back()->with('ok', "{$res['converted']} sales converted, {$res['still_missing']} still without a rate.");
        });
    }
}
