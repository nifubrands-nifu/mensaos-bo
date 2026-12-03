<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Expense claims: a person records what they spent, submits it, someone else approves it, and finance pays it out of a cash, bank or
 * petty-cash account (one withdrawal, posted once). States: draft → submitted → approved → paid; or rejected (back to draft), cancelled, voided
 * (a paid claim undone with a reversal). Every move is audited with who and why.
 */
class ExpenseService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /** May this user see this claim at all? Own claims, or anything at their sites for people who can view finance. */
    public function canSee(User $u, Expense $e): bool
    {
        return $e->claimant_id === $u->id || ($u->allows('finance.view') && $u->canSeeSite($e->site_id));
    }

    public function saveCategory(User $by, ?ExpenseCategory $c, string $name, bool $active): ExpenseCategory
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter the category name.');
        }
        if (ExpenseCategory::where('name', $name)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('name', 'That category already exists.');
        }
        $c = $c ? tap($c)->update(['name' => $name, 'is_active' => $active]) : ExpenseCategory::create(['name' => $name, 'is_active' => $active]);
        Audit::record('expense_category.save', 'expense_category', $c->id, null, ['name' => $name, 'active' => $active]);

        return $c;
    }

    public function save(User $by, ?Expense $e, array $in): Expense
    {
        if (! $by->allows('expenses.claim')) {
            throw new ApiError('You are not allowed to submit claims.', 'FORBIDDEN', 403);
        }
        $site = Site::find((int) ($in['site_id'] ?? 0));
        if (! $site || ! $by->canSeeSite($site->id)) {
            $this->fail('site_id', 'Choose the site the expense belongs to.');
        }
        $cat = ExpenseCategory::find((int) ($in['expense_category_id'] ?? 0));
        if (! $cat || ! $cat->is_active) {
            $this->fail('expense_category_id', 'Choose a category.');
        }
        $desc = trim((string) ($in['description'] ?? ''));
        if ($desc === '' || mb_strlen($desc) > 255) {
            $this->fail('description', 'Say what the money was spent on.');
        }
        $date = (string) ($in['expense_date'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $date > now()->toDateString()) {
            $this->fail('expense_date', 'Use the date it was spent, like 2026-12-31 (not in the future).');
        }
        if (! is_numeric($in['amount'] ?? null) || (float) $in['amount'] <= 0 || (float) $in['amount'] > 1000000000) {
            $this->fail('amount', 'Enter the total amount above zero.');
        }
        $amount = (int) round((float) $in['amount'] * 100);
        $taxIn = ($in['tax'] ?? '') === '' ? 0 : $in['tax'];
        if (! is_numeric($taxIn) || (float) $taxIn < 0 || (int) round((float) $taxIn * 100) > $amount) {
            $this->fail('tax', 'Tax must be zero or more and no more than the total.');
        }
        $data = ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => $desc, 'expense_date' => $date, 'amount_cents' => $amount, 'tax_cents' => (int) round((float) $taxIn * 100),
            'currency' => strtoupper((string) $site->currency), 'receipt_ref' => ($in['receipt_ref'] ?? '') !== '' ? mb_substr(trim((string) $in['receipt_ref']), 0, 80) : null];

        return DB::transaction(function () use ($by, $e, $data) {
            if ($e) {
                $e = Expense::lockForUpdate()->findOrFail($e->id);
                if ($e->claimant_id !== $by->id) {
                    throw new ApiError('Only the person who made the claim can change it.', 'FORBIDDEN', 403);
                }
                if ($e->status !== 'draft') {
                    throw new ApiError('Only a draft can be edited.', 'BAD_STATE', 409);
                }
                $e->update($data);
            } else {
                $e = Expense::create($data + ['claimant_id' => $by->id, 'status' => 'draft']);
                $e->update(['number' => 'EXP-'.str_pad((string) $e->id, 5, '0', STR_PAD_LEFT)]);
            }
            Audit::record($e->wasRecentlyCreated ? 'expense.create' : 'expense.update', 'expense', $e->id, null, ['number' => $e->number, 'amount_cents' => $e->amount_cents], null, $e->site_id);

            return $e;
        });
    }

    /** @var array<string, array{0: list<string>, 1: string}> action => [from statuses, to status] */
    public const MOVES = ['submit' => [['draft'], 'submitted'], 'cancel' => [['draft', 'submitted'], 'cancelled'], 'reopen' => [['rejected'], 'draft'], 'approve' => [['submitted'], 'approved'],
        'reject' => [['submitted'], 'rejected'], 'pay' => [['approved'], 'paid'], 'void' => [['paid'], 'voided']];

    public function act(User $by, Expense $e, string $action, ?string $reason = null, ?int $accountId = null, ?string $reference = null): Expense
    {
        [$from, $to] = self::MOVES[$action] ?? throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        $reason = trim((string) $reason);
        $reference = trim((string) $reference);
        $own = in_array($action, ['submit', 'cancel', 'reopen'], true);
        if ($own ? $e->claimant_id !== $by->id : ! $by->allows('finance.approve')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (in_array($action, ['cancel', 'reject', 'void'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }
        if ($action === 'pay' && ($reference === '' || mb_strlen($reference) > 80 || ! $accountId)) {
            $this->fail('reference', 'Choose the account to pay from and enter the payment reference.');
        }

        $done = DB::transaction(function () use ($by, $e, $action, $from, $to, $reason, $accountId, $reference) {
            $e = Expense::lockForUpdate()->findOrFail($e->id);
            if ($e->claimant_id !== $by->id && ! $by->canSeeSite($e->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if (! in_array($e->status, $from, true)) {
                throw new ApiError("A {$e->status} claim cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            if (in_array($action, ['approve', 'reject'], true) && Setting::needsSecond($by) && $e->claimant_id === $by->id) {
                throw new ApiError('You cannot decide on your own claim.', 'SELF_APPROVAL', 403);
            }
            if ($action === 'submit') {
                app(ExpensePolicyService::class)->onSubmit($e);
            }
            if ($action === 'approve' && ! empty($e->policy_flags) && $reason === '') {
                $this->fail('reason', 'This claim was flagged ('.implode('; ', array_map(fn ($k) => strtolower(ExpensePolicyService::FLAGS[$k] ?? $k), (array) $e->policy_flags)).'). Give the reason for approving it.');
            }
            $fin = app(FinanceService::class);
            $before = ['status' => $e->status];
            $upd = ['status' => $to, 'status_reason' => $reason ?: null];
            if ($action === 'approve') {
                $upd += ['approved_by' => $by->id];
            }
            if ($action === 'pay') {
                $acct = $fin->lockAccountFor($by, $accountId);
                if ($acct->currency !== $e->currency) {
                    throw new ApiError("The claim is in {$e->currency} but the account is in {$acct->currency}.", 'CURRENCY_MISMATCH', 422);
                }
                $fin->postEntry($acct, -$e->amount_cents, 'expense', $by, ['ref_type' => 'expense', 'ref_id' => $e->id, 'reference' => $reference, 'reason' => 'Expense '.$e->number]);
                $upd += ['financial_account_id' => $acct->id, 'paid_by' => $by->id, 'paid_at' => now(), 'payment_reference' => $reference];
            }
            if ($action === 'void') {
                $paid = AccountEntry::where('ref_type', 'expense')->where('ref_id', $e->id)->where('type', 'expense')->firstOrFail();
                $acct = $fin->lockAccountFor($by, $e->financial_account_id);
                $fin->postEntry($acct, -$paid->amount_cents, 'reversal', $by, ['reverses_id' => $paid->id, 'ref_type' => 'expense', 'ref_id' => $e->id, 'reason' => mb_substr($reason, 0, 255)]);
            }
            $e->update($upd);
            Audit::record("expense.$action", 'expense', $e->id, $before, ['status' => $to, 'amount_cents' => $e->amount_cents], $reason ?: null, $e->site_id);

            return $e;
        });
        if ($action === 'submit') {
            \App\Services\Push\Notifier::needsDecision('finance.approve', $done->site_id, $by->id, 'expense.submitted', 'Expense to approve', ($done->number ?: 'A claim').' · '.number_format($done->amount_cents / 100, 2).' '.$done->currency, ['type' => 'exp', 'id' => $done->id]);
        }

        return $done;
    }
}
