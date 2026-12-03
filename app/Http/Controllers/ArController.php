<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\ArAllocation;
use App\Models\ArCreditNote;
use App\Models\ArInvoice;
use App\Models\ArRecurring;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\FinancialAccount;
use App\Models\GlAccount;
use App\Services\ArService;
use Illuminate\Http\Request;

/** Customer invoices on the credit accounts: invoicing, credit approval, receipts and matching, credit notes, recurring invoices. */
class ArController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ArService $svc) {}

    private function names()
    {
        return CorporateAccount::all()->mapWithKeys(fn ($a) => [$a->id => ($a->number.' '.$this->svc->customerName($a))]);
    }

    public function index(Request $r)
    {
        $q = ArInvoice::query()->orderByDesc('id');
        if (in_array($r->query('status'), ['draft', 'pending', 'issued', 'rejected', 'void'], true)) {
            $q->where('status', $r->query('status'));
        }
        if ($r->filled('account')) {
            $q->where('corporate_account_id', (int) $r->query('account'));
        }
        if ($r->query('open')) {
            $q->where('status', 'issued')->whereColumn('settled_cents', '<', 'total_cents');
        }
        $all = ArInvoice::where('status', 'issued')->get();
        $open = $all->filter(fn ($i) => $i->outstanding() > 0);
        $today = now()->toDateString();

        return view('ar.index', ['rows' => $q->limit(200)->get(), 'names' => $this->names(), 'kpi' => ['open' => $open->sum(fn ($i) => $i->outstanding()), 'overdue' => $open->filter(fn ($i) => $i->due_date->toDateString() < $today)->sum(fn ($i) => $i->outstanding()),
            'pending' => ArInvoice::where('status', 'pending')->count(), 'count' => $open->count()]]);
    }

    public function create(Request $r)
    {
        return view('ar.form', ['names' => $this->names(), 'revenue' => GlAccount::where('type', 'revenue')->where('is_active', true)->orderBy('code')->get(), 'pick' => (int) $r->query('account')]);
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = CorporateAccount::findOrFail((int) $r->input('account'));
            $inv = $this->svc->create($r->user(), $a, $r->only(['issue_date', 'due_date', 'reference', 'notes']) + ['lines' => array_values((array) $r->input('lines', []))]);
            if ($r->input('then') === 'issue') {
                $inv = $this->svc->issue($r->user(), $inv);
            }

            return redirect()->route('ar.show', $inv)->with('ok', match ($inv->status) { 'issued' => 'Invoice issued.', 'pending' => 'The invoice would take the account past its limit. It waits for credit approval by someone else.', default => 'Draft saved.' });
        });
    }

    public function show(Request $r, ArInvoice $invoice)
    {
        $a = CorporateAccount::find($invoice->corporate_account_id);

        return view('ar.show', ['inv' => $invoice, 'lines' => $invoice->lines()->get(), 'a' => $a, 'customer' => Customer::find($a->customer_id), 'allocs' => ArAllocation::where('ar_invoice_id', $invoice->id)->get(), 'ledger' => CustomerLedger::whereIn('id', ArAllocation::where('ar_invoice_id', $invoice->id)->pluck('ledger_id'))->get()->keyBy('id'),
            'credits' => ArCreditNote::where('ar_invoice_id', $invoice->id)->get(), 'onAccount' => $invoice->status === 'issued' ? $this->svc->onAccount($a) : [], 'svc' => $this->svc, 'revenue' => GlAccount::where('type', 'revenue')->where('is_active', true)->orderBy('code')->get(),
            'reminders' => \DB::table('ar_reminders')->where('ar_invoice_id', $invoice->id)->orderBy('stage')->get()]);
    }

    /** Printing goes through the document templates (Administration > Document templates). */
    public function print(Request $r, ArInvoice $invoice)
    {
        return redirect()->route('documents.print', ['type' => 'ar_invoice', 'id' => $invoice->id]);
    }

    public function issue(Request $r, ArInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $i = $this->svc->issue($r->user(), $invoice);

            return back()->with('ok', $i->status === 'issued' ? 'Invoice issued.' : 'Over the credit limit: waiting for credit approval.');
        });
    }

    public function decide(Request $r, ArInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $i = $this->svc->decide($r->user(), $invoice, $r->input('decision') === 'approve', $r->input('note'));

            return back()->with('ok', $i->status === 'issued' ? 'Approved and issued.' : 'Refused.');
        });
    }

    public function void(Request $r, ArInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $this->svc->void($r->user(), $invoice, (string) $r->input('reason'));

            return back()->with('ok', 'Voided.');
        });
    }

    public function credit(Request $r, ArInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $cn = $this->svc->creditNote($r->user(), $invoice, array_values((array) $r->input('lines', [])), (string) $r->input('reason'));

            return back()->with('ok', 'Credit note '.$cn->number.' issued.');
        });
    }

    public function receiveForm(Request $r)
    {
        $a = $r->filled('account') ? CorporateAccount::find((int) $r->query('account')) : null;

        return view('ar.receive', ['names' => $this->names(), 'a' => $a, 'open' => $a ? ArInvoice::where('corporate_account_id', $a->id)->where('status', 'issued')->whereColumn('settled_cents', '<', 'total_cents')->orderBy('due_date')->get() : collect(),
            'fin' => FinancialAccount::where('is_active', true)->orderBy('name')->get(), 'onAccount' => $a ? $this->svc->onAccount($a) : []]);
    }

    public function receive(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = CorporateAccount::findOrFail((int) $r->input('account'));
            $alloc = $r->input('mode') === 'chosen' ? (array) $r->input('alloc', []) : ($r->input('mode') === 'deposit' ? [] : null);
            $res = $this->svc->receive($r->user(), $a, $r->input('amount'), (int) $r->input('financial_account_id'), (string) $r->input('reference'), $alloc);

            return redirect()->route('ar.receive', ['account' => $a->id])->with('ok', number_format($res['matched'] / 100, 2).' matched to invoices, '.number_format($res['on_account'] / 100, 2).' held on account.');
        });
    }

    public function allocate(Request $r, ArInvoice $invoice)
    {
        return $this->guard(function () use ($r, $invoice) {
            $e = CustomerLedger::findOrFail((int) $r->input('ledger_id'));
            $n = $this->svc->allocate($r->user(), $e, $invoice, (int) round((float) $r->input('amount', 0) * 100));

            return back()->with('ok', number_format($n / 100, 2).' matched.');
        });
    }

    public function unallocate(Request $r, ArAllocation $allocation)
    {
        return $this->guard(function () use ($r, $allocation) {
            $this->svc->unallocate($r->user(), $allocation);

            return back()->with('ok', 'Match removed. The money is back on account.');
        });
    }

    public function recurring()
    {
        return view('ar.recurring', ['rows' => ArRecurring::orderByDesc('id')->get(), 'names' => $this->names(), 'revenue' => GlAccount::where('type', 'revenue')->where('is_active', true)->orderBy('code')->get()]);
    }

    public function saveRecurring(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveRecurring($r->user(), CorporateAccount::findOrFail((int) $r->input('account')), $r->only(['title', 'frequency', 'next_date', 'end_date']) + ['lines' => array_values((array) $r->input('lines', []))]);

            return redirect()->route('ar.recurring')->with('ok', 'Recurring invoice saved.');
        });
    }

    public function recurringStatus(Request $r, ArRecurring $recurring)
    {
        return $this->guard(function () use ($r, $recurring) {
            $this->svc->setRecurring($r->user(), $recurring, (string) $r->input('status'));

            return back()->with('ok', 'Saved.');
        });
    }

    public function runRecurring(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->svc->runRecurring($r->user());

            return back()->with('ok', $x['made'].' invoice(s) issued, '.$x['waiting'].' waiting for credit approval.');
        });
    }

    public function remind(Request $r)
    {
        abort_unless($r->user()->allows('accounts.manage'), 403);
        $x = $this->svc->sendReminders();

        return back()->with('ok', $x['sent'].' reminder(s) sent, '.$x['no_email'].' could not be emailed (no billing email, or it failed).');
    }
}
