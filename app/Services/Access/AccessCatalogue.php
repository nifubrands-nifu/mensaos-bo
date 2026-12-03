<?php

namespace App\Services\Access;

/** The permission catalogue: the codes the code checks (config), with module, risk and a plain description. */
class AccessCatalogue
{
    public const MODULES = [
        'sites' => 'Sites', 'users' => 'Users', 'access' => 'Access control', 'config' => 'Sale configuration', 'sales' => 'Sales', 'shifts' => 'Till shifts',
        'purchasing' => 'Purchasing', 'stock' => 'Stock', 'finance' => 'Finance', 'accounts' => 'Corporate accounts', 'loyalty' => 'Loyalty', 'vouchers' => 'Vouchers',
        'accounting' => 'Accounting', 'expenses' => 'Expenses', 'payroll' => 'Payroll', 'bookings' => 'Banqueting and bookings', 'requisitions' => 'Requisitions',
        'customers' => 'Customers', 'hr' => 'Staff (HR)', 'leave' => 'Leave', 'tasks' => 'Tasks', 'audit' => 'Audit', 'settings' => 'Settings', 'documents' => 'Documents',
        'ops' => 'Operations', 'integrations' => 'Integrations',
    ];

    /** Permissions that move money, change who can do what, or expose personal data. Granting one on top of a role needs a second person. */
    public const CRITICAL = [
        'users.manage', 'access.manage', 'config.publish', 'finance.approve', 'accounting.post', 'accounting.manage', 'accounting.close', 'payroll.approve', 'payroll.manage',
        'customers.erase', 'customers.sensitive', 'customers.merge', 'integrations.secrets', 'integrations.enable', 'settings.manage', 'hr.approve', 'sales.reprocess',
        'stock.chargeback', 'stock.negative', 'purchasing.approve', 'ops.manage', 'sites.manage', 'stock.adjust', 'bookings.finance',
    ];

    /** @return array<string, string> code => label */
    public static function codes(): array
    {
        return (array) config('backoffice.permissions', []);
    }

    public static function exists(string $code): bool
    {
        return array_key_exists($code, self::codes());
    }

    public static function module(string $code): string
    {
        return explode('.', $code)[0];
    }

    public static function moduleLabel(string $code): string
    {
        $m = self::module($code);

        return self::MODULES[$m] ?? ucfirst($m);
    }

    public static function isCritical(string $code): bool
    {
        return in_array($code, self::CRITICAL, true);
    }

    public static function isSensitive(string $code): bool
    {
        return str_contains($code, 'sensitive') || in_array($code, ['customers.erase', 'customers.view', 'customers.manage', 'hr.documents', 'payroll.view', 'integrations.secrets', 'audit.view'], true);
    }

    public static function risk(string $code): string
    {
        return self::isCritical($code) ? 'critical' : (self::isSensitive($code) ? 'sensitive' : 'standard');
    }

    /** @return array<string, array<string, string>> module label => [code => label] */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::codes() as $code => $label) {
            $out[self::moduleLabel($code)][$code] = $label;
        }
        ksort($out);

        return $out;
    }
}
