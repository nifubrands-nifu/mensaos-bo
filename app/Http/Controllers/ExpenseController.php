<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\Site;
use App\Models\User;
use App\Models\ExpenseReceipt;
use App\Services\ExpensePolicyService;
use App\Services\ExpenseReceiptService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Expense claims. */
class ExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $svc) {}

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
        $u = $r->user();
        $dr = \App\Support\DateRange::parse($r->all());
        $q = Expense::with(['category', 'claimant'])->orderByDesc('expense_date')->orderByDesc('id')->limit(300);
        $dr->apply($q, 'expense_date');
        if ($r->input('scope') !== 'all' || ! $u->allows('finance.view')) {
            $q->where('claimant_id', $u->id);
        } elseif (($ids = $u->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }
        if ($r->filled('status')) {
            $q->where('status', $r->input('status'));
        }

        return view('expenses.index', ['dr' => $dr, 'rows' => $q->get(), 'all' => $r->input('scope') === 'all' && $u->allows('finance.view'), 'status' => $r->input('status'), 'canSeeAll' => $u->allows('finance.view'), 'siteNames' => Site::pluck('name', 'id'),
            'cats' => ExpenseCategory::orderBy('name')->get(), 'canCats' => $u->allows('finance.manage'), 'editCat' => $r->filled('cat') ? ExpenseCategory::find($r->input('cat')) : null]);
    }

    public function saveCategory(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveCategory($r->user(), $r->filled('id') ? ExpenseCategory::findOrFail($r->input('id')) : null, (string) $r->input('name'), $r->boolean('is_active'));

            return redirect()->route('expenses.index')->with('ok', 'Category saved.');
        });
    }

    public function form(Request $r, ?Expense $expense = null)
    {
        if ($expense) {
            abort_unless($expense->claimant_id === $r->user()->id && $expense->status === 'draft', 403);
        }

        return view('expenses.form', ['e' => $expense, 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'cats' => ExpenseCategory::where('is_active', true)->orderBy('name')->get()]);
    }

    public function save(Request $r, ?Expense $expense = null)
    {
        return $this->guard(function () use ($r, $expense) {
            $e = $this->svc->save($r->user(), $expense, $r->all());

            return redirect()->route('expenses.show', $e)->with('ok', 'Saved as a draft. Submit it when it is ready.');
        });
    }

    public function show(Request $r, Expense $expense)
    {
        abort_unless($this->svc->canSee($r->user(), $expense), 403);
        $h = AuditEntry::where('entity_type', 'expense')->where('entity_id', (string) $expense->id)->orderBy('id')->get();
        $names = User::whereIn('id', $h->pluck('actor_user_id')->filter())->pluck('name', 'id');
        $fin = app(FinanceService::class);

        return view('expenses.show', ['e' => $expense->load(['category', 'claimant']), 'u' => $r->user(), 'siteName' => Site::find($expense->site_id)?->name,
            'receipts' => ExpenseReceipt::where('expense_id', $expense->id)->orderBy('id')->get(), 'flagText' => ExpensePolicyService::FLAGS,
            'accounts' => FinancialAccount::where('is_active', true)->where('currency', $expense->currency)->orderBy('name')->get()->filter(fn ($a) => $fin->canSee($r->user(), $a))->values(), 'accountName' => $expense->financial_account_id ? FinancialAccount::find($expense->financial_account_id)?->name : null,
            'history' => $h->map(fn ($x) => ['when' => $x->created_at?->format('Y-m-d H:i'), 'action' => $x->action, 'by' => $names[$x->actor_user_id] ?? '—', 'reason' => $x->reason])]);
    }

    public function attach(Request $r, Expense $expense)
    {
        return $this->guard(function () use ($r, $expense) {
            $r->validate(['file' => 'required|file']);
            app(ExpenseReceiptService::class)->attach($r->user(), $expense, $r->file('file'));

            return redirect()->route('expenses.show', $expense)->with('ok', 'Receipt attached. Check the suggestion below before you use it.');
        });
    }

    public function applyReceipt(Request $r, Expense $expense, ExpenseReceipt $receipt)
    {
        return $this->guard(function () use ($r, $expense, $receipt) {
            app(ExpenseReceiptService::class)->apply($r->user(), $expense, $receipt);

            return redirect()->route('expenses.show', $expense)->with('ok', 'Suggestion applied to the claim. Check the figures.');
        });
    }

    public function receipt(Request $r, ExpenseReceipt $receipt)
    {
        try {
            $bytes = app(ExpenseReceiptService::class)->open($r->user(), $receipt);
        } catch (ApiError $e) {
            abort($e->status, $e->getMessage());
        }

        return response($bytes, 200, ['Content-Type' => $receipt->mime, 'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $receipt->original_name).'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function policy(Request $r)
    {
        return view('expenses.policy', ['cats' => ExpenseCategory::orderBy('name')->get(), 'default' => \App\Models\Setting::get('expense_receipt_over_cents')]);
    }

    public function savePolicy(Request $r)
    {
        return $this->guard(function () use ($r) {
            $svc = app(ExpensePolicyService::class);
            $svc->saveDefault($r->user(), $r->input('default'));
            foreach ((array) $r->input('cat', []) as $id => $v) {
                if ($c = ExpenseCategory::find((int) $id)) {
                    $svc->saveLimits($r->user(), $c, $v['max'] ?? '', $v['receipt'] ?? '');
                }
            }

            return redirect()->route('expenses.policy')->with('ok', 'Policy saved.');
        });
    }

    public function act(Request $r, Expense $expense, string $action)
    {
        return $this->guard(function () use ($r, $expense, $action) {
            $this->svc->act($r->user(), $expense, $action, $r->input('reason'), $r->filled('account') ? (int) $r->input('account') : null, $r->input('reference'));

            return redirect()->route('expenses.show', $expense)->with('ok', 'Done.');
        });
    }
}
