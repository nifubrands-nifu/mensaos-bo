<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\PettyVoucher;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Petty cash vouchers. Money is withdrawn from the bank into a cash location (a transfer, the "float"); small expenses are then paid out of that
 * location against a voucher. A voucher is asked for by one person, approved by another and paid by the custodian; the payout is one ledger entry
 * charged to the expense category. States: draft, submitted, approved, paid, rejected, cancelled, voided (a paid voucher undone with a reversal).
 */
class PettyCashService
{
    public const LABELS = ['draft' => 'Draft', 'submitted' => 'Waiting for approval', 'approved' => 'Approved', 'paid' => 'Paid out', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled', 'voided' => 'Voided'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    public function canSee(User $u, PettyVoucher $v): bool
    {
        return $v->requested_by === $u->id || ($u->allows('finance.view') && ($v->site_id === null || $u->canSeeSite($v->site_id)));
    }

    /** Cash locations a voucher can be paid from (never a bank account). */
    public static function cashLocations(User $u)
    {
        return FinancialAccount::whereIn('kind', FinanceService::CASH_KINDS)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn ($a) => $a->site_id === null || $u->canSeeSite($a->site_id))->values();
    }

    public function save(User $by, ?PettyVoucher $v, array $in): PettyVoucher
    {
        $this->need($by, 'expenses.claim');
        if ($v && ! in_array($v->status, ['draft', 'rejected'], true)) {
            throw new ApiError('Only a draft or rejected voucher can be edited.', 'BAD_STATE', 409);
        }
        if ($v && $v->requested_by !== $by->id && ! $by->allows('finance.manage')) {
            throw new ApiError('That is not your voucher.', 'FORBIDDEN', 403);
        }
        $acct = FinancialAccount::find((int) ($in['financial_account_id'] ?? 0));
        if (! $acct || ! $acct->is_active || ! in_array($acct->kind, FinanceService::CASH_KINDS, true) || ($acct->site_id && ! $by->canSeeSite($acct->site_id))) {
            $this->fail('financial_account_id', 'Choose the cash location the money comes from.');
        }
        $cat = ExpenseCategory::find((int) ($in['expense_category_id'] ?? 0));
        if (! $cat || ! $cat->is_active) {
            $this->fail('expense_category_id', 'Choose a category.');
        }
        $payee = trim((string) ($in['payee'] ?? ''));
        $desc = trim((string) ($in['description'] ?? ''));
        if ($payee === '' || mb_strlen($payee) > 120) {
            $this->fail('payee', 'Say who is being paid.');
        }
        if ($desc === '' || mb_strlen($desc) > 255) {
            $this->fail('description', 'Say what the money is for.');
        }
        $date = (string) ($in['voucher_date'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $date > now()->toDateString()) {
            $this->fail('voucher_date', 'Use the date like 2026-12-31 (not in the future).');
        }
        if (! is_numeric($in['amount'] ?? null) || (float) $in['amount'] <= 0 || (float) $in['amount'] > 1000000000) {
            $this->fail('amount', 'Enter the amount above zero.');
        }
        $amount = (int) round((float) $in['amount'] * 100);
        $taxIn = ($in['tax'] ?? '') === '' ? 0 : $in['tax'];
        if (! is_numeric($taxIn) || (float) $taxIn < 0 || (int) round((float) $taxIn * 100) > $amount) {
            $this->fail('tax', 'Tax must be zero or more and no more than the total.');
        }
        $siteId = $acct->site_id;
        if (! $siteId) {
            $siteId = (int) ($in['site_id'] ?? 0);
            if (! Site::find($siteId) || ! $by->canSeeSite($siteId)) {
                $this->fail('site_id', 'Choose the site this cost belongs to.');
            }
        }
        $data = ['financial_account_id' => $acct->id, 'site_id' => $siteId, 'payee' => $payee, 'expense_category_id' => $cat->id, 'description' => $desc, 'voucher_date' => $date, 'amount_cents' => $amount,
            'tax_cents' => (int) round((float) $taxIn * 100), 'currency' => $acct->currency, 'receipt_ref' => trim((string) ($in['receipt_ref'] ?? '')) ?: null];

        return DB::transaction(function () use ($by, $v, $data) {
            if ($v) {
                $v->update($data + ['status' => 'draft', 'status_reason' => null]);
            } else {
                $v = PettyVoucher::create($data + ['status' => 'draft', 'requested_by' => $by->id]);
                $v->update(['number' => 'PV-'.str_pad((string) $v->id, 6, '0', STR_PAD_LEFT)]);
            }
            Audit::record($v->wasRecentlyCreated ? 'voucher.create' : 'voucher.update', 'petty_voucher', $v->id, null, ['number' => $v->number, 'amount_cents' => $v->amount_cents], null, $v->site_id, $by->id);

            return $v;
        });
    }

    /** @var array<string, array{0: list<string>, 1: string}> action => [from states, to state] */
    public const MOVES = ['submit' => [['draft'], 'submitted'], 'approve' => [['submitted'], 'approved'], 'reject' => [['submitted', 'approved'], 'rejected'], 'pay' => [['approved'], 'paid'],
        'cancel' => [['draft', 'submitted', 'approved', 'rejected'], 'cancelled'], 'void' => [['paid'], 'voided']];

    public function act(User $by, PettyVoucher $v, string $action, ?string $reason = null): PettyVoucher
    {
        [$from, $to] = self::MOVES[$action] ?? throw new ApiError('Unknown action.', 'BAD_ACTION', 404);
        $reason = trim((string) $reason);
        if (in_array($action, ['reject', 'void'], true) && mb_strlen($reason) < 3) {
            $this->fail('reason', 'Say why.');
        }

        return DB::transaction(function () use ($by, $v, $action, $from, $to, $reason) {
            $v = PettyVoucher::lockForUpdate()->findOrFail($v->id);
            if (! in_array($v->status, $from, true)) {
                throw new ApiError("A {$v->status} voucher cannot be moved that way.", 'BAD_STATE', 409);
            }
            $mine = $v->requested_by === $by->id;
            match ($action) {
                'submit' => $mine || $by->allows('finance.manage') ?: throw new ApiError('That is not your voucher.', 'FORBIDDEN', 403),
                'cancel' => $mine || $by->allows('finance.manage') ?: throw new ApiError('That is not your voucher.', 'FORBIDDEN', 403),
                'approve', 'reject' => $this->approver($by, $v),
                'pay' => $this->need($by, 'finance.manage'),
                'void' => $this->need($by, 'finance.approve'),
            };
            $before = ['status' => $v->status];
            $fin = app(FinanceService::class);
            if ($action === 'pay') {
                $acct = $fin->lockAccountFor($by, $v->financial_account_id);
                $fin->postEntry($acct, -$v->amount_cents, 'voucher', $by, ['ref_type' => 'petty_voucher', 'ref_id' => $v->id, 'reference' => $v->number, 'reason' => 'Voucher '.$v->number.' to '.$v->payee]);
                $v->forceFill(['paid_by' => $by->id, 'paid_at' => now()]);
            } elseif ($action === 'void') {
                $acct = $fin->lockAccountFor($by, $v->financial_account_id);
                $paid = AccountEntry::where('ref_type', 'petty_voucher')->where('ref_id', $v->id)->where('type', 'voucher')->firstOrFail();
                $fin->postEntry($acct, -$paid->amount_cents, 'reversal', $by, ['reverses_id' => $paid->id, 'ref_type' => 'petty_voucher', 'ref_id' => $v->id, 'reason' => mb_substr($reason, 0, 255)]);
            }
            if ($action === 'approve') {
                $v->forceFill(['approved_by' => $by->id, 'approved_at' => now()]);
            }
            $v->forceFill(['status' => $to, 'status_reason' => $reason ?: null])->save();
            Audit::record("voucher.$action", 'petty_voucher', $v->id, $before, ['status' => $to, 'amount_cents' => $v->amount_cents], $reason ?: null, $v->site_id, $by->id);

            return $v;
        });
    }

    /** The person who asked cannot approve their own voucher. */
    private function approver(User $by, PettyVoucher $v): bool
    {
        $this->need($by, 'finance.approve');
        if ($v->requested_by === $by->id) {
            throw new ApiError('Someone else must approve your voucher.', 'SELF_APPROVAL', 403);
        }

        return true;
    }

    /** Bring a cash location back to its float with a transfer from another account (usually the bank: the withdrawal that funds the box). */
    public function topUp(User $by, int $accountId, int $fromId, mixed $amount = null): array
    {
        $a = FinancialAccount::findOrFail($accountId);
        if (! in_array($a->kind, FinanceService::CASH_KINDS, true)) {
            $this->fail('account', 'Only a cash location can be topped up.');
        }
        $short = max(0, $a->float_cents - $a->balanceCents());
        $c = ($amount === null || $amount === '') ? $short : (int) round((float) $amount * 100);
        if ($c <= 0) {
            $this->fail('amount', $short === 0 ? 'The float is already full. Enter an amount to add more.' : 'Enter the amount.');
        }

        return app(FinanceService::class)->transfer($by, $fromId, $accountId, $c / 100, null, 'Top-up of '.$a->name);
    }

    /** What a cash location holds against what it should hold. */
    public function position(FinancialAccount $a): array
    {
        $bal = $a->balanceCents();
        $approved = (int) PettyVoucher::where('financial_account_id', $a->id)->where('status', 'approved')->sum('amount_cents');
        $paid30 = (int) PettyVoucher::where('financial_account_id', $a->id)->where('status', 'paid')->where('paid_at', '>=', now()->subDays(30))->sum('amount_cents');

        return ['balance' => $bal, 'float' => $a->float_cents, 'shortfall' => max(0, $a->float_cents - $bal), 'approved_unpaid' => $approved, 'paid_30d' => $paid30];
    }
}
