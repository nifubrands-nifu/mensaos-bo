<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\DateRange;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Supplier invoices: entry against an order, three-way match, approval, and what is still to pay. */
class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $svc) {}

    public function index(Request $r)
    {
        $dr = DateRange::parse($r->all());
        $q = SupplierInvoice::with(['supplier', 'order'])->orderByDesc('invoice_date')->orderByDesc('id')->limit(300);
        $dr->apply($q, 'invoice_date');
        if (($ids = $r->user()->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }
        if ($r->filled('status')) {
            $q->where('status', $r->input('status'));
        }

        return view('invoices.index', ['rows' => $q->get(), 'status' => $r->input('status'), 'dr' => $dr, 'payables' => $this->svc->payables($r->user()), 'siteNames' => Site::pluck('name', 'id')]);
    }

    public function form(Request $r)
    {
        $po = PurchaseOrder::with(['lines.item', 'supplier', 'site'])->findOrFail((int) $r->input('po'));
        abort_unless($r->user()->canSeeSite($po->site_id), 403);

        return view('invoices.form', ['po' => $po, 'left' => $this->svc->uninvoiced($po), 'adjItems' => \App\Models\PurchaseAdjustmentItem::where('is_active', true)->orderBy('name')->get()]);
    }

    public function store(Request $r)
    {
        $po = PurchaseOrder::findOrFail((int) $r->input('po'));
        try {
            $inv = $this->svc->enter($r->user(), $po, (string) $r->input('invoice_no'), (string) $r->input('invoice_date'), $r->input('stated_total'), array_values(array_map(fn ($l) => (array) $l, (array) $r->input('lines', []))), array_values(array_map(fn ($a) => (array) $a, (array) $r->input('adjustments', []))), $r->input('supplier_cu_no'));
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('invoices.show', $inv)->with('ok', $inv->exceptions ? 'Entered, with differences to review.' : 'Entered. It matches the order and what was received.');
    }

    public function show(Request $r, SupplierInvoice $invoice)
    {
        abort_unless($r->user()->canSeeSite($invoice->site_id), 403);
        $h = AuditEntry::where('entity_type', 'supplier_invoice')->where('entity_id', (string) $invoice->id)->orderBy('id')->get();
        $names = User::whereIn('id', $h->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return view('invoices.show', ['adjustments' => \App\Models\PurchaseAdjustment::with('item')->where('supplier_invoice_id', $invoice->id)->orderBy('id')->get(), 'inv' => $invoice->load(['supplier', 'order', 'lines.orderLine.item']), 'u' => $r->user(), 'siteName' => Site::find($invoice->site_id)?->name,
            'history' => $h->map(fn ($e) => ['when' => $e->created_at?->format('Y-m-d H:i'), 'action' => $e->action, 'by' => $names[$e->actor_user_id] ?? '—', 'reason' => $e->reason])]);
    }

    public function adjustment(Request $r, \App\Models\PurchaseAdjustment $adjustment, string $decision)
    {
        try {
            app(\App\Services\PurchaseAdjustmentService::class)->decide($r->user(), $adjustment, $decision, $r->input('reason'));
        } catch (ValidationException $e) {
            return back()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return back()->with('ok', $decision === 'approve' ? 'Adjustment approved.' : 'Adjustment rejected.');
    }

    public function edit(Request $r, SupplierInvoice $invoice)
    {
        abort_unless($r->user()->allows('purchasing.manage') && $r->user()->canSeeSite($invoice->site_id), 403);
        abort_unless(in_array($invoice->status, ['entered', 'disputed'], true), 409, 'Only an invoice that is not yet approved can be edited.');

        return view('invoices.edit', ['inv' => $invoice->load('supplier', 'order')]);
    }

    public function update(Request $r, SupplierInvoice $invoice)
    {
        try {
            $this->svc->amend($r->user(), $invoice, (string) $r->input('invoice_no'), (string) $r->input('invoice_date'));
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('invoices.show', $invoice)->with('ok', 'Invoice updated.');
    }

    public function act(Request $r, SupplierInvoice $invoice, string $action)
    {
        try {
            $this->svc->act($r->user(), $invoice, $action, $r->input('reason'));
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('invoices.show', $invoice)->with('ok', 'Done.');
    }
}
