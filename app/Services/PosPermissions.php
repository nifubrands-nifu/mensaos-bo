<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\PosRoleTemplate;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Till permissions as a matrix (modelled on the Syrve permissions grid):
 *
 *  - A ROLE (POS role template) holds each permission as Permitted, Forbidden or Default. Default means forbidden: whatever is not allowed is
 *    forbidden. Forbidden is kept separately so that copying one role's rights onto another can tell "never set" from "deliberately refused".
 *  - A PERSON (employee or Back Office user) follows their role, and may carry their own Permitted or Forbidden on top. Personal settings win.
 *  - The Owner role holds every permission, always, and a Back Office user whose role is Owner holds every till permission whatever template
 *    they were given. New permissions added to the catalogue reach the Owner and the System Admin by themselves.
 *  - Copy permissions / Insert permissions: inserting one role's rights onto another is previewed first. Where the target already says the
 *    opposite (Forbidden against Permitted) the caller decides per permission; Default never conflicts and always takes the coloured value.
 */
class PosPermissions
{
    public const OWNER_CODE = 'owner';

    public const ALLOW = 'allow';

    public const DENY = 'deny';

    public const DEFAULT = 'default';

    /** Who may change till rights: Access control managers (Owner included) and HR approvers. */
    public static function canManage(User $u): bool
    {
        return $u->allows('access.manage') || $u->allows('hr.approve');
    }

    /** @return array<string, string> code => label (the catalogue the tills are told about) */
    public static function catalog(): array
    {
        return (array) config('backoffice.pos_permissions', []);
    }

    /** @return list<string> */
    public static function allCodes(): array
    {
        return array_keys(self::catalog());
    }

    /** Screen group of a permission, from its code. */
    /** Operations that can lose money or hide a mistake: void, cancel, split, move, merge, reprint. They sit together so they are easy to find and review. */
    public const SENSITIVE = ['TILL_SUMMARY_VIEW', 'X_REPORT_PRINT', 'ORDER_VOID', 'F_DP', 'F_CCB', 'F_DCO', 'F_STRN', 'F_REP', 'PAYMENT_CANCEL', 'ORDER_CLOSE_UNPAID', 'REFUND', 'ORDER_SPLIT', 'F_COW', 'F_CMP', 'F_OMO', 'ORDER_MERGE', 'BILL_REPRINT', 'F_ID', 'CASH_NO_SALE'];

    public const SENSITIVE_GROUP = 'Sensitive operations (void, cancel, split, move, merge, reprint)';

    public static function group(string $code): string
    {
        return match (true) {
            in_array($code, self::SENSITIVE, true) => self::SENSITIVE_GROUP,
            str_starts_with($code, 'F_') => 'Orders',
            str_starts_with($code, 'ORDER_'), str_starts_with($code, 'PAYMENT_') => 'Orders and payments',
            str_starts_with($code, 'CASH_'), $code === 'SHIFT_CARRY_ORDERS' => 'Till and cash',
            str_starts_with($code, 'KITCHEN_'), str_starts_with($code, 'KDS_'), str_starts_with($code, 'SHELF_') => 'Kitchen',
            str_starts_with($code, 'DELIVERY_') => 'Delivery',
            str_starts_with($code, 'ATTENDANCE_') => 'Attendance',
            str_starts_with($code, 'HOUSE_'), str_starts_with($code, 'CREDIT_'), str_starts_with($code, 'GUEST_'), str_starts_with($code, 'RESERVATION_'), $code === 'CLOSED_ORDER_CUSTOMER_VIEW' => 'Guests, accounts and bookings',
            default => 'Set-up and reports',
        };
    }

    /** @return array<string, list<string>> group => codes, in catalogue order */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::allCodes() as $c) {
            $out[self::group($c)][] = $c;
        }
        ksort($out);
        if (isset($out[self::SENSITIVE_GROUP])) {   // first, in the order above, so the risky ones are at the top
            $s = array_values(array_intersect(self::SENSITIVE, $out[self::SENSITIVE_GROUP]));
            $out = [self::SENSITIVE_GROUP => $s] + $out;
        }

        return $out;
    }

    /** The Owner role: created when missing, and kept holding the whole catalogue. */
    public static function ensureOwner(): ?PosRoleTemplate
    {
        if (! Schema::hasTable('pos_role_templates') || ! Schema::hasColumn('pos_role_templates', 'is_system')) {
            return null;
        }
        $all = self::allCodes();
        sort($all);
        $t = PosRoleTemplate::where('code', self::OWNER_CODE)->first();
        if (! $t) {
            return PosRoleTemplate::create(['code' => self::OWNER_CODE, 'name' => 'Owner', 'pos_role' => 'manager', 'permissions' => $all, 'denied' => [], 'is_active' => true, 'is_system' => true]);
        }
        $fix = [];
        $t->is_system || $fix['is_system'] = true;
        $t->is_active || $fix['is_active'] = true;
        $t->pos_role === 'manager' || $fix['pos_role'] = 'manager';
        $have = (array) $t->permissions;
        sort($have);
        $have === $all || $fix['permissions'] = $all;
        ! $t->denied || $fix['denied'] = [];
        $fix && $t->forceFill($fix)->save();

        return $t;
    }

    // ---------------------------------------------------------------- reading

    /** @return array<string, string> code => allow|deny for a role; everything else is Default */
    public static function roleCells(PosRoleTemplate $t): array
    {
        if ($t->is_system && $t->code === self::OWNER_CODE) {
            return array_fill_keys(self::allCodes(), self::ALLOW);
        }
        $cells = [];
        foreach ((array) $t->denied as $c) {
            $cells[(string) $c] = self::DENY;
        }
        foreach ((array) $t->permissions as $c) {
            $cells[(string) $c] = self::ALLOW;   // a code in both lists counts as permitted: the allow list is what the tills have always read
        }

        return $cells;
    }

    /** @return list<string> what a role grants */
    public static function roleGrants(?PosRoleTemplate $t): array
    {
        if (! $t) {
            return [];
        }
        $out = [];
        foreach (self::roleCells($t) as $c => $v) {
            $v === self::ALLOW && $out[] = $c;
        }
        sort($out);

        return $out;
    }

    /** @return array<string, string> code => allow|deny a person carries on top of the role */
    public static function overrides(string $type, int $id): array
    {
        if (! Schema::hasTable('pos_permission_overrides')) {
            return [];
        }

        return DB::table('pos_permission_overrides')->where('subject_type', $type)->where('subject_id', $id)->pluck('effect', 'code')->all();
    }

    /**
     * What a person holds at the till. Role grants, plus personal Permitted, minus personal Forbidden (personal prevails). A Back Office user
     * whose role is Owner holds everything. `$everything` starts from the whole catalogue (a user with no template).
     *
     * @return list<string>
     */
    public static function effective(string $type, int $id, ?PosRoleTemplate $t, bool $owner = false, bool $everything = false): array
    {
        if ($owner) {
            return self::allCodes();
        }
        $set = array_flip($everything ? self::allCodes() : self::roleGrants($t));
        foreach (self::overrides($type, $id) as $code => $effect) {
            if ($effect === self::ALLOW) {
                $set[$code] = true;
            } elseif ($effect === self::DENY) {
                unset($set[$code]);
            }
        }
        $out = array_keys($set);
        sort($out);

        return $out;
    }

    // ---------------------------------------------------------------- changing roles

    private static function need(User $by): void
    {
        if (! self::canManage($by)) {
            throw new ApiError('Only approvers change till permissions.', 'FORBIDDEN', 403);
        }
    }

    private static function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private static function unlocked(PosRoleTemplate $t): void
    {
        if ($t->is_system) {
            self::fail('role', 'The Owner role always holds every permission and cannot be changed.');
        }
    }

    private static function status(string $v): string
    {
        return in_array($v, [self::ALLOW, self::DENY, self::DEFAULT], true) ? $v : self::fail('status', 'Choose Permitted, Forbidden or Default.');
    }

    private static function known(string $code): string
    {
        return isset(self::catalog()[$code]) ? $code : self::fail('code', "Unknown till permission $code.");
    }

    /** @param array<string, string> $cells code => allow|deny (Default = absent) */
    private static function writeRole(PosRoleTemplate $t, array $cells): void
    {
        $allow = array_keys(array_filter($cells, fn ($v) => $v === self::ALLOW));
        $deny = array_keys(array_filter($cells, fn ($v) => $v === self::DENY));
        sort($allow);
        sort($deny);
        $t->forceFill(['permissions' => $allow, 'denied' => $deny])->save();
    }

    /** Set one cell of a role: allow, deny or default. */
    public static function setRoleCell(User $by, PosRoleTemplate $t, string $code, string $status): PosRoleTemplate
    {
        self::need($by);
        self::unlocked($t);
        self::known($code);
        $status = self::status($status);

        return DB::transaction(function () use ($t, $code, $status) {
            $t = PosRoleTemplate::lockForUpdate()->findOrFail($t->id);
            self::unlocked($t);
            $cells = self::roleCells($t);
            $before = $cells[$code] ?? self::DEFAULT;
            $status === self::DEFAULT ? $cells = array_diff_key($cells, [$code => 1]) : $cells[$code] = $status;
            self::writeRole($t, $cells);
            Audit::record('pos_perm.role_cell', 'pos_role_template', $t->id, [$code => $before], [$code => $status]);

            return $t;
        });
    }

    /** Give or take a whole group in one go. */
    public static function setRoleGroup(User $by, PosRoleTemplate $t, string $group, string $status): PosRoleTemplate
    {
        self::need($by);
        self::unlocked($t);
        $status = self::status($status);
        $codes = self::grouped()[$group] ?? self::fail('group', 'Unknown group.');

        return DB::transaction(function () use ($t, $codes, $status, $group) {
            $t = PosRoleTemplate::lockForUpdate()->findOrFail($t->id);
            self::unlocked($t);
            $cells = self::roleCells($t);
            foreach ($codes as $c) {
                $status === self::DEFAULT ? $cells = array_diff_key($cells, [$c => 1]) : $cells[$c] = $status;
            }
            self::writeRole($t, $cells);
            Audit::record('pos_perm.role_group', 'pos_role_template', $t->id, null, ['group' => $group, 'status' => $status, 'count' => count($codes)]);

            return $t;
        });
    }

    /**
     * Preview of inserting $from's permissions onto $to.
     *
     * @return array{changes: list<array{code: string, label: string, current: string, incoming: string, conflict: bool}>, same: int}
     */
    public static function previewInsert(PosRoleTemplate $from, PosRoleTemplate $to): array
    {
        $src = self::roleCells($from);
        $dst = self::roleCells($to);
        $changes = [];
        $same = 0;
        foreach ($src as $code => $v) {
            $cur = $dst[$code] ?? self::DEFAULT;
            if ($cur === $v) {
                $same++;
                continue;
            }
            $changes[] = ['code' => $code, 'label' => self::catalog()[$code] ?? $code, 'current' => $cur, 'incoming' => $v, 'conflict' => $cur !== self::DEFAULT];
        }

        return ['changes' => $changes, 'same' => $same];
    }

    /**
     * Insert $from's permissions onto $to. Coloured cells replace Default ones without asking; where the target holds the opposite colour
     * the caller says per code whether to take the new value (`take`) or keep the current one (anything else / missing).
     *
     * @param  array<string, string>  $resolve  code => take|keep for conflicting permissions
     * @return array{applied: int, kept: int}
     */
    public static function insert(User $by, PosRoleTemplate $from, PosRoleTemplate $to, array $resolve = []): array
    {
        self::need($by);
        self::unlocked($to);
        if ($from->id === $to->id) {
            self::fail('from', 'Choose two different roles.');
        }

        return DB::transaction(function () use ($by, $from, $to, $resolve) {
            $to = PosRoleTemplate::lockForUpdate()->findOrFail($to->id);
            self::unlocked($to);
            $cells = self::roleCells($to);
            $applied = $kept = 0;
            foreach (self::previewInsert($from, $to)['changes'] as $ch) {
                if ($ch['conflict'] && ($resolve[$ch['code']] ?? 'keep') !== 'take') {
                    $kept++;
                    continue;
                }
                $cells[$ch['code']] = $ch['incoming'];
                $applied++;
            }
            self::writeRole($to, $cells);
            Audit::record('pos_perm.insert', 'pos_role_template', $to->id, null, ['from' => $from->code, 'applied' => $applied, 'kept' => $kept]);

            return ['applied' => $applied, 'kept' => $kept];
        });
    }

    // ---------------------------------------------------------------- changing people

    /** Set one personal cell: allow, deny, or default (follow the role). */
    public static function setPersonCell(User $by, string $type, int $id, string $code, string $status): void
    {
        self::need($by);
        in_array($type, ['employee', 'user'], true) || self::fail('type', 'Unknown person type.');
        self::known($code);
        $status = self::status($status);
        if ($type === 'user') {
            $u = User::findOrFail($id);
            if ($u->role === 'owner' || DefaultAdmin::isSystem($u)) {
                self::fail('role', 'An Owner or the System Admin always holds every permission.');
            }
            $u->id === $by->id && self::fail('role', 'You cannot change your own permissions.');
        } else {
            $e = Employee::findOrFail($id);
            $e->user_id && $e->user_id === $by->id && self::fail('role', 'You cannot change your own permissions.');
        }
        $before = self::overrides($type, $id)[$code] ?? self::DEFAULT;
        $q = DB::table('pos_permission_overrides')->where(['subject_type' => $type, 'subject_id' => $id, 'code' => $code]);
        if ($status === self::DEFAULT) {
            $q->delete();
        } elseif ($q->exists()) {
            $q->update(['effect' => $status, 'updated_at' => now()]);
        } else {
            DB::table('pos_permission_overrides')->insert(['subject_type' => $type, 'subject_id' => $id, 'code' => $code, 'effect' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        Audit::record('pos_perm.person_cell', $type, $id, [$code => $before], [$code => $status]);
    }

    /** Drop every personal setting of a person so they follow their role again. */
    public static function clearPerson(User $by, string $type, int $id): int
    {
        self::need($by);
        $n = DB::table('pos_permission_overrides')->where(['subject_type' => $type, 'subject_id' => $id])->delete();
        Audit::record('pos_perm.person_clear', $type, $id, ['overrides' => $n], null);

        return $n;
    }
}
