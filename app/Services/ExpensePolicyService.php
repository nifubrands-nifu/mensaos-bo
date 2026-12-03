<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseReceipt;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Expense policy: a limit per claim and a receipt rule per category, and flags for what looks wrong (over the limit, a receipt already used, the same claim twice). */
class ExpensePolicyService
{
    public const FLAGS = ['over_limit' => 'Above the category limit', 'duplicate_receipt' => 'The same receipt picture is on another claim', 'duplicate_claim' => 'The same person claimed the same amount for the same day and category', 'duplicate_ref' => 'The same receipt number and amount are on another claim'];

    private function cents(mixed $v, string $field): ?int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $s)) {
            throw ValidationException::withMessages([$field => 'Enter an amount like 5000, or leave it blank for none.']);
        }

        return (int) round((float) $s * 100);
    }

    public function saveLimits(User $by, ExpenseCategory $c, mixed $max, mixed $receiptOver): ExpenseCategory
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $c->update(['max_cents' => $this->cents($max, 'max'), 'receipt_over_cents' => $this->cents($receiptOver, 'receipt_over')]);
        Audit::record('expense_policy.category', 'expense_category', $c->id, null, ['max_cents' => $c->max_cents, 'receipt_over_cents' => $c->receipt_over_cents]);

        return $c;
    }

    public function saveDefault(User $by, mixed $receiptOver): void
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $v = $this->cents($receiptOver, 'receipt_over');
        Setting::put('expense_receipt_over_cents', $v ?? '');
        Audit::record('expense_policy.default', 'setting', 'expense_receipt_over_cents', null, ['value' => $v]);
    }

    /** The amount above which this category needs a receipt file, or null for no rule. */
    public function receiptThreshold(ExpenseCategory $c): ?int
    {
        if ($c->receipt_over_cents !== null) {
            return (int) $c->receipt_over_cents;
        }
        $d = Setting::get('expense_receipt_over_cents');

        return $d === null || $d === '' ? null : (int) $d;
    }

    /** @return list<string> flag keys */
    public function flags(Expense $e): array
    {
        $f = [];
        $c = ExpenseCategory::find($e->expense_category_id);
        if ($c && $c->max_cents !== null && (int) $e->amount_cents > (int) $c->max_cents) {
            $f[] = 'over_limit';
        }
        $live = ['draft', 'submitted', 'approved', 'paid'];
        $hashes = ExpenseReceipt::where('expense_id', $e->id)->pluck('sha256');
        if ($hashes->isNotEmpty() && DB::table('expense_receipts as r')->join('expenses as x', 'x.id', '=', 'r.expense_id')->whereIn('r.sha256', $hashes)->where('r.expense_id', '!=', $e->id)->whereIn('x.status', $live)->exists()) {
            $f[] = 'duplicate_receipt';
        }
        if (Expense::where('id', '!=', $e->id)->where('claimant_id', $e->claimant_id)->whereDate('expense_date', $e->expense_date)->where('amount_cents', $e->amount_cents)->where('expense_category_id', $e->expense_category_id)->whereIn('status', $live)->exists()) {
            $f[] = 'duplicate_claim';
        }
        if ($e->receipt_ref && Expense::where('id', '!=', $e->id)->where('receipt_ref', $e->receipt_ref)->where('amount_cents', $e->amount_cents)->whereIn('status', $live)->exists()) {
            $f[] = 'duplicate_ref';
        }

        return $f;
    }

    /** Called when a claim is submitted: refuses it without a required receipt, and records the flags the approver will see. */
    public function onSubmit(Expense $e): void
    {
        $c = ExpenseCategory::find($e->expense_category_id);
        $need = $c ? $this->receiptThreshold($c) : null;
        if ($need !== null && (int) $e->amount_cents > $need && ! ExpenseReceipt::where('expense_id', $e->id)->exists()) {
            throw ValidationException::withMessages(['receipt' => 'A receipt is needed for a claim above '.number_format($need / 100, 2).'. Attach a photo or PDF of it first.']);
        }
        $flags = $this->flags($e);
        $e->update(['policy_flags' => $flags ?: null]);
        if ($flags) {
            Audit::record('expense.flagged', 'expense', $e->id, null, ['flags' => $flags], null, $e->site_id);
        }
    }
}
