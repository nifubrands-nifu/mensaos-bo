<?php

namespace App\Http\Controllers;

use App\Models\AccountEntry;
use App\Models\AuditEntry;
use App\Models\FinancialAccount;
use App\Models\PaymentBatch;
use App\Models\Site;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\FinanceService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Financial accounts, their entries and transfers, supplier payment batches, and supplier balances. */
class FinanceController extends Controller
{
    public function __construct(private readonly FinanceService $svc) {}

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

    private function visibleAccounts(User $u)
    {
        return FinancialAccount::orderBy('name')->get()->filter(fn ($a) => $this->svc->canSee($u, $a))->values();
    }

    public function accounts(Request $r)
    {
        $accts = $this->visibleAccounts($r->user());
        $edit = $r->filled('edit') ? $accts->firstWhere('id', (int) $r->input('edit')) : null;

        return view('finance.accounts', ['rows' => $accts->map(fn ($a) => ['a' => $a, 'balance' => $a->balanceCents()]), 'edit' => $edit, 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'kinds' => FinanceService::KINDS,
            'users' => \App\Models\User::orderBy('name')->get(['id', 'name']), 'siteNames' => Site::pluck('name', 'id'), 'can' => $r->user()->allows('finance.manage'), 'balances' => $this->svc->supplierBalances($r->user())]);
    }

    public function saveAccount(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = $r->filled('id') ? FinancialAccount::findOrFail($r->input('id')) : null;
            $this->svc->saveAccount($r->user(), $a, $r->all() + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('finance.accounts')->with('ok', 'Account saved.');
        });
    }

    public function account(Request $r, FinancialAccount $account)
    {
        abort_unless($this->svc->canSee($r->user(), $account), 403);

        return view('finance.account', ['a' => $account, 'balance' => $account->balanceCents(), 'entries' => AccountEntry::where('financial_account_id', $account->id)->orderByDesc('id')->limit(100)->get(),
            'reversed' => AccountEntry::where('financial_account_id', $account->id)->whereNotNull('reverses_id')->pluck('reverses_id')->flip(), 'others' => $this->visibleAccounts($r->user())->where('is_active', true)->where('currency', $account->currency)->where('id', '!=', $account->id),
            'u' => $r->user()]);
    }

    public function record(Request $r, FinancialAccount $account)
    {
        return $this->guard(function () use ($r, $account) {
            $e = $this->svc->record($r->user(), $account->id, (string) $r->input('type'), $r->input('amount'), $r->input('reference'), $r->input('reason'));
            $r->file('slip') && app(\App\Services\CashHandlingService::class)->attach($r->user(), $e, $r->file('slip'));

            return redirect()->route('finance.account', $account)->with('ok', 'Recorded.');
        });
    }

    /** Take money out of a safe: top up petty cash, bank it, pay for something, or another reason. */
    public function safeWithdraw(Request $r, FinancialAccount $account)
    {
        return $this->guard(function () use ($r, $account) {
            app(\App\Services\CashHandlingService::class)->withdraw($r->user(), $account, (string) $r->input('purpose'), $r->input('amount'), $r->filled('to') ? (int) $r->input('to') : null,
                $r->filled('category') ? (int) $r->input('category') : null, $r->input('payee'), $r->input('reference'), $r->input('reason'), $r->file('slip'));

            return redirect()->route('finance.account', $account)->with('ok', 'Money taken out of the safe.');
        });
    }

    /** A banking slip or voucher kept against an entry. */
    public function document(Request $r, \App\Models\AccountEntryDocument $doc)
    {
        $entry = AccountEntry::findOrFail($doc->account_entry_id);
        abort_unless($this->svc->canSee($r->user(), FinancialAccount::findOrFail($entry->financial_account_id)), 403);
        abort_unless(\Illuminate\Support\Facades\Storage::disk('local')->exists($doc->path), 404);

        return \Illuminate\Support\Facades\Storage::disk('local')->response($doc->path, $doc->original_name, ['Content-Type' => $doc->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    public function transfer(Request $r, FinancialAccount $account)
    {
        return $this->guard(function () use ($r, $account) {
            $this->svc->transfer($r->user(), $account->id, (int) $r->input('to'), $r->input('amount'), $r->input('reference'), $r->input('reason'));

            return redirect()->route('finance.account', $account)->with('ok', 'Transferred.');
        });
    }

    public function reverse(Request $r, AccountEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $this->svc->reverse($r->user(), $entry->id, (string) $r->input('reason'));

            return redirect()->route('finance.account', $entry->financial_account_id)->with('ok', 'Reversed.');
        });
    }

    public function payments(Request $r)
    {
        $vis = $this->visibleAccounts($r->user());

        return view('finance.payments', ['rows' => PaymentBatch::with('account')->whereIn('financial_account_id', $vis->pluck('id'))->orderByDesc('id')->limit(200)->get(), 'can' => $r->user()->allows('finance.manage')]);
    }

    public function newPayment(Request $r)
    {
        $ids = $r->user()->siteIds();
        $invoices = SupplierInvoice::with('supplier')->where('status', 'approved')->whereNull('payment_batch_id')->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderBy('due_date')->limit(300)->get();

        return view('finance.payment-new', ['invoices' => $invoices, 'accounts' => $this->visibleAccounts($r->user())->where('is_active', true), 'currencies' => Site::pluck('currency', 'id')]);
    }

    public function createPayment(Request $r)
    {
        return $this->guard(fn () => redirect()->route('finance.payment', $this->svc->createBatch($r->user(), (int) $r->input('account'), (array) $r->input('invoices', [])))->with('ok', 'Batch prepared. It needs approval before it can be paid.'));
    }

    public function payment(Request $r, PaymentBatch $batch)
    {
        abort_unless($this->svc->canSee($r->user(), $batch->account), 403);
        $h = AuditEntry::where('entity_type', 'payment_batch')->where('entity_id', (string) $batch->id)->orderBy('id')->get();
        $names = User::whereIn('id', $h->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return view('finance.payment', ['b' => $batch->load('lines.invoice.supplier'), 'u' => $r->user(), 'history' => $h->map(fn ($e) => ['when' => $e->created_at?->format('Y-m-d H:i'), 'action' => $e->action, 'by' => $names[$e->actor_user_id] ?? '—', 'reason' => $e->reason])]);
    }

    public function paymentAct(Request $r, PaymentBatch $batch, string $action)
    {
        return $this->guard(function () use ($r, $batch, $action) {
            $this->svc->batchAction($r->user(), $batch, $action, $r->input('reason'), $r->input('reference'));

            return redirect()->route('finance.payment', $batch)->with('ok', 'Done.');
        });
    }
}
