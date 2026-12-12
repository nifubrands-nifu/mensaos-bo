<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\PosRoleTemplate;
use Illuminate\Support\Facades\Schema;

/**
 * The base designations every site starts with. Each one carries its till rights (a POS role template), the screen the till opens on when
 * that person signs in, and the buttons the till's advanced menu shows them. The Back Office is the only source: the till just applies what
 * the staff list says.
 *
 * Existing rows are adopted, never overwritten, so anything a manager has already tuned stays as it is. "Restore" only fills what is missing.
 */
class BaseDesignations
{
    /** Screens a till can open on after sign-in. */
    public const HOMES = ['orders' => 'Order type screen (start an order)', 'host' => 'Hostess module', 'menu' => 'Advanced menu', 'till' => 'Payment / till screen'];

    /** The till's advanced menu, in the sections the till shows. Section => id => label (ids are the till's own button ids). */
    public const MENU_SECTIONS = [
        'Team' => ['team.personal_page' => 'Personal page', 'team.messages' => 'Messages', 'team.clocking' => 'Clocking (clock in and out)'],
        'Guests' => ['guests.host' => 'Host stand (hostess module)', 'guests.banquets' => 'Banquets and reservations', 'guests.guest_list' => 'Guest list', 'guests.companies' => 'List of companies',
            'guests.credit' => 'Credit accounts', 'guests.delco_orders' => 'Delco orders'],
        'Service' => ['service.quick_receipt' => 'Quick service', 'service.table_assign' => 'Assign tables to waiters', 'service.out_of_stock' => 'Out-of-stock list', 'service.reports' => 'Reports',
            'service.event_tickets' => 'Event tickets', 'service.kitchen' => 'Kitchen screen', 'service.storage_control' => 'Storage control', 'service.dispatch' => 'Dispatch screen', 'service.status_board' => 'Order status board',
            'service.floor_layout' => 'Floor layout', 'service.barcodes' => 'Barcodes', 'service.notices' => 'Announcements'],
        'Payment' => ['cash.open_till' => 'Open till shift', 'cash.close_till' => 'Close till shift', 'cash.deposit' => 'Deposit', 'cash.withdraw' => 'Withdraw', 'cash.closed_orders' => 'Closed orders',
            'cash.open_orders' => 'Open orders', 'cash.tabs' => 'Tabs', 'cash.x_report' => 'X report', 'cash.no_sale' => 'No sale', 'cash.change_cashier' => 'Change cashier', 'cash.product_return' => 'Refund', 'cash.house_accounts' => 'House accounts', 'cash.pending_settlement' => 'Pending settlement', 'cash.pending_settlement' => 'Pending settlement'],
        'Bottom bar' => ['nav.orders' => 'Orders', 'nav.plugins' => 'Plugins', 'nav.templates' => 'Print templates', 'nav.tools' => 'Tools'],
    ];

    /** Every button a designation may be limited to. id => label. */
    public const MENU = [
        'team.personal_page' => 'Personal page', 'team.messages' => 'Messages', 'team.clocking' => 'Clocking (clock in and out)',
        'nav.orders' => 'Orders', 'nav.plugins' => 'Plugins', 'nav.templates' => 'Print templates', 'nav.tools' => 'Tools',
        'guests.host' => 'Host stand (hostess module)', 'guests.banquets' => 'Banquets and reservations', 'guests.guest_list' => 'Guest list', 'guests.companies' => 'List of companies',
        'guests.credit' => 'Credit accounts', 'guests.delco_orders' => 'Delco orders',
        'service.quick_receipt' => 'Quick service', 'service.table_assign' => 'Assign tables to waiters', 'service.out_of_stock' => 'Out-of-stock list', 'service.reports' => 'Reports',
        'service.event_tickets' => 'Event tickets', 'service.kitchen' => 'Kitchen screen', 'service.storage_control' => 'Storage control', 'service.dispatch' => 'Dispatch screen', 'service.status_board' => 'Order status board',
        'service.floor_layout' => 'Floor layout', 'service.barcodes' => 'Barcodes', 'service.notices' => 'Announcements',
        'cash.open_till' => 'Open till shift', 'cash.close_till' => 'Close till shift', 'cash.deposit' => 'Deposit', 'cash.withdraw' => 'Withdraw', 'cash.closed_orders' => 'Closed orders',
        'cash.open_orders' => 'Open orders', 'cash.tabs' => 'Tabs', 'cash.x_report' => 'X report', 'cash.no_sale' => 'No sale', 'cash.change_cashier' => 'Change cashier',
        'cash.product_return' => 'Refund', 'cash.house_accounts' => 'House accounts', 'cash.pending_settlement' => 'Pending settlement',
    ];

    /** The till right each button also needs (a button shows only when it is in the menu AND the person holds the right). Mirrors the till's dashboard actions. */
    public const MENU_NEEDS = ['cash.x_report' => 'X_REPORT_PRINT', 'guests.banquets' => 'RESERVATION_MANAGE', 'guests.host' => 'RESERVATION_MANAGE', 'guests.credit' => 'RESERVATION_MANAGE', 'guests.delco_orders' => 'DELIVERY_MANAGE', 'service.event_tickets' => 'PAYMENT_TAKE', 'service.table_assign' => 'TABLE_ASSIGN', 'service.floor_layout' => 'FLOOR_LAYOUT', 'service.quick_receipt' => 'ORDER_QUICK', 'service.reports' => 'REPORTS_VIEW', 'service.barcodes' => 'BARCODE_MANAGE', 'service.notices' => 'NOTICE_MANAGE', 'service.kitchen' => 'KITCHEN_VIEW', 'service.storage_control' => 'KITCHEN_VIEW', 'service.dispatch' => 'KITCHEN_VIEW', 'service.status_board' => 'KITCHEN_VIEW', 'cash.open_till' => 'CASH_OPEN_TILL', 'cash.house_accounts' => 'HOUSE_ACCOUNT_MANAGE', 'cash.close_till' => 'CASH_CLOSE_TILL', 'cash.deposit' => 'CASH_MOVEMENT', 'cash.withdraw' => 'CASH_MOVEMENT', 'cash.x_report' => 'REPORTS_VIEW', 'cash.no_sale' => 'CASH_NO_SALE', 'cash.change_cashier' => 'CASH_CHANGE_CASHIER', 'cash.product_return' => 'REFUND', 'nav.plugins' => 'PLUGIN_MANAGE', 'nav.templates' => 'TEMPLATE_MANAGE', 'nav.tools' => 'DEVICE_MANAGE'];

    private const WAITER = ['F_CHO', 'F_CGC', 'F_CLOR', 'ORDER_SPLIT', 'ORDER_QUICK'];   // takes orders; the cashier settles the bills

    private const CASHIER = ['F_CHO', 'F_CGC', 'F_CLOR', 'F_AOT', 'ORDER_SPLIT', 'ORDER_QUICK', 'BILL_REPRINT', 'PAYMENT_TAKE', 'PAYMENT_CANCEL', 'PAYMENT_CLOSED_ORDER_VIEW', 'CASH_OPEN_TILL', 'CASH_CLOSE_TILL', 'CASH_MOVEMENT',
        'CASH_NO_SALE', 'CASH_CHANGE_CASHIER', 'SHIFT_CARRY_ORDERS', 'REPORTS_VIEW', 'HOUSE_ACCOUNT_CHARGE', 'CREDIT_CHARGE'];

    private const HOSTESS = ['RESERVATION_MANAGE', 'TABLE_ASSIGN', 'GUEST_MANAGE', 'F_CGC', 'F_CLOR'];

    private const SUPERVISOR = ['F_CHO', 'F_COW', 'F_CMP', 'F_AOT', 'TEAM_VIEW_ALL', 'F_OMO', 'F_CGC', 'F_DP', 'F_CLOR', 'F_CCB', 'F_ID', 'F_STRN', 'ORDER_SPLIT', 'ORDER_QUICK', 'ORDER_VOID', 'ORDER_MERGE', 'BILL_REPRINT', 'PAYMENT_TAKE', 'PAYMENT_CANCEL',
        'PAYMENT_CLOSED_ORDER_VIEW', 'CASH_OPEN_TILL', 'CASH_CLOSE_TILL', 'CASH_MOVEMENT', 'CASH_NO_SALE', 'CASH_CHANGE_CASHIER', 'SHIFT_CARRY_ORDERS', 'REPORTS_VIEW', 'HOUSE_ACCOUNT_CHARGE', 'CREDIT_CHARGE',
        'TILL_SUMMARY_VIEW', 'X_REPORT_PRINT', 'RESERVATION_MANAGE', 'TABLE_ASSIGN', 'GUEST_MANAGE', 'KITCHEN_VIEW', 'ATTENDANCE_VIEW', 'ATTENDANCE_EDIT', 'CLOSED_ORDER_CUSTOMER_VIEW', 'DELIVERY_MANAGE', 'DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT'];

    /** @return array<string, array{name: string, code: string, pos_role: string, rights: list<string>|null, home: string, menu: list<string>|null}> null rights = every permission */
    public static function definitions(): array
    {
        $personal = ['team.personal_page', 'team.messages', 'team.clocking'];

        return [
            'waiter' => ['name' => 'Waiter', 'code' => 'waiter', 'pos_role' => 'server', 'rights' => self::WAITER, 'home' => 'orders', 'menu' => array_merge($personal, ['nav.orders'])],
            'cashier' => ['name' => 'Cashier', 'code' => 'cashier', 'pos_role' => 'server', 'rights' => self::CASHIER, 'home' => 'orders',
                'menu' => array_merge($personal, ['nav.orders', 'service.quick_receipt', 'service.reports', 'cash.open_till', 'cash.close_till', 'cash.deposit', 'cash.withdraw', 'cash.closed_orders', 'cash.open_orders', 'cash.tabs', 'cash.x_report', 'cash.no_sale', 'cash.change_cashier', 'cash.product_return', 'cash.house_accounts', 'cash.pending_settlement'])],
            'hostess' => ['name' => 'Host/Hostess', 'code' => 'hostess', 'pos_role' => 'server', 'rights' => self::HOSTESS, 'home' => 'host', 'menu' => array_merge($personal, ['guests.host'])],
            'supervisor' => ['name' => 'Supervisor', 'code' => 'supervisor', 'pos_role' => 'server', 'rights' => self::SUPERVISOR, 'home' => 'menu', 'menu' => null],
            'manager' => ['name' => 'Manager', 'code' => 'manager', 'pos_role' => 'manager', 'rights' => null, 'home' => 'menu', 'menu' => null],
        ];
    }

    /** Create what is missing; adopt what exists. Returns how many designations were created. */
    public static function ensure(): int
    {
        if (! Schema::hasTable('job_titles') || ! Schema::hasColumn('job_titles', 'pos_home') || ! Schema::hasColumn('pos_role_templates', 'denied')) {
            return 0;
        }
        $catalog = PosPermissions::allCodes();
        $made = 0;
        foreach (self::definitions() as $d) {
            $tpl = PosRoleTemplate::whereRaw('lower(code) = ?', [$d['code']])->first()
                ?? PosRoleTemplate::create(['code' => $d['code'], 'name' => $d['name'], 'pos_role' => $d['pos_role'], 'denied' => [], 'is_active' => true, 'is_system' => false,
                    'permissions' => array_values($d['rights'] === null ? $catalog : array_values(array_intersect($d['rights'], $catalog)))]);
            $title = JobTitle::whereRaw('lower(name) = ?', [mb_strtolower($d['name'])])->first();
            if (! $title && $d['code'] === 'hostess') {
                $title = JobTitle::whereIn('name', ['Host', 'Hostess', 'Host / Hostess'])->first();
            }
            if (! $title) {
                $title = JobTitle::create(['name' => $d['name'], 'is_active' => true, 'pos_role_template_id' => $tpl->id, 'pos_home' => $d['home'], 'pos_menu' => $d['menu']]);
                $made++;
            } elseif (! $title->pos_role_template_id) {
                $title->update(['pos_role_template_id' => $tpl->id, 'pos_home' => $d['home'], 'pos_menu' => $d['menu']]);   // an existing title with no till rights yet gets the base ones
            }
        }

        return $made;
    }

    /** The till template an employee holds: their own choice, else the one their designation carries. */
    public static function templateFor(Employee $e): ?PosRoleTemplate
    {
        $id = $e->pos_role_template_id ?: ($e->job_title_id ? JobTitle::whereKey($e->job_title_id)->value('pos_role_template_id') : null);

        return $id ? PosRoleTemplate::find($id) : null;
    }

    /** @return array{home: string, menu: list<string>|null} what the till opens on and shows for this employee */
    public static function screenFor(Employee $e): array
    {
        $t = $e->job_title_id ? JobTitle::find($e->job_title_id) : null;
        $home = $t && isset(self::HOMES[$t->pos_home]) ? $t->pos_home : 'menu';
        $menu = $t && is_array($t->pos_menu) ? array_values(array_intersect(array_keys(self::MENU), $t->pos_menu)) : null;

        return ['home' => $home, 'menu' => $menu];
    }
}
