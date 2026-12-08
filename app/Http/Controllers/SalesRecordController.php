<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Customer;
use App\Models\EtimsEvent;
use App\Models\FinancialAccount;
use App\Models\GlAccount;
use App\Models\SalesRecord;
use App\Models\Site;
use App\Services\SalesRecordService;
use Illuminate\Http\Request;

/** Other sales: post them, receive payments against them, issue payment receipts. */
class SalesRecordController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly SalesRecordService $svc) {}

    private function sites(Request $r)
    {
        return Site::orderBy('name')->get()->filter(fn ($s) => $r->user()->canSeeSite($s->id))->values();
    }

    public function index(Request $r)
    {
        $ids = $r->user()->siteIds();
        $q = SalesRecord::query()->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id');
        if (in_array($r->query('status'), ['draft', 'posted', 'void'], true)) {
            $q->where('status', $r->query('status'));
        }
        if ($r->query('open')) {
            $q->where('status', 'posted')->whereColumn('paid_cents', '<', 'total_cents');
        }
        $rows = $q->limit(200)->get();
        $etims = EtimsEvent::where('kind', 'sale')->where('doc_type', 'sales_record')->whereIn('doc_id', $rows->pluck('id'))->get()->keyBy('doc_id');

        return view('sales_records.index', ['rows' => $rows, 'etims' => $etims, 'sites' => Site::pluck('code', 'id')]);
    }

    public function create(Request $r)
    {
        return view('sales_records.form', ['rec' => null, 'sites' => $this->sites($r), 'revenue' => GlAccount::where('type', 'revenue')->where('is_active', true)->orderBy('code')->get(), 'customers' => Customer::orderBy('display_name')->limit(500)->get(['id', 'display_name'])]);
    }

    public function edit(Request $r, SalesRecord $record)
    {
        abort_unless($record->status === 'draft' && $r->user()->canSeeSite($record->site_id), 404);

        return view('sales_records.form', ['rec' => $record, 'sites' => $this->sites($r), 'revenue' => GlAccount::where('type', 'revenue')->where('is_active', true)->orderBy('code')->get(), 'customers' => Customer::orderBy('display_name')->limit(500)->get(['id', 'display_name'])]);
    }

    public function store(Request $r, ?SalesRecord $record = null)
    {
        return $this->guard(function () use ($r, $record) {
            $rec = $this->svc->create($r->user(), $r->all(), $record);
            if ($r->input('then') === 'post') {
                $rec = $this->svc->post($r->user(), $rec);

                return redirect()->route('sales.show', $rec)->with('ok', 'Sale '.$rec->number.' posted.');
            }

            return redirect()->route('sales.show', $rec)->with('ok', 'Draft '.$rec->number.' saved.');
        });
    }

    public function show(Request $r, SalesRecord $record)
    {
        abort_unless($r->user()->canSeeSite($record->site_id), 404);
        $ids = $r->user()->siteIds();

        return view('sales_records.show', ['rec' => $record, 'site' => Site::find($record->site_id), 'receipts' => $record->receipts()->get(), 'methods' => SalesRecordService::METHODS,
            'accounts' => FinancialAccount::where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $record->site_id))->orderBy('name')->get(),
            'sale' => EtimsEvent::where('kind', 'sale')->where('doc_type', 'sales_record')->where('doc_id', $record->id)->first(), 'events' => EtimsEvent::where('doc_type', 'sales_record')->where('doc_id', $record->id)->orderBy('id')->get()]);
    }

    public function post(Request $r, SalesRecord $record)
    {
        return $this->guard(function () use ($r, $record) {
            $this->svc->post($r->user(), $record);

            return back()->with('ok', 'Sale posted.');
        });
    }

    public function receive(Request $r, SalesRecord $record)
    {
        return $this->guard(function () use ($r, $record) {
            $rc = $this->svc->receive($r->user(), $record, $r->input('amount'), (string) $r->input('method'), (int) $r->input('financial_account_id'), $r->input('reference'), $r->input('received_on'));

            return back()->with('ok', 'Payment receipt '.$rc->number.' issued'.($rc->kind === 'deposit' ? ' (a deposit: eTIMS is told when the sale is fully paid).' : '.'));
        });
    }

    public function void(Request $r, SalesRecord $record)
    {
        return $this->guard(function () use ($r, $record) {
            $this->svc->void($r->user(), $record, (string) $r->input('reason'));

            return back()->with('ok', 'Sale voided.');
        });
    }

    public function receipt(Request $r, \App\Models\SalesReceipt $receipt)
    {
        abort_unless($r->user()->canSeeSite($receipt->site_id), 404);

        return redirect()->route('documents.print', ['type' => 'sales_receipt', 'id' => $receipt->id]);
    }

    public function print(Request $r, SalesRecord $record)
    {
        abort_unless($r->user()->canSeeSite($record->site_id), 404);

        return redirect()->route('documents.print', ['type' => 'sales_record', 'id' => $record->id]);
    }
}
