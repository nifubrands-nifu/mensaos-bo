<?php

namespace App\Services;

use App\Models\AuthorizationLimit;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/**
 * Financial authorisation limits: the largest amount a person (or everyone in a role) may post, approve or release. A limit on the person beats a limit on
 * their role; where none is set there is no limit, so nothing changes until limits are entered. Money is in cents.
 */
class AuthorityService
{
    public const ACTIONS = ['journal.post' => 'Post a manual journal', 'journal.approve' => 'Approve a manual journal', 'invoice.approve' => 'Approve a supplier invoice', 'payment.approve' => 'Approve or release a supplier payment batch', 'credit.approve' => 'Approve a customer invoice past the credit limit', 'credit.limit' => 'Approve a customer credit limit increase (the limit is the new limit)'];

    /** The limit that applies to this person for the action, or null when there is none. */
    public function limitFor(User $u, string $action): ?int
    {
        $own = AuthorizationLimit::where('action', $action)->where('subject_type', 'user')->where('subject_key', (string) $u->id)->value('max_cents');
        if ($own !== null) {
            return (int) $own;
        }
        $role = AuthorizationLimit::where('action', $action)->where('subject_type', 'role')->where('subject_key', $u->role)->value('max_cents');

        return $role === null ? null : (int) $role;
    }

    /** @var array<int, array{0:int,1:array}> */
    private static array $refused = [];

    /** Write the refusals kept by check(); called after a rollback. */
    public static function flushRefused(): void
    {
        $all = self::$refused;
        self::$refused = [];
        foreach ($all as [$uid, $after]) {
            Audit::record('authority.refused', 'user', $uid, null, $after);
        }
    }

    public function check(User $u, string $action, int $cents): void
    {
        $max = $this->limitFor($u, $action);
        if ($max !== null && $cents > $max) {
            // The refusal usually unwinds the transaction it happened in, which would take the audit row with it: keep it and write it once that has rolled back.
            self::$refused[] = [$u->id, ['action' => $action, 'amount_cents' => $cents, 'limit_cents' => $max]];
            if (\Illuminate\Support\Facades\DB::transactionLevel() === 0) {
                self::flushRefused();
            }
            throw new ApiError('That is above your limit to '.strtolower(self::ACTIONS[$action] ?? $action).' ('.number_format($max / 100, 2).'). Ask someone with a higher limit.', 'OVER_LIMIT', 403);
        }
    }

    public function save(User $by, string $action, string $type, string $key, mixed $amount): AuthorizationLimit
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $err = [];
        if (! isset(self::ACTIONS[$action])) {
            $err['action'] = 'Choose what the limit is for.';
        }
        if ($type === 'role' && ! array_key_exists($key, config('backoffice.roles')) && ! \App\Models\Designation::where('code', $key)->exists()) {
            $err['subject'] = 'Choose a role.';
        } elseif ($type === 'user' && ! User::whereKey((int) $key)->exists()) {
            $err['subject'] = 'Choose a person.';
        } elseif (! in_array($type, ['role', 'user'], true)) {
            $err['subject'] = 'Choose a role or a person.';
        }
        $s = trim(str_replace(',', '', (string) $amount));
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $s)) {
            $err['amount'] = 'Enter the limit as an amount like 50000.';
        }
        if ($err) {
            throw ValidationException::withMessages($err);
        }
        $l = AuthorizationLimit::updateOrCreate(['action' => $action, 'subject_type' => $type, 'subject_key' => (string) $key], ['max_cents' => (int) round((float) $s * 100), 'created_by' => $by->id]);
        Audit::record('authority.set', 'authorization_limit', $l->id, null, ['action' => $action, 'type' => $type, 'key' => $key, 'max_cents' => $l->max_cents]);

        return $l;
    }

    public function remove(User $by, AuthorizationLimit $l): void
    {
        if (! $by->allows('accounting.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        Audit::record('authority.remove', 'authorization_limit', $l->id, ['action' => $l->action, 'type' => $l->subject_type, 'key' => $l->subject_key, 'max_cents' => $l->max_cents], null);
        $l->delete();
    }
}
