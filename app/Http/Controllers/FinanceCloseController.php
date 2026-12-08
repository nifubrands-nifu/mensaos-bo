<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\CloseItem;
use App\Models\Deferral;
use App\Models\FixedAsset;
use App\Models\GlAccount;
use App\Models\Site;
use App\Models\SupplierInvoice;
use App\Models\TaxCode;
use App\Services\CloseService;
use App\Services\EtimsService;
use App\Services\TaxService;
use Illuminate\Http\Request;

/** Tax codes and eTIMS, the month-end close checklist, the fixed asset register and accrual/prepayment schedules. */
class FinanceCloseController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly CloseService $close, private readonly TaxService $tax, private readonly EtimsService $etims) {}

    // ---------------------------------------------------------------- tax

    public function tax(Request $r)
    {
        $this->tax->seed();
        $invoices = SupplierInvoice::whereIn('status', ['approved', 'paid'])->orderByDesc('invoice_date')->limit(60)->get();
        $subs = \App\Models\EtimsSubmission::whereIn('supplier_invoice_id', $invoices->pluck('id'))->get()->keyBy('supplier_invoice_id');

        return view('finclose.tax', ['codes' => TaxCode::orderBy('kind')->orderBy('code')->get(), 'edit' => $r->filled('edit') ? TaxCode::find((int) $r->query('edit')) : null, 'kinds' => TaxService::KINDS,
            'etims' => ['enabled' => (bool) \App\Models\Setting::get('etims_enabled'), 'url' => \App\Models\Setting::get('etims_url'), 'tin' => \App\Models\Setting::get('etims_tin'), 'branch' => \App\Models\Setting::get('etims_branch') ?: '00',
                'item_class' => \App\Models\Setting::get('etims_item_class'), 'auto' => $this->etims->auto(), 'key_set' => (string) \App\Models\Setting::get('etims_cmc_key') !== '', 'ready' => $this->etims->enabled()],
            'events' => \App\Models\EtimsEvent::orderByDesc('id')->limit(80)->get(), 'invoices' => $invoices, 'subs' => $subs, 'suppliers' => \App\Models\Supplier::whereIn('id', $invoices->pluck('supplier_id'))->get()->keyBy('id')]);
    }

    public function saveTaxCode(Request $r)
    {
        return $this->guard(function () use ($r) {
            $c = $this->tax->save($r->user(), $r->filled('id') ? TaxCode::findOrFail((int) $r->input('id')) : null, $r->only(['code', 'name', 'kind', 'rate_pct', 'applies_to']) + ['exempt' => $r->boolean('exempt'), 'is_active' => $r->boolean('is_active')]);

            return redirect()->route('finclose.tax')->with('ok', 'Saved '.$c->code.'.');
        });
    }

    public function saveEtims(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->etims->saveSettings($r->user(), $r->only(['etims_url', 'etims_tin', 'etims_branch', 'etims_item_class', 'etims_cmc_key']) + ['etims_enabled' => $r->boolean('etims_enabled'), 'etims_auto' => $r->boolean('etims_auto')]);

            return redirect()->route('finclose.tax')->with('ok', 'eTIMS settings saved.');
        });
    }

    /** Send every sale or refund still waiting or refused. */
    public function sendEtimsEvents(Request $r, \App\Services\EtimsSales $sales)
    {
        return $this->guard(function () use ($r, $sales) {
            if (! $this->etims->enabled()) {
                throw new \App\Support\ApiError('eTIMS is not set up. Enter the gateway address and your PIN first.', 'BAD_STATE', 409);
            }
            $n = $sales->sendPending();

            return back()->with('ok', $n['sent'].' reported to eTIMS'.($n['failed'] ? ', '.$n['failed'].' still not accepted (see the list).' : '.'));
        });
    }

    public function sendEtims(Request $r, SupplierInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $s = $this->etims->submit($r->user(), $invoice);

            return back()->with('ok', $s->status === 'accepted' ? 'Reported to eTIMS.' : 'eTIMS did not accept it: '.$s->error);
        });
    }

    // ---------------------------------------------------------------- close

    private function period(Request $r): string
    {
        $p = (string) $r->input('period', $r->query('period', now()->subMonthNoOverflow()->format('Y-m')));

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p) ? $p : now()->subMonthNoOverflow()->format('Y-m');
    }

    public function index(Request $r)
    {
        $p = $this->period($r);

        return view('finclose.close', ['period' => $p, 'rows' => $this->close->checklist($r->user(), $p), 'months' => collect(range(0, 14))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m')),
            'required' => (bool) \App\Models\Setting::get('close_requires_checklist'), 'closed' => \App\Models\GlPeriod::where('period', $p)->where('status', 'closed')->exists()]);
    }

    public function signOff(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->close->signOff($r->user(), $this->period($r), (string) $r->input('key'), (string) $r->input('status', 'done'), $r->input('note'), $r->input('evidence'));

            return redirect()->route('finclose.index', ['period' => $this->period($r)])->with('ok', 'Signed.');
        });
    }

    public function unsign(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->close->unsign($r->user(), $this->period($r), (string) $r->input('key'));

            return redirect()->route('finclose.index', ['period' => $this->period($r)])->with('ok', 'Sign-off removed.');
        });
    }

    public function runDepreciation(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->close->runDepreciation($r->user(), $this->period($r));

            return redirect()->route('finclose.index', ['period' => $this->period($r)])->with('ok', $x['posted'].' asset(s) depreciated, '.number_format($x['amount'] / 100, 2).' in total.');
        });
    }

    public function runDeferrals(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->close->runDeferrals($r->user(), $this->period($r));

            return redirect()->route('finclose.index', ['period' => $this->period($r)])->with('ok', $x['posted'].' entr'.($x['posted'] === 1 ? 'y' : 'ies').' posted.');
        });
    }

    public function setting(Request $r)
    {
        abort_unless($r->user()->allows('accounting.manage'), 403);
        \App\Models\Setting::put('close_requires_checklist', $r->boolean('required') ? 1 : 0);
        \App\Models\Setting::put('close_segregation', $r->boolean('segregation') ? 1 : 0);

        return back()->with('ok', 'Saved.');
    }

    // ---------------------------------------------------------------- assets and deferrals

    private function accounts()
    {
        return GlAccount::orderBy('code')->get();
    }

    public function assets(Request $r)
    {
        return view('finclose.assets', ['assets' => FixedAsset::orderBy('tag')->get(), 'accounts' => $this->accounts(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'svc' => $this->close, 'period' => now()->format('Y-m')]);
    }

    public function saveAsset(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = $this->close->saveAsset($r->user(), $r->all());

            return redirect()->route('finclose.assets')->with('ok', 'Added '.$a->tag.'.');
        });
    }

    public function disposeAsset(Request $r, FixedAsset $asset)
    {
        return $this->guard(function () use ($r, $asset) {
            $this->close->dispose($r->user(), $asset, $r->input('date', now()->toDateString()));

            return back()->with('ok', 'Disposed. No further depreciation is taken. Book the disposal itself by journal.');
        });
    }

    public function deferrals(Request $r)
    {
        return $this->view('finclose.deferrals', ['rows' => Deferral::orderByDesc('id')->get(), 'accounts' => $this->accounts(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get()]);
    }

    private function view(string $v, array $d)
    {
        return view($v, $d);
    }

    public function saveDeferral(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->close->saveDeferral($r->user(), $r->all());

            return redirect()->route('finclose.deferrals')->with('ok', 'Schedule added. It posts when you run the month\'s close.');
        });
    }

    public function cancelDeferral(Request $r, Deferral $deferral)
    {
        return $this->guard(function () use ($r, $deferral) {
            $this->close->cancelDeferral($r->user(), $deferral);

            return back()->with('ok', 'Cancelled.');
        });
    }
}
