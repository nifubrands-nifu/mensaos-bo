<?php

/*
| Back Office settings.
|
| Permissions are action based and enforced in the controllers/services, not only in the UI. Roles are bundles of them.
| A user with `all_sites` sees every site; otherwise only the sites assigned to them (sales, sites, packages' acknowledgements).
*/
return [
    'app_devices_required' => (bool) env('APP_DEVICES_REQUIRED', true),   // the phone apps only work on devices a manager has set up first
    'app_device_code_hours' => 48,
    'permissions' => [
        'sites.view' => 'See sites and their sync status',
        'sites.manage' => 'Create and edit sites, rotate site tokens',
        'users.manage' => 'Create users, assign roles and sites',
        'access.view' => 'See designations, who holds which permission, compare access, simulate and read the access audit',
        'access.manage' => 'Create and change designations, give or take away a person\'s permissions, run access reviews, set security policies',
        'config.view' => 'See sale configuration',
        'config.edit' => 'Create and change sale configuration (drafts)',
        'config.approve' => 'Approve a configuration package',
        'config.publish' => 'Publish or roll back a configuration package',
        'sales.view' => 'Sales register and reports',
        'sales.export' => 'Export the register and reports',
        'shifts.view' => 'See till shifts: ongoing and closed, their receipts, X and Z reports',
        'shifts.verify' => 'Verify (accept) closed till shifts, including their shortage or surplus',
        'sales.reprocess' => 'Move sales to another till shift (corrections)',
        'purchasing.view' => 'See suppliers, purchase orders and stock',
        'purchasing.manage' => 'Manage suppliers and stock items; create, submit and cancel purchase orders',
        'purchasing.approve' => 'Approve or reject purchase orders',
        'stock.receive' => 'Receive goods against approved purchase orders',
        'stock.adjust' => 'Record waste and stock corrections',
        'stock.transfer' => 'Send and receive stock transfers between sites',
        'stock.handover' => 'Run storage handovers and set who has custody of a storage',
        'stock.tolerance' => 'Set tolerance rules for stock loss',
        'stock.batch' => 'See batches and expiry, hold and release batches',
        'stock.policy' => 'Set what happens to stock issued to a storage (stays in stock or is expensed)',
        'stock.chargeback' => 'Approve and release stock charge-backs to staff',
        'stock.issue_direct' => 'Issue stock to a revenue storage without a requisition',
        'stock.requisition' => 'Ask for stock for a storage, and approve or issue storage requisitions',
        'stock.negative' => 'Let stock go below zero when the negative-stock setting allows it',
        'finance.view' => 'See financial accounts, payments and supplier balances',
        'finance.manage' => 'Manage accounts and their entries; prepare supplier payment batches',
        'finance.approve' => 'Approve, pay and void supplier payment batches; reverse account entries',
        'accounts.manage' => 'Manage corporate accounts: limits, authorised people, payments, credit notes and corrections',
        'loyalty.manage' => 'Set loyalty rules, enrol members, adjust and redeem points',
        'vouchers.manage' => 'Issue and cancel vouchers; sell, correct and cancel gift cards',
        'accounting.view' => 'See the chart of accounts, journals and financial statements',
        'accounting.post' => 'Post manual journals, approve or reverse them, and post business documents to the ledger',
        'accounting.manage' => 'Change the chart of accounts and cash-flow items',
        'accounting.close' => 'Close and reopen accounting months',
        'expenses.claim' => 'Submit expense claims',
        'payroll.view' => 'See payroll runs, payslips and statutory rate tables',
        'payroll.manage' => 'Set pay profiles, edit rate tables, prepare and calculate payroll, email payslips',
        'payroll.approve' => 'Approve rate tables and payroll runs, mark them paid or void them',
        'bookings.view' => 'See reservations, events, quotations and the calendar',
        'bookings.manage' => 'Create and change reservations and events, issue quotations, confirm, complete and cancel',
        'bookings.finance' => 'Take deposits and payments for events, refund, waive a deposit, invoice an event',
        'bookings.setup' => 'Set up venues, packages and the booking rules',
        'requisitions.view' => 'See requisitions between sites',
        'requisitions.manage' => 'Draft, submit and cancel requisitions for a site',
        'requisitions.approve' => 'Approve, reject and fulfil requisitions asked of a site',
        'customers.view' => 'See customer names and contact details',
        'customers.manage' => 'Create and edit customers, contacts and consent; import',
        'customers.sensitive' => 'See and edit addresses, delivery instructions and notes; export a customer\'s data',
        'customers.merge' => 'Merge duplicate customers and undo a merge',
        'customers.erase' => 'Erase a customer\'s personal details',
        'hr.view' => 'See the employee directory (names, jobs, sites, status)',
        'hr.manage' => 'Add and change employees, assignments, PINs and POS access; suspend or end employment',
        'hr.approve' => 'Set POS role templates and manager access; rehire leavers',
        'leave.approve' => 'Approve or reject leave requests',
        'hr.documents' => 'See and manage employment documents and their expiry dates',
        'tasks.manage' => 'Set up task and checklist templates, give out one-off tasks, and check or send back submitted work',
        'audit.view' => 'Read the audit log',
        'settings.manage' => 'Change back office settings (approval policy)',
        'documents.manage' => 'Design the layout of printed documents (document templates) and set the business details printed on them',
        'ops.view' => 'See service health, backups and diagnostics',
        'ops.manage' => 'Create, verify and prune backups; build support bundles; set maintenance notices',
        'integrations.view' => 'See integrations, their status and their call log (never credentials)',
        'integrations.manage' => 'Register, configure, test, switch off, uninstall integrations; retry and reconcile calls',
        'integrations.secrets' => 'Enter and rotate integration credentials',
        'integrations.enable' => 'Switch an integration on',
    ],

    'roles' => [
        'owner' => ['*'],
        'manager' => ['sites.view', 'ops.view', 'integrations.view', 'config.view', 'config.edit', 'config.approve', 'config.publish', 'sales.view', 'sales.export', 'sales.reprocess', 'shifts.view', 'shifts.verify', 'audit.view', 'purchasing.view', 'purchasing.manage', 'purchasing.approve', 'stock.receive', 'stock.adjust', 'stock.transfer', 'stock.issue_direct', 'stock.requisition', 'stock.handover', 'stock.tolerance', 'stock.policy', 'stock.batch', 'stock.chargeback', 'finance.view', 'finance.manage', 'accounting.view', 'loyalty.manage', 'vouchers.manage', 'expenses.claim', 'hr.view', 'hr.manage', 'leave.approve', 'tasks.manage', 'customers.view', 'customers.manage', 'customers.sensitive', 'customers.merge', 'bookings.view', 'bookings.manage', 'bookings.setup', 'requisitions.view', 'requisitions.manage', 'requisitions.approve', 'documents.manage'],
        'configurator' => ['sites.view', 'config.view', 'config.edit', 'sales.view'],
        'accountant' => ['sites.view', 'config.view', 'sales.view', 'sales.export', 'shifts.view', 'shifts.verify', 'purchasing.view', 'finance.view', 'finance.manage', 'finance.approve', 'accounting.view', 'accounting.post', 'accounting.manage', 'accounting.close', 'accounts.manage', 'expenses.claim', 'payroll.view', 'payroll.approve', 'customers.view', 'bookings.view', 'bookings.finance'],
        'hr' => ['sites.view', 'hr.view', 'hr.manage', 'hr.approve', 'hr.documents', 'leave.approve', 'tasks.manage', 'expenses.claim'],
        'payroll' => ['sites.view', 'hr.view', 'payroll.view', 'payroll.manage', 'expenses.claim'],
        'storekeeper' => ['sites.view', 'purchasing.view', 'stock.receive', 'stock.transfer', 'stock.requisition', 'stock.batch'],
        'viewer' => ['sites.view', 'sales.view'],
        // A person who only uses the staff phone app (their own profile, schedule, leave and performance): no Back Office permissions at all.
        'staff' => [],
        // Used only by MensaOS support sessions (see App\Services\SupportAccess): read-only, no sales, customers, staff or money.
        'support' => ['sites.view', 'ops.view', 'integrations.view', 'config.view', 'audit.view'],
    ],

    // Permission codes the POS understands (copied from its config/pos.php). A role template may hold any of these.
    'pos_permissions' => [
        'F_CHO' => 'Open orders as waiter',
        'F_COW' => 'Authorise transfer of order to another waiter',
        'F_CMP' => 'Change the number of the table with printed items',
        'F_AOT' => 'Create and edit orders of other waiters',
        'TEAM_VIEW_ALL' => 'See the orders of other waiter teams on All Tables, By Waiter and Tabs',
        'F_OMO' => 'Authorise moving selected items into a new/different order',
        'F_CGC' => 'Change the number of guests',
        'F_DP' => 'Delete printed items from order before printing guest bill',
        'F_CLOR' => 'View closed orders',
        'F_DCO' => 'Delete closed orders (full refund of a closed order)',
        'F_STRN' => 'Perform void by receipt (confirms a closed-order return)',
        'F_REP' => 'Authorise prepayment deletion',
        'F_CCB' => 'Cancel guest bill',
        'F_IDGC' => 'Set surcharge or discount by guest card',
        'F_IDCN' => 'Set surcharge or discount by guest card without swiping',
        'F_ID' => 'Set a surcharge or discount for order',
        'F_IPS' => 'Manage price schedule / sell off-schedule',
        'F_EFA' => 'Allow fractional quantity of product',
        'F_VPSD' => 'View wages on personal page',
        'REPORTS_VIEW' => 'Open reports',
        'AUDIT_VIEW' => 'Read the audit log',
        'CASH_MOVEMENT' => 'Deposit or withdraw cash',
        'CASH_NO_SALE' => 'Open the cash drawer without a sale',
        'TILL_SUMMARY_VIEW' => 'See My till figures: cash sales, payments by method and what should be in the drawer',
        'X_REPORT_PRINT' => 'Print an X report',
        'CASH_CLOSE_TILL' => 'Close a till shift',
        'CASH_CHANGE_CASHIER' => 'Hand the till to another cashier',
        'REFUND' => 'Return or refund a closed sale',
        'ORDER_QUICK' => 'Open a Quick Receipt (no table, no guest count)',
        'ORDER_CLOSE_UNPAID' => 'Close an order that has items without taking payment',
        'ORDER_VOID' => 'Void a whole order (cancel it, with a reason)',
        'ORDER_MERGE' => 'Combine two tables or orders into one',
        'BILL_REPRINT' => 'Reprint a bill or receipt that was already printed',
        'PAYMENT_TAKE' => 'Take a payment on an order',
        'PAYMENT_CANCEL' => 'Cancel a payment that is waiting for the guest',
        'PLUGIN_MANAGE' => 'Install, configure, enable and disable plugins',
        'DEVICE_MANAGE' => 'Add, configure, test and assign devices; retry print jobs; map reader enrolments to staff',
        'KITCHEN_VIEW' => 'Use the kitchen display (preparing, ready, serve, bump, recall)',
        'KITCHEN_COOK' => 'Prepare meals: appears in the chef list on the kitchen display',
        'KDS_MANAGE' => 'Kitchen display: set standard times, bump bands, load profiles, voice, reason codes; reset a chef\'s KDS code. Makes the person a head chef',
        'KDS_INVENTORY' => 'Kitchen display inventory: write off or move a batch, log storage temperatures, record counts',
        'KDS_REPORTS' => 'Kitchen display: open the visual reports and chef metrics',
        'KITCHEN_DISPATCH' => 'Dispatch ready orders (serve) from the dispatch screen with their own code. Chefs have this automatically',
        'RESERVATION_MANAGE' => 'Create, change, cancel and seat banquets and reservations',
        'TABLE_ASSIGN' => 'Give waiters their tables or sections, and see every table',
        'GUEST_MANAGE' => 'Edit the guest list and the list of companies',
        'BARCODE_MANAGE' => 'Set item barcodes and print barcode labels',
        'DELIVERY_MANAGE' => 'Create and dispatch delivery (Delco) orders',
        'CASH_OPEN_TILL' => 'Open a till shift (opening amount and comment). Payments need an open shift',
        'SHIFT_CARRY_ORDERS' => 'Move orders that are still open to the next shift when closing a till',
        'HOUSE_ACCOUNT_CHARGE' => 'Settle a bill to a house account (staff to pay, complimentary...)',
        'HOUSE_ACCOUNT_MANAGE' => 'Set up house accounts, record repayments, allow a charge above a limit',
        'CREDIT_APPROVE' => 'Approve, limit and suspend company credit accounts; allow a charge above the limit',
        'CREDIT_CHARGE' => 'Settle a bill to a company credit account and receive payments on it',
        'NOTICE_MANAGE' => 'Post and remove announcements shown on the sign-in screen',
        'ATTENDANCE_VIEW' => 'Attendance control: view who is clocked in and the day attendance',
        'ATTENDANCE_EDIT' => 'Attendance control: accept hours, edit or delete an attendance',
        'ATTENDANCE_FORCE' => 'Attendance control: add an attendance by hand',
        'ATTENDANCE_FORCE_OUT' => 'Attendance control: force a clock-out of anyone who is clocked in',
        'ATTENDANCE_REPORT' => 'Attendance control: run and print the attendance report',
        'SHELF_COOK' => 'Storage control: register a cooked batch of a shelf-life dish and edit it within the edit window',
        'SHELF_WRITEOFF' => 'Storage control: write off expired or spoiled dishes and edit a write-off within the edit window',
        'SHELF_REPORT' => 'Storage control: view the storage control report and the risky operations report',
        'CLOSED_ORDER_CUSTOMER_VIEW' => 'See the customer and banquet details on a closed order',
        'DELIVERY_ORDER_CREATE' => 'Create delivery and pickup orders',
        'DELIVERY_ORDER_EDIT' => 'Edit a delivery order in the states that allow it (customer, address, time, items)',
        'DELIVERY_ORDER_CANCEL' => 'Cancel delivery orders (a delivery cancellation reason is recorded)',
        'DELIVERY_ORDER_MANAGE' => 'Run the delivery workflow and make controlled corrections: start preparation, change the order type, reschedule',
        'DELIVERY_PACK' => 'Pack delivery orders: confirm items, bags and seal; reopen packing',
        'DELIVERY_DRIVER' => 'Work as a delivery driver: can be assigned and take custody of orders',
        'DELIVERY_DRIVER_ASSIGN' => 'Assign and reassign drivers and dispatch orders',
        'DELIVERY_DRIVER_SELF_ASSIGN' => 'Assign yourself as the driver',
        'DELIVERY_CLOSE' => 'Record the driver\'s return and close a delivery after the payment and proof checks',
        'DELIVERY_ACTUAL_TIME_EDIT' => 'Enter or correct the actual delivery time',
        'DELIVERY_PROBLEM_MANAGE' => 'Mark or clear a problem on an active delivery',
        'DELIVERY_HIGH_RISK_MANAGE' => 'Mark or clear a customer as high-risk for delivery',
        'DELIVERY_ADDRESS_REFERENCE_EDIT' => 'Assign a delivery zone by hand and add or edit saved addresses',
        'DELIVERY_DISCOUNT_APPLY' => 'Apply discounts, surcharges and a manual delivery-fee override on delivery orders',
        'DELIVERY_EXCEPTION_APPROVE' => 'Approve overrides: dispatch outside the zones, recall an order that is out for delivery, reopen a closed delivery',
        'PAYMENT_PREPAYMENT_DELETE' => 'Reverse a posted prepayment on a delivery or pickup order',
        'PAYMENT_CLOSED_ORDER_VIEW' => 'See payment amounts and customer details on closed delivery orders',
        'ORDER_SPLIT' => 'Split a whole bill evenly into several guest bills',
        'TEMPLATE_MANAGE' => 'Edit the print templates (receipt, kitchen ticket, delivery ticket, tax receipt)',
        'FLOOR_LAYOUT' => 'Rearrange the floor plan and manage layout setups',
    ],

    // Customers: phone numbers without a country code get this dialling code (254 = Kenya).
    'customers' => ['default_dial' => '254', 'retention_months' => 36],

    // HR: PIN length issued to staff (4 to 8) and how many days ahead documents are flagged as expiring.
    'hr' => [
        'pin_length' => 4, 'doc_warn_days' => 30,
        // Email the employee when their health certificate or test is about to expire (the HR team is always told in the app).
        'compliance_email_employee' => true,
        // Leave: when true, a line manager must recommend a request before it can be approved.
        'leave_require_recommendation' => false,
        // Leave days: these ISO weekdays (6 Saturday, 7 Sunday) and the holidays you enter are not counted.
        'rest_days' => [6, 7],
        // Rota warnings (not blocks): a week above this many scheduled hours, or fewer hours than this between shifts. Check local employment law.
        'weekly_max_hours' => 48, 'min_rest_hours' => 10,
        // A clock-in with no clock-out after this many hours is reported as a missed punch.
        'max_shift_hours' => 16,
        'late_grace_minutes' => 10,                 // clocking in within this many minutes of the rota start counts as on time
    ],

    // Supplier invoices: an invoiced unit price this far (percent) above or below the order's price is flagged for approval.
    'invoice_price_tolerance_pct' => 2.0,

    // One-off supplier discounts and allowances (Purchase adjustments engine). Prices on the item master and the supplier price list are never changed by them.
    'purchase_adjustments' => [
        'allow_discounts' => (bool) env('PURCHASE_ALLOW_DISCOUNTS', true),             // percentage / fixed discount on a purchase order line
        'allow_negative_lines' => (bool) env('PURCHASE_ALLOW_NEGATIVE_LINES', true),   // supplier credits such as the self-pickup allowance
        'auto_update_price' => (bool) env('PURCHASE_AUTO_UPDATE_PRICE', false),        // kept OFF: an invoice never overwrites the standard purchase price
        'auto_approve_up_to_cents' => (int) env('PURCHASE_ADJ_AUTO_APPROVE_CENTS', 0), // a credit this small needs no approval; 0 = every one is reviewed unless the enterer may approve
    ],

    // Sync contract. A POS that has not reported in for this long shows as stale.
    'stale_after_minutes' => 15,
    'sync' => ['max_batch' => 500, 'api_version' => 1],
    // Licence from the MensaOS Admin portal. Off by default so a single self-hosted install keeps working with no portal.
    'license' => [
        'required' => (bool) env('BO_LICENSE_REQUIRED', false), 'public_key' => env('BO_LICENSE_PUBLIC_KEY'), 'admin_url' => env('BO_ADMIN_URL'),
        'deployment_token' => env('ADMIN_DEPLOYMENT_TOKEN'), 'setup_days' => (int) env('BO_LICENSE_SETUP_DAYS', 14),
        // Which licensed module owns which permission area. Anything not listed is core and always available.
        'permission_modules' => [
            'inventory' => ['stock'],
            'purchasing' => ['purchasing', 'requisitions'],
            'finance' => ['finance', 'accounting', 'accounts', 'expenses'],
            'hr' => ['hr', 'payroll', 'tasks'],
            'crm' => ['vouchers'],
            'loyalty' => ['loyalty'],
            'reservations' => ['bookings'],
        ],
        // Pages that share a permission with the core but belong to a module.
        'route_modules' => [
            'loyalty' => ['loyalty.*', 'programs.loyalty*', 'member.*'],
            'reservations' => ['bq.*'],
            'crm' => ['customers.*', 'programs.account*', 'programs.limits', 'programs.voucher*', 'programs.card*'],
            'finance' => ['mpesa.*', 'pesapal.*', 'expenses.*'],
            'hr' => ['hr.*', 'leave.*', 'roster.*', 'time.*', 'payroll.*', 'tasks.*', 'inspections.*', 'sops.*'],
            'owner_app' => ['smartops.*'],
        ],
    ],
    // Alerts: minutes without hearing from a site's till before managers are told.
    'alerts' => ['till_quiet_minutes' => (int) env('BO_ALERT_TILL_QUIET_MINUTES', 20)],
    // Web Push: who the push services are told is sending (an address they can reach you on).
    // The customer loyalty app (members sign in with an emailed code). Off until the business turns it on.
    'member' => [
        'enabled' => (bool) env('BO_MEMBER_APP', false),
        'code_minutes' => 10, 'codes_per_15_min' => 3, 'max_attempts' => 5, 'token_days' => (int) env('BO_MEMBER_TOKEN_DAYS', 90),
        'allow_signup' => (bool) env('BO_MEMBER_SIGNUP', true),
    ],

    'push' => ['subject' => env('BO_PUSH_SUBJECT', 'mailto:support@example.com')],

    // Go-live checklist (Phase 8): the things only a person can vouch for. Each needs a named sign-off with a note.
    'golive' => [
        'security' => [
            'pen_test' => ['Security test pass done', 'Route audit, login lockout and the security tests pass on the release build; findings are in the defect register.'],
            'secrets_review' => ['No production secrets in source control, browser config or logs', 'Checked the repository, .env handling and a sample of logs. Integration credentials are entered only through Integrations.'],
            'access_review' => ['Roles and site scope reviewed', 'Every user, role and site assignment was reviewed by the owner; leavers removed; at least two owners exist.'],
        ],
        'data' => [
            'restore_witnessed' => ['Restore drill witnessed', 'A backup was restored by someone other than the person who made it; the time it took is recorded (that is the RTO).'],
            'report_validation' => ['Reports validated against source', 'Data checks pass and a sample of reports was compared by hand with till slips and bank/settlement statements.'],
            'migration_rehearsal' => ['Migration and rollback rehearsed', 'The release migrated a copy of live data and a rollback to the previous release was rehearsed.'],
        ],
        'operations' => [
            'offline_tested' => ['Offline and reconnection tested on real tills', 'Tills were disconnected during trading and reconnected; no sale was lost or duplicated; stale configuration behaved as documented.'],
            'load_reviewed' => ['Load test results reviewed', 'tools/load was run at the expected peak (events per minute × sites × 2) and the results meet the agreed latency and error targets.'],
            'runbooks_ready' => ['Support runbooks ready and people trained', 'The support runbook was walked through with the support team; the on-call contact list is current.'],
            'rollback_plan' => ['Go-live and rollback plan agreed', 'Cut-over steps, who decides to roll back, and the point of no return are written down.'],
        ],
        'compliance' => [
            'tax_fiscal' => ['Tax and fiscal receipts validated', 'Tax rates, rounding and fiscal receipt submission were checked against the rules that apply in each country of operation.'],
            'privacy' => ['Privacy and retention reviewed', 'Consent, export/correction/deletion requests and retention periods match the applicable privacy law.'],
            'employment_accounting' => ['Employment, currency and accounting rules validated', 'Payroll statutory rates, currency handling and the chart of accounts were confirmed by the accountant.'],
        ],
    ],

    // Operations (Phase 7). Thresholds for the health page and alerts; backups are encrypted with the app key.
    'ops' => [
        'version' => env('APP_RELEASE', '1.0.0'),
        'terminal_stale_minutes' => 30,
        'terminal_backlog' => 200,               // unsent POS events that raise a warning
        'queue_backlog_warn' => 100,
        'disk_free_warn_percent' => 15,
        'disk_free_fail_percent' => 5,
        'backup_dir' => 'backups',               // on the local disk
        'backup_offsite_disk' => env('BACKUP_OFFSITE_DISK'),   // a filesystem disk name; empty = no off-site copy
        'backup_rpo_hours' => 26,                // newest good backup older than this is a failure
        'backup_retention_days' => 30,
        'backup_keep_min' => 7,                  // never prune below this many good backups
        'restore_drill_days' => 90,              // a restore test older than this is a warning
        'pending_stale_minutes' => 10,           // an integration call still pending after this is treated as unknown
        'skip_tables' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'password_reset_tokens', 'migrations'],
    ],

    // Settings keys (table `settings`) and their defaults.
    'settings' => [
        // true: whoever creates a package cannot be the one who approves it (separation of duties).
        'require_second_approver' => true,
        // true: every change that goes to the tills is made live at once (no prepare / approve / publish). false: packages are published by hand.
        'auto_publish' => true,
        'costing_basis' => 'average',                 // average (stock-weighted) or supplier (cheapest agreed price in force)
        // Exchange rates (16b). No reporting currency means sales are not converted.
        'reporting_currency' => null,
        'fx_rounding' => 'half_up',            // half_up, half_even, down
        'fx_rate_kind' => 'reference',         // which kind of rate sales are converted with
        'fx_max_move_pct' => 20,               // a new rate further than this from the one in force needs a note
        'fx_timezone' => 'Africa/Nairobi',     // rates are entered in this time zone and stored in UTC
        'customer_sync_scope' => 'all',        // all, or visited: a till gets only guests served at that site
        'sms_low_balance_threshold' => null,   // alert when the SMS credit falls to this amount; blank = no alert
        'sms_low_balance_email' => null,
        'mfa_required' => false,               // true: owners and anyone who manages settings or users must use two-step sign-in
    ],

    // Book the starter stock (opening stock, production, issue to kitchen and bar) when a site is first created. For demos and testing only: leave off in production.
    'demo_stock' => (bool) env('BO_DEMO_STOCK', false),
];
