<?php

namespace App\Services;

use App\Models\CorporateAccount;
use App\Models\CreditLimitRequest;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Raising a customer's credit limit is a request that someone other than the requester approves (within their authorisation limit). Lowering it is immediate.
 * An increase can be temporary: it falls back to the old limit after its end date.
 */
class CreditLimitService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('accounts.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    public function pendingFor(CorporateAccount $a): ?CreditLimitRequest
    {
        return CreditLimitRequest::where('corporate_account_id', $a->id)->where('status', 'pending')->first();
    }

    /** Called inside CorporateAccountService::save when the limit goes up. */
    public function request(User $by, CorporateAccount $a, int $requested, ?int $offline, string $reason, mixed $validUntil = null): CreditLimitRequest
    {
        $this->need($by);
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Give the reason for the higher limit.');
        }
        if ($requested <= (int) $a->credit_limit_cents) {
            throw new ApiError('That is not an increase.', 'BAD_STATE', 409);
        }
        if ($this->pendingFor($a)) {
            throw new ApiError('This account already has an increase waiting for approval. Withdraw it or have it decided first.', 'BAD_STATE', 409);
        }
        $until = null;
        if ($validUntil !== null && trim((string) $validUntil) !== '') {
            $until = AccountingService::parseDate($validUntil, 'valid_until');
            if ($until <= now()->toDateString()) {
                $this->fail('valid_until', 'A temporary increase must end after today.');
            }
        }
        $r = CreditLimitRequest::create(['corporate_account_id' => $a->id, 'current_cents' => (int) $a->credit_limit_cents, 'requested_cents' => $requested, 'requested_offline_cents' => $offline, 'valid_until' => $until,
            'reason' => mb_substr($reason, 0, 255), 'requested_by' => $by->id]);
        Audit::record('credit_limit.request', 'corporate_account', $a->id, ['limit' => (int) $a->credit_limit_cents], ['limit' => $requested, 'until' => $until], $reason);

        return $r;
    }

    public function decide(User $by, CreditLimitRequest $req, bool $approve, ?string $note): CreditLimitRequest
    {
        $this->need($by);
        $note = trim((string) $note);

        return DB::transaction(function () use ($by, $req, $approve, $note) {
            $req = CreditLimitRequest::lockForUpdate()->findOrFail($req->id);
            if ($req->status !== 'pending') {
                throw new ApiError('Only a request that is waiting can be decided.', 'BAD_STATE', 409);
            }
            if ((int) $req->requested_by === $by->id) {
                throw new ApiError('A credit limit increase is approved by someone other than the person who asked for it.', 'BAD_STATE', 409);
            }
            if (! $approve) {
                $note !== '' || $this->fail('note', 'Say why it is refused.');
                $req->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => mb_substr($note, 0, 255)]);
                Audit::record('credit_limit.reject', 'corporate_account', $req->corporate_account_id, null, ['requested' => (int) $req->requested_cents], $note);

                return $req;
            }
            app(AuthorityService::class)->check($by, 'credit.limit', (int) $req->requested_cents);
            $a = CorporateAccount::lockForUpdate()->findOrFail($req->corporate_account_id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed account cannot be changed.', 'BAD_STATE', 409);
            }
            $before = (int) $a->credit_limit_cents;
            $data = ['credit_limit_cents' => (int) $req->requested_cents];
            if ($req->requested_offline_cents !== null) {
                $data['offline_limit_cents'] = min((int) $req->requested_offline_cents, (int) $req->requested_cents);
            }
            $a->update($data);
            $req->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note !== '' ? mb_substr($note, 0, 255) : null, 'reverts_to_cents' => $req->valid_until ? $before : null]);
            Audit::record('credit_limit.approve', 'corporate_account', $a->id, ['limit' => $before], ['limit' => (int) $req->requested_cents, 'until' => $req->valid_until?->toDateString()], $note ?: null);

            return $req;
        });
    }

    public function withdraw(User $by, CreditLimitRequest $req): CreditLimitRequest
    {
        if ((int) $req->requested_by !== $by->id) {
            throw new ApiError('Only the person who asked can withdraw it.', 'FORBIDDEN', 403);
        }
        if ($req->status !== 'pending') {
            throw new ApiError('Only a request that is waiting can be withdrawn.', 'BAD_STATE', 409);
        }
        $req->update(['status' => 'withdrawn', 'decided_by' => $by->id, 'decided_at' => now()]);
        Audit::record('credit_limit.withdraw', 'corporate_account', $req->corporate_account_id, null, null, null);

        return $req;
    }

    /** Put temporary increases back. An account whose limit has been changed since is left alone. @return int limits restored */
    public function expire(): int
    {
        $n = 0;
        foreach (CreditLimitRequest::where('status', 'approved')->whereNotNull('valid_until')->whereNull('reverted_at')->whereDate('valid_until', '<', now()->toDateString())->get() as $r) {
            DB::transaction(function () use ($r, &$n) {
                $a = CorporateAccount::lockForUpdate()->find($r->corporate_account_id);
                if ($a && $a->status !== 'closed' && (int) $a->credit_limit_cents === (int) $r->requested_cents && $r->reverts_to_cents !== null) {
                    $a->update(['credit_limit_cents' => (int) $r->reverts_to_cents, 'offline_limit_cents' => min((int) $a->offline_limit_cents, (int) $r->reverts_to_cents)]);
                    Audit::record('credit_limit.expire', 'corporate_account', $a->id, ['limit' => (int) $r->requested_cents], ['limit' => (int) $r->reverts_to_cents], 'Temporary increase ended '.$r->valid_until->toDateString());
                    $n++;
                }
                $r->update(['reverted_at' => now()]);
            });
        }

        return $n;
    }
}
