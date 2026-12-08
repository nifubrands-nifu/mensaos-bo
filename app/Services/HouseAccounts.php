<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Employee;
use App\Models\User;

/**
 * House accounts follow the person they belong to. A "Staff to pay" account is switched off when its employee is suspended or leaves, and a new
 * account for someone who is already suspended or has left starts switched off. Nothing is deleted: the balance stays on the account and its
 * statement, so what is owed can still be recovered. Reinstating the person switches back on only the accounts that were switched off this way.
 */
class HouseAccounts
{
    public const OFF = ['suspended', 'left'];

    private function accountsOf(Employee $e)
    {
        return ConfigEntry::where('entity', 'house_account')->get()->filter(fn ($a) => strtoupper((string) ($a->data['employee'] ?? '')) === strtoupper($e->number));
    }

    private function set(ConfigEntry $a, bool $on, ?User $by, string $why): void
    {
        $before = $a->snapshot();
        $data = $a->data;
        $on ? $data = array_diff_key($data, ['auto_disabled' => 1]) : $data['auto_disabled'] = $why;
        $a->update(['is_active' => $on, 'data' => $data, 'revision' => $a->revision + 1, 'updated_by' => $by?->id]);
        Audit::record($on ? 'config.activated' : 'config.retired', 'house_account', $a->code, $before, $a->snapshot(), $why);
    }

    /** Called when HR moves an employee. Returns how many accounts changed. */
    public function followStatus(Employee $e, string $action, ?User $by = null): int
    {
        $n = 0;
        foreach ($this->accountsOf($e) as $a) {
            if (in_array($action, ['suspend', 'terminate'], true) && $a->is_active) {
                $this->set($a, false, $by, $action === 'suspend' ? 'Employee suspended' : 'Employee left');
                $n++;
            } elseif ($action === 'reinstate' && ! $a->is_active && ($a->data['auto_disabled'] ?? null) === 'Employee suspended') {
                $this->set($a, true, $by, 'Employee reinstated');
                $n++;
            }
        }

        return $n;
    }

    /** A brand new account for someone who is suspended or has left starts off. */
    public function startOff(ConfigEntry $a, ?User $by = null): void
    {
        $emp = Employee::where('number', (string) ($a->data['employee'] ?? ''))->first();
        if ($emp && in_array($emp->status, self::OFF, true) && $a->is_active) {
            $this->set($a, false, $by, $emp->status === 'left' ? 'Employee left' : 'Employee suspended');
        }
    }
}
