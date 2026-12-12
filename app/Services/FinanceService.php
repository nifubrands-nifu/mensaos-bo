<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\FinancialAccount;
use App\Models\PaymentBatch;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Operational bookkeeping: cash, bank and petty-cash accounts with an append-only entry list (balance = sum; mistakes are reversed, not edited),
 * transfers between accounts, and supplier payment batches (draft → approved → paid) that settle approved supplier invoices. This is not a
 * general ledger: there is no chart of accounts or period close. An account never goes below zero here.
 */
class FinanceService
{
    public const KINDS = ['cash' => 'Cash', 'bank' => 'Bank', 'petty' => 'Petty cash', 'safe' => 'Safe / cash office', 'till' => 'Till float', 'mobile' => 'Mobile money wallet'];

    /** Locations that hold physical or wallet money, as opposed to a bank account: petty cash vouchers are paid out of these. */
    public const CASH_KINDS = ['cash', 'petty', 'safe', 'till', 'mobile'];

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

    /** Head-office accounts (no site) belong to users who see every site. */
    public function canSee(User $u, FinancialAccount $a): bool
    {
        return $a->site_id ? $u->canSeeSite($a->site_id) : $u->siteIds() === null;
    }

    private function mine(User $u, FinancialAccount $a): void
    {
        if (! $this->canSee($u, $a)) {
            throw new ApiError('That account is not available to you.', 'FORBIDDEN', 403);
        }
    }

    private function cents(mixed $v, string $field): int
    {
        if (! is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000000) {
            $this->fail($field, 'Enter an amount above zero.');
        }

        return (int) round((float) $v * 100);
    }

    public function saveAccount(User $by, ?FinancialAccount $a, array $in): FinancialAccount
    {
        $this->need($by, 'finance.manage');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail('name', 'Enter the account name.');
        }
        if (! isset(self::KINDS[$in['kind'] ?? ''])) {
            $this->fail('kind', 'Choose what kind of cash location or bank account this is.');
        }
        $cur = strtoupper(trim((string) ($in['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $this->fail('currency', 'Use a 3-letter currency code like KES.');
        }
        $siteId = ($in['site_id'] ?? '') !== '' ? (int) $in['site_id'] : null;
        if ($siteId && (! Site::find($siteId) || ! $by->canSeeSite($siteId))) {
            $this->fail('site_id', 'Choose a site you can manage.');
        }
        if (! $siteId && $by->siteIds() !== null) {
            $this->fail('site_id', 'Choose a site; only users with every site can create head-office accounts.');
        }
        if (FinancialAccount::where('name', $name)->when($a, fn ($q) => $q->where('id', '!=', $a->id))->exists()) {
            $this->fail('name', 'An account with that name already exists.');
        }
        $opening = in_array(trim((string) ($in['opening'] ?? '')), ['', '0', '0.00'], true) ? 0 : $this->cents($in['opening'], 'opening');
        if ($a && $a->currency !== $cur && AccountEntry::where('financial_account_id', $a->id)->exists()) {
            $this->fail('currency', 'The currency cannot change once the account has entries.');
        }
        $float = in_array(trim((string) ($in['float'] ?? '')), ['', '0', '0.00'], true) ? 0 : $this->cents($in['float'], 'float');
        $custodian = ($in['custodian_id'] ?? '') === '' ? null : (int) $in['custodian_id'];
        if ($custodian && ! User::whereKey($custodian)->exists()) {
            $this->fail('custodian_id', 'Choose the person who holds this cash.');
        }
        $data = ['name' => $name, 'kind' => $in['kind'], 'currency' => $cur, 'site_id' => $siteId, 'float_cents' => $float, 'custodian_id' => $custodian, 'notes' => trim((string) ($in['notes'] ?? '')) ? mb_substr(trim((string) $in['notes']), 0, 255) : null, 'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];

        return DB::transaction(function () use ($by, $a, $data, $opening) {
            $before = $a?->only(array_keys($data));
            if ($a) {
                $this->mine($by, $a);
                $a->update($data);
            } else {
                $a = FinancialAccount::create($data);
                if ($opening > 0) {
                    AccountEntry::create(['financial_account_id' => $a->id, 'amount_cents' => $opening, 'type' => 'opening', 'reason' => 'Opening balance', 'user_id' => $by->id]);
                }
            }
            Audit::record($before ? 'account.update' : 'account.create', 'financial_account', $a->id, $before, $data + ['opening_cents' => $before ? null : $opening], null, $a->site_id);

            return $a;
        });
    }

    private function lock(int $id): FinancialAccount
    {
        return FinancialAccount::lockForUpdate()->findOrFail($id);
    }

    private function post(FinancialAccount $a, int $cents, string $type, ?User $by, array $x = []): AccountEntry
    {
        if ($cents < 0 && $a->balanceCents() + $cents < 0) {
            throw new ApiError('"'.$a->name.'" has '.number_format($a->balanceCents() / 100, 2).' and cannot go below zero.', 'BELOW_ZERO', 422);
        }

        return AccountEntry::create(['financial_account_id' => $a->id, 'amount_cents' => $cents, 'type' => $type, 'user_id' => $by?->id] + $x);
    }

    /** For other services (expenses): lock an account and post an entry inside the caller's transaction, with the same visibility and no-overdraft rules. */
    public function lockAccountFor(User $by, int $accountId): FinancialAccount
    {
        $a = $this->lock($accountId);
        $this->mine($by, $a);
        if (! $a->is_active) {
            throw new ApiError('That account is switched off.', 'BAD_STATE', 409);
        }

        return $a;
    }

    /** The same lock for the system (no user, so no visibility rule): an online payment lands in the account the manager chose. */
    public function lockForSystem(int $accountId): FinancialAccount
    {
        $a = $this->lock($accountId);
        if (! $a->is_active) {
            throw new ApiError('That account is switched off.', 'BAD_STATE', 409);
        }

        return $a;
    }

    /** $by is null when the system posts it (an online payment confirmed by a callback, with no person signed in). */
    public function postEntry(FinancialAccount $a, int $cents, string $type, ?User $by, array $extra = []): AccountEntry
    {
        return $this->post($a, $cents, $type, $by, $extra);
    }

    /** A deposit or withdrawal. Withdrawals need a reason. */
    public function record(User $by, int $accountId, string $type, mixed $amount, ?string $reference, ?string $reason): AccountEntry
    {
        $this->need($by, 'finance.manage');
        if (! in_array($type, ['deposit', 'withdrawal'], true)) {
            $this->fail('type', 'Choose deposit or withdrawal.');
        }
        $c = $this->cents($amount, 'amount');
        if ($type === 'withdrawal' && trim((string) $reason) === '') {
            $this->fail('reason', 'Give a reason for the withdrawal.');
        }

        return DB::transaction(function () use ($by, $accountId, $type, $c, $reference, $reason) {
            $a = $this->lock($accountId);
            $this->mine($by, $a);
            if (! $a->is_active) {
                throw new ApiError('That account is switched off.', 'BAD_STATE', 409);
            }
            $e = $this->post($a, $type === 'deposit' ? $c : -$c, $type, $by, ['reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'reason' => $reason ? mb_substr(trim($reason), 0, 255) : null]);
            Audit::record("account.$type", 'financial_account', $a->id, null, ['amount_cents' => $c, 'entry' => $e->id], $reason, $a->site_id);

            return $e;
        });
    }

    /** Money moved between two accounts of the same currency, as two linked entries in one step. */
    public function transfer(User $by, int $fromId, int $toId, mixed $amount, ?string $reference, ?string $reason): array
    {
        $this->need($by, 'finance.manage');
        $c = $this->cents($amount, 'amount');
        if ($fromId === $toId) {
            $this->fail('to', 'Choose two different accounts.');
        }

        return DB::transaction(function () use ($by, $fromId, $toId, $c, $reference, $reason) {
            [$first, $second] = $fromId < $toId ? [$fromId, $toId] : [$toId, $fromId];   // lock in a fixed order
            $accts = [$first => $this->lock($first), $second => $this->lock($second)];
            [$from, $to] = [$accts[$fromId], $accts[$toId]];
            $this->mine($by, $from);
            $this->mine($by, $to);
            if (! $from->is_active || ! $to->is_active) {
                throw new ApiError('Both accounts must be active.', 'BAD_STATE', 409);
            }
            if ($from->currency !== $to->currency) {
                $this->fail('to', 'Transfers need two accounts in the same currency.');
            }
            $x = ['reference' => $reference ? mb_substr(trim($reference), 0, 80) : null, 'reason' => $reason ? mb_substr(trim($reason), 0, 255) : null, 'ref_type' => 'transfer'];
            $out = $this->post($from, -$c, 'transfer_out', $by, $x);
            $in = $this->post($to, $c, 'transfer_in', $by, $x + ['ref_id' => $out->id]);
            $out->update(['ref_id' => $in->id]);
            Audit::record('account.transfer', 'financial_account', $from->id, null, ['to' => $to->id, 'amount_cents' => $c], $reason, $from->site_id);

            return [$out, $in];
        });
    }

    /** Undo a deposit or withdrawal with an opposite entry (once). Transfers and supplier payments are undone where they were made. */
    public function reverse(User $by, int $entryId, string $reason): AccountEntry
    {
        $this->need($by, 'finance.approve');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }
        try {
            return DB::transaction(function () use ($by, $entryId, $reason) {
                $e = AccountEntry::findOrFail($entryId);
                $a = $this->lock($e->financial_account_id);
                $this->mine($by, $a);
                if (! in_array($e->type, ['deposit', 'withdrawal', 'shift_deposit', 'safe_payment'], true)) {
                    throw new ApiError('Only deposits, withdrawals, shift cash placements and safe payments can be reversed here.', 'BAD_STATE', 409);
                }
                if (AccountEntry::where('reverses_id', $e->id)->exists()) {
                    throw new ApiError('That entry was already reversed.', 'BAD_STATE', 409);
                }
                $r = $this->post($a, -$e->amount_cents, 'reversal', $by, ['reverses_id' => $e->id, 'reason' => mb_substr(trim($reason), 0, 255), 'ref_type' => 'account_entry', 'ref_id' => $e->id]);
                $e->type === 'shift_deposit' && \App\Models\ShiftCashPlacement::where('account_entry_id', $e->id)->update(['reversed_at' => now()]);
                Audit::record('account.reverse', 'financial_account', $a->id, ['entry' => $e->id, 'amount_cents' => $e->amount_cents], ['reversal' => $r->id], $reason, $a->site_id);

                return $r;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('That entry was already reversed.', 'BAD_STATE', 409);
        }
    }

    // ---- supplier payment batches ------------------------------------------------------------------------------------------------

    /** @param list<int|string> $invoiceIds */
    public function createBatch(User $by, int $accountId, array $invoiceIds): PaymentBatch
    {
        $this->need($by, 'finance.manage');
        $ids = array_values(array_unique(array_map('intval', $invoiceIds)));
        if (! $ids) {
            $this->fail('invoices', 'Choose at least one invoice.');
        }

        return DB::transaction(function () use ($by, $accountId, $ids) {
            $a = $this->lock($accountId);
            $this->mine($by, $a);
            if (! $a->is_active) {
                throw new ApiError('That account is switched off.', 'BAD_STATE', 409);
            }
            $inv = SupplierInvoice::whereIn('id', $ids)->lockForUpdate()->get();
            if ($inv->count() !== count($ids)) {
                $this->fail('invoices', 'An invoice was not found.');
            }
            $currencies = Site::whereIn('id', $inv->pluck('site_id'))->pluck('currency', 'id');
            foreach ($inv as $i) {
                if (! $by->canSeeSite($i->site_id)) {
                    throw new ApiError('An invoice is at a site you cannot manage.', 'FORBIDDEN', 403);
                }
                if ($i->status !== 'approved' || $i->payment_batch_id) {
                    throw new ApiError("Invoice {$i->invoice_no} is not approved and unpaid, or is already in a payment batch.", 'BAD_STATE', 409);
                }
                if (strtoupper((string) $currencies[$i->site_id]) !== $a->currency) {
                    throw new ApiError("Invoice {$i->invoice_no} is in {$currencies[$i->site_id]}, but the account is in {$a->currency}.", 'CURRENCY_MISMATCH', 422);
                }
            }
            $b = PaymentBatch::create(['financial_account_id' => $a->id, 'status' => 'draft', 'total_cents' => (int) $inv->sum('stated_total_cents'), 'created_by' => $by->id]);
            $b->update(['number' => 'PAY-'.str_pad((string) $b->id, 5, '0', STR_PAD_LEFT)]);
            foreach ($inv as $i) {
                $b->lines()->create(['supplier_invoice_id' => $i->id, 'amount_cents' => $i->stated_total_cents]);
                $i->update(['payment_batch_id' => $b->id]);
            }
            Audit::record('payment.create', 'payment_batch', $b->id, null, ['number' => $b->number, 'invoices' => count($ids), 'total_cents' => $b->total_cents], null, $a->site_id);

            return $b;
        });
    }

    /** approve (draft → approved) | pay (approved → paid, reference needed, posts the withdrawal) | cancel (draft/approved, reason) | void (paid, reason: reverses the payment) */
    public function batchAction(User $by, PaymentBatch $b, string $action, ?string $reason = null, ?string $reference = null): PaymentBatch
    {
        $map = ['approve' => [['draft'], 'finance.approve'], 'pay' => [['approved'], 'finance.approve'], 'cancel' => [['draft', 'approved'], 'finance.manage'], 'void' => [['paid'], 'finance.approve']];
        [$from, $perm] = $map[$action] ?? throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        $this->need($by, $perm);
        $reason = trim((string) $reason);
        $reference = trim((string) $reference);
        if (in_array($action, ['cancel', 'void'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }
        if ($action === 'pay' && ($reference === '' || mb_strlen($reference) > 80)) {
            $this->fail('reference', 'Enter the payment reference (transfer, cheque or receipt number).');
        }

        return DB::transaction(function () use ($by, $b, $action, $from, $reason, $reference) {
            $b = PaymentBatch::lockForUpdate()->findOrFail($b->id);
            $a = $this->lock($b->financial_account_id);
            $this->mine($by, $a);
            if (! in_array($b->status, $from, true)) {
                throw new ApiError("A {$b->status} payment batch cannot be {$action}d.", 'BAD_STATE', 409);
            }
            if (in_array($action, ['approve', 'pay'], true)) {
                app(AuthorityService::class)->check($by, 'payment.approve', (int) $b->total_cents);
            }
            $invoiceIds = $b->lines()->pluck('supplier_invoice_id');
            $before = ['status' => $b->status];
            switch ($action) {
                case 'approve':
                    if (Setting::needsSecond($by) && (int) $b->created_by === $by->id) {
                        throw new ApiError('The person who prepared the batch cannot approve it.', 'SELF_APPROVAL', 403);
                    }
                    $b->update(['status' => 'approved', 'approved_by' => $by->id]);
                    break;
                case 'pay':
                    $this->post($a, -$b->total_cents, 'supplier_payment', $by, ['ref_type' => 'payment_batch', 'ref_id' => $b->id, 'reference' => $reference, 'reason' => 'Payment '.$b->number]);
                    SupplierInvoice::whereIn('id', $invoiceIds)->update(['status' => 'paid']);
                    $b->update(['status' => 'paid', 'payment_reference' => $reference, 'paid_by' => $by->id, 'paid_at' => now()]);
                    break;
                case 'cancel':
                    SupplierInvoice::whereIn('id', $invoiceIds)->update(['payment_batch_id' => null]);
                    $b->update(['status' => 'cancelled', 'status_reason' => $reason]);
                    break;
                case 'void':
                    $paid = AccountEntry::where('ref_type', 'payment_batch')->where('ref_id', $b->id)->where('type', 'supplier_payment')->firstOrFail();
                    $this->post($a, -$paid->amount_cents, 'reversal', $by, ['reverses_id' => $paid->id, 'ref_type' => 'payment_batch', 'ref_id' => $b->id, 'reason' => mb_substr($reason, 0, 255)]);
                    SupplierInvoice::whereIn('id', $invoiceIds)->update(['status' => 'approved', 'payment_batch_id' => null]);
                    $b->update(['status' => 'voided', 'status_reason' => $reason]);
                    break;
            }
            Audit::record("payment.$action", 'payment_batch', $b->id, $before, ['status' => $b->status, 'total_cents' => $b->total_cents], $reason ?: null, $a->site_id);

            return $b;
        });
    }

    /** What is owed to each supplier (approved, unpaid), how much of it is overdue, and what has been paid. @return list<array<string, mixed>> */
    public function supplierBalances(User $u): array
    {
        $ids = $u->siteIds();
        $rows = SupplierInvoice::with('supplier')->whereIn('status', ['approved', 'paid'])->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->get()->groupBy('supplier_id');
        $today = now()->toDateString();

        return $rows->map(function ($g) use ($today) {
            $open = $g->where('status', 'approved');

            return ['supplier' => $g->first()->supplier->name, 'owed_cents' => (int) $open->sum('stated_total_cents'), 'overdue_cents' => (int) $open->filter(fn ($i) => $i->due_date->toDateString() < $today)->sum('stated_total_cents'),
                'paid_cents' => (int) $g->where('status', 'paid')->sum('stated_total_cents'), 'open_invoices' => $open->count()];
        })->sortByDesc('owed_cents')->values()->all();
    }
}
