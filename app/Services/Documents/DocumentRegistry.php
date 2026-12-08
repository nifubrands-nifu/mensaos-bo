<?php

namespace App\Services\Documents;

/**
 * Every printable document in the Back Office: what it is called, who may print it, and the parts a template can switch on or off
 * or rename: "fields" (parties, details and totals) and table columns. DocumentBuilders fills those parts for a real record.
 */
final class DocumentRegistry
{
    public const GROUPS = ['purchasing' => 'Purchasing', 'inventory' => 'Inventory and production', 'finance' => 'Finance', 'hr' => 'People and payroll', 'banqueting' => 'Banqueting and events', 'sales' => 'Sales and till'];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $types = null;

    private static function p(string $label, string $kind = 'party'): array
    {
        return ['label' => $label, 'kind' => $kind];
    }

    private static function cols(string $title, array $cols): array
    {
        return ['title' => $title, 'cols' => array_map(fn ($c) => ['label' => $c[0], 'align' => $c[1] ?? 'l'], $cols)];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }
        $item = ['code' => ['Code'], 'item' => ['Item'], 'unit' => ['Unit']];
        $sig3 = ['Prepared by', 'Approved by', 'Received by'];

        return self::$types = [
            'lpo' => ['label' => 'Local purchase order (LPO)', 'title' => 'Local Purchase Order', 'group' => 'purchasing', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Prepared by', 'Approved by', 'Supplier acknowledgement'],
                'fields' => ['supplier' => self::p('Supplier'), 'deliver_to' => self::p('Deliver to'), 'expected' => self::p('Expected delivery', 'meta'), 'terms' => self::p('Payment terms', 'meta'), 'status' => self::p('Status', 'meta'),
                    'subtotal' => self::p('Subtotal', 'total'), 'total' => self::p('Total', 'total')],
                'tables' => ['lines' => self::cols('Items', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Amount', 'r']])]],
            'grn' => ['label' => 'Goods received note (GRN)', 'title' => 'Goods Received Note', 'group' => 'purchasing', 'perm' => 'purchasing.view', 'money' => false, 'signatures' => ['Received by', 'Checked by', 'Delivered by'],
                'fields' => ['supplier' => self::p('Supplier'), 'receiving_site' => self::p('Received at'), 'po' => self::p('Purchase order', 'meta'), 'reference' => self::p('Delivery note / reference', 'meta'), 'received_by' => self::p('Received by', 'meta'),
                    'total' => self::p('Value received', 'total')],
                'tables' => ['lines' => self::cols('Items received', $item + ['qty' => ['Qty received', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Value', 'r'], 'batch' => ['Batch'], 'expiry' => ['Expiry']])]],
            'supplier_invoice' => ['label' => 'Supplier invoice (as booked)', 'title' => 'Supplier Invoice', 'group' => 'purchasing', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Entered by', 'Approved by'],
                'fields' => ['supplier' => self::p('Supplier'), 'invoice_date' => self::p('Invoice date', 'meta'), 'due_date' => self::p('Due date', 'meta'), 'po' => self::p('Purchase order', 'meta'), 'status' => self::p('Status', 'meta'),
                    'net' => self::p('Net', 'total'), 'tax' => self::p('VAT', 'total'), 'wht' => self::p('Withholding tax', 'total'), 'total' => self::p('Invoice total', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['item' => ['Item'], 'qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Amount', 'r']])]],
            'supplier_return' => ['label' => 'Return to supplier / debit note', 'title' => 'Return to Supplier', 'group' => 'purchasing', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Prepared by', 'Authorised by', 'Collected by'],
                'fields' => ['supplier' => self::p('Supplier'), 'site' => self::p('Returned from'), 'reason' => self::p('Reason', 'meta'), 'credit_note' => self::p('Supplier credit note', 'meta'), 'po' => self::p('Purchase order', 'meta'), 'total' => self::p('Credit expected', 'total')],
                'tables' => ['lines' => self::cols('Items returned', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Credit unit', 'r'], 'amount' => ['Credit', 'r']])]],
            'payment_batch' => ['label' => 'Supplier payment voucher (batch)', 'title' => 'Payment Voucher', 'group' => 'purchasing', 'perm' => 'finance.view', 'money' => true, 'signatures' => ['Prepared by', 'Approved by', 'Paid by'],
                'fields' => ['paid_from' => self::p('Paid from'), 'reference' => self::p('Payment reference', 'meta'), 'status' => self::p('Status', 'meta'), 'paid_on' => self::p('Paid on', 'meta'), 'total' => self::p('Total paid', 'total')],
                'tables' => ['lines' => self::cols('Invoices paid', ['supplier' => ['Supplier'], 'invoice' => ['Invoice no.'], 'invoice_date' => ['Invoice date'], 'amount' => ['Amount', 'r']])]],

            'requisition' => ['label' => 'Requisition between sites', 'title' => 'Requisition', 'group' => 'inventory', 'perm' => 'requisitions.view', 'money' => false, 'signatures' => ['Requested by', 'Approved by', 'Issued by', 'Received by'],
                'fields' => ['requesting' => self::p('Requesting site'), 'supplying' => self::p('Supplying site'), 'needed_by' => self::p('Needed by', 'meta'), 'status' => self::p('Status', 'meta')],
                'tables' => ['lines' => self::cols('Items', $item + ['requested' => ['Requested', 'r'], 'approved' => ['Approved', 'r']])]],
            'storage_requisition' => ['label' => 'Storage requisition (issue to a storage)', 'title' => 'Storage Requisition', 'group' => 'inventory', 'perm' => 'stock.requisition', 'money' => false, 'signatures' => ['Requested by', 'Approved by', 'Issued by', 'Received by'],
                'fields' => ['site' => self::p('Site'), 'from' => self::p('Issue from'), 'to' => self::p('Issue to'), 'status' => self::p('Status', 'meta'), 'note' => self::p('Note', 'meta')],
                'tables' => ['lines' => self::cols('Items', $item + ['requested' => ['Requested', 'r'], 'approved' => ['Approved', 'r']])]],
            'stock_transfer' => ['label' => 'Stock transfer between sites', 'title' => 'Stock Transfer', 'group' => 'inventory', 'perm' => 'purchasing.view', 'money' => false, 'signatures' => ['Sent by', 'Driver / carrier', 'Received by'],
                'fields' => ['from' => self::p('From'), 'to' => self::p('To'), 'status' => self::p('Status', 'meta'), 'note' => self::p('Note', 'meta')],
                'tables' => ['lines' => self::cols('Items', $item + ['sent' => ['Sent', 'r'], 'received' => ['Received', 'r']])]],
            'storage_transfer' => ['label' => 'Transfer between storages', 'title' => 'Storage Transfer', 'group' => 'inventory', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Issued by', 'Received by'],
                'fields' => ['site' => self::p('Site'), 'from' => self::p('From storage'), 'to' => self::p('To storage'), 'status' => self::p('Status', 'meta'), 'note' => self::p('Note', 'meta'), 'total' => self::p('Total value', 'total')],
                'tables' => ['lines' => self::cols('Items', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Value', 'r']])]],
            'stock_count' => ['label' => 'Stock sheet (stock take count sheet)', 'title' => 'Stock Sheet', 'group' => 'inventory', 'perm' => 'purchasing.view', 'money' => false, 'signatures' => ['Counted by', 'Checked by', 'Approved by'],
                'fields' => ['site' => self::p('Site'), 'storage' => self::p('Storage', 'meta'), 'take_date' => self::p('Stock take date', 'meta'), 'status' => self::p('Status', 'meta'), 'note' => self::p('Note', 'meta')],
                'tables' => ['lines' => self::cols('Items to count', $item + ['expected' => ['System qty', 'r'], 'counted' => ['Counted', 'r'], 'variance' => ['Variance', 'r']])]],
            'write_off' => ['label' => 'Write-off (waste, spoilage, loss)', 'title' => 'Stock Write-off', 'group' => 'inventory', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Prepared by', 'Authorised by'],
                'fields' => ['site' => self::p('Site'), 'storage' => self::p('Storage', 'meta'), 'reason' => self::p('Reason', 'meta'), 'status' => self::p('Status', 'meta'), 'total' => self::p('Total value', 'total')],
                'tables' => ['lines' => self::cols('Items', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Value', 'r']])]],
            'production_order' => ['label' => 'Production order (what was made from what)', 'title' => 'Production Order', 'group' => 'inventory', 'perm' => 'purchasing.view', 'money' => true, 'signatures' => ['Produced by', 'Checked by'],
                'fields' => ['site' => self::p('Site'), 'storage' => self::p('Storage', 'meta'), 'kind' => self::p('Kind', 'meta'), 'status' => self::p('Status', 'meta'), 'note' => self::p('Note', 'meta')],
                'tables' => ['inputs' => self::cols('Used', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Value', 'r']]),
                    'outputs' => self::cols('Produced', $item + ['qty' => ['Qty', 'r'], 'unit_cost' => ['Unit cost', 'r'], 'amount' => ['Value', 'r']])]],

            'ar_invoice' => ['label' => 'Customer invoice (credit accounts)', 'title' => 'Invoice', 'group' => 'finance', 'perm' => 'accounts.manage', 'money' => true, 'signatures' => [],
                'fields' => ['customer' => self::p('Bill to'), 'account' => self::p('Account', 'meta'), 'reference' => self::p('Your reference', 'meta'), 'issue_date' => self::p('Invoice date', 'meta'), 'due_date' => self::p('Due date', 'meta'),
                    'subtotal' => self::p('Subtotal', 'total'), 'tax' => self::p('Tax', 'total'), 'total' => self::p('Total due', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['description' => ['Description'], 'qty' => ['Qty', 'r'], 'unit_price' => ['Unit price', 'r'], 'tax' => ['Tax', 'r'], 'amount' => ['Amount', 'r']])]],
            'sales_record' => ['label' => 'Sale (sales record)', 'title' => 'Sales Invoice', 'group' => 'finance', 'perm' => 'accounts.manage', 'money' => true, 'signatures' => [],
                'fields' => ['customer' => self::p('Sold to'), 'site' => self::p('Site', 'meta'), 'sale_date' => self::p('Date', 'meta'), 'due_date' => self::p('Due date', 'meta'), 'etims' => self::p('eTIMS invoice no.', 'meta'),
                    'subtotal' => self::p('Subtotal', 'total'), 'tax' => self::p('Tax', 'total'), 'total' => self::p('Total', 'total'), 'paid' => self::p('Received', 'total'), 'balance' => self::p('Balance', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['description' => ['Description'], 'qty' => ['Qty', 'r'], 'unit_price' => ['Unit price', 'r'], 'tax' => ['Tax', 'r'], 'amount' => ['Amount', 'r']])]],
            'sales_receipt' => ['label' => 'Payment receipt', 'title' => 'Payment Receipt', 'group' => 'finance', 'perm' => 'accounts.manage', 'paper' => 'a5', 'money' => true, 'signatures' => ['Received by', 'Customer'],
                'fields' => ['customer' => self::p('Received from'), 'sale' => self::p('For sale', 'meta'), 'method' => self::p('Paid by', 'meta'), 'reference' => self::p('Reference', 'meta'), 'kind' => self::p('This payment is', 'meta'), 'etims' => self::p('eTIMS invoice no.', 'meta'),
                    'amount' => self::p('Amount received', 'total'), 'balance' => self::p('Balance after this payment', 'total')],
                'tables' => []],
            'ar_credit_note' => ['label' => 'Customer credit note', 'title' => 'Credit Note', 'group' => 'finance', 'perm' => 'accounts.manage', 'money' => true, 'signatures' => [],
                'fields' => ['customer' => self::p('Credit to'), 'account' => self::p('Account', 'meta'), 'invoice' => self::p('Against invoice', 'meta'), 'issue_date' => self::p('Date', 'meta'), 'reason' => self::p('Reason', 'meta'),
                    'subtotal' => self::p('Subtotal', 'total'), 'tax' => self::p('Tax', 'total'), 'total' => self::p('Total credited', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['description' => ['Description'], 'qty' => ['Qty', 'r'], 'unit_price' => ['Unit price', 'r'], 'amount' => ['Amount', 'r']])]],
            'petty_voucher' => ['label' => 'Petty cash voucher', 'title' => 'Petty Cash Voucher', 'group' => 'finance', 'perm' => 'expenses.claim', 'paper' => 'a5', 'money' => true, 'signatures' => ['Requested by', 'Approved by', 'Received by (payee)'],
                'fields' => ['payee' => self::p('Pay to'), 'account' => self::p('Paid from', 'meta'), 'category' => self::p('Category', 'meta'), 'receipt' => self::p('Receipt reference', 'meta'), 'status' => self::p('Status', 'meta'), 'tax' => self::p('Tax included', 'total'), 'total' => self::p('Amount', 'total')],
                'tables' => ['lines' => self::cols('Details', ['description' => ['Description'], 'amount' => ['Amount', 'r']])]],
            'expense_voucher' => ['label' => 'Expense claim voucher', 'title' => 'Expense Voucher', 'group' => 'finance', 'perm' => 'expenses.claim', 'paper' => 'a5', 'money' => true, 'signatures' => ['Claimed by', 'Approved by', 'Paid by'],
                'fields' => ['claimant' => self::p('Claimant'), 'category' => self::p('Category', 'meta'), 'receipt' => self::p('Receipt reference', 'meta'), 'status' => self::p('Status', 'meta'), 'paid_on' => self::p('Paid on', 'meta'), 'tax' => self::p('Tax included', 'total'), 'total' => self::p('Amount', 'total')],
                'tables' => ['lines' => self::cols('Details', ['description' => ['Description'], 'amount' => ['Amount', 'r']])]],
            'journal_voucher' => ['label' => 'Journal voucher', 'title' => 'Journal Voucher', 'group' => 'finance', 'perm' => 'accounting.view', 'money' => false, 'signatures' => ['Prepared by', 'Approved by', 'Posted by'],
                'fields' => ['site' => self::p('Site', 'meta'), 'description' => self::p('Description', 'meta'), 'status' => self::p('Status', 'meta'), 'source' => self::p('Source', 'meta'), 'debit' => self::p('Total debit', 'total'), 'credit' => self::p('Total credit', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['account' => ['Account'], 'memo' => ['Memo'], 'debit' => ['Debit', 'r'], 'credit' => ['Credit', 'r']])]],

            'payslip' => ['label' => 'Payslip', 'title' => 'Payslip', 'group' => 'hr', 'perm' => 'payroll.view', 'paper' => 'a4', 'money' => false, 'signatures' => [],
                'fields' => ['employee' => self::p('Employee'), 'period' => self::p('Pay period', 'meta'), 'job' => self::p('Job title', 'meta'), 'run' => self::p('Payroll run', 'meta'), 'gross' => self::p('Gross pay', 'total'), 'deductions' => self::p('Total deductions', 'total'), 'net' => self::p('Net pay', 'total')],
                'tables' => ['earnings' => self::cols('Earnings', ['label' => ['Description'], 'amount' => ['Amount', 'r']]), 'deductions' => self::cols('Deductions', ['label' => ['Description'], 'amount' => ['Amount', 'r']])]],
            'rota' => ['label' => 'Rota (weekly roster)', 'title' => 'Weekly Rota', 'group' => 'hr', 'perm' => 'hr.view', 'orientation' => 'landscape', 'money' => false, 'signatures' => ['Prepared by', 'Approved by'],
                'fields' => ['site' => self::p('Site', 'meta'), 'week' => self::p('Week', 'meta')],
                'tables' => ['grid' => self::cols('Shifts', ['employee' => ['Employee'], 'job' => ['Job title'], 'd0' => ['Mon', 'c'], 'd1' => ['Tue', 'c'], 'd2' => ['Wed', 'c'], 'd3' => ['Thu', 'c'], 'd4' => ['Fri', 'c'], 'd5' => ['Sat', 'c'], 'd6' => ['Sun', 'c'], 'hours' => ['Hours', 'r']])]],

            'event_quote' => ['label' => 'Event quotation', 'title' => 'Quotation', 'group' => 'banqueting', 'perm' => 'bookings.view', 'money' => true, 'signatures' => ['Prepared by', 'Accepted by (customer)'],
                'fields' => ['customer' => self::p('Prepared for'), 'event' => self::p('Event', 'meta'), 'when' => self::p('Date and time', 'meta'), 'guests' => self::p('Guests', 'meta'), 'valid_until' => self::p('Valid until', 'meta'), 'subtotal' => self::p('Subtotal', 'total'), 'tax' => self::p('Tax', 'total'), 'total' => self::p('Total', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['description' => ['Description'], 'qty' => ['Qty', 'r'], 'unit_price' => ['Unit price', 'r'], 'amount' => ['Amount', 'r']])]],
            'event_invoice' => ['label' => 'Event invoice', 'title' => 'Invoice', 'group' => 'banqueting', 'perm' => 'bookings.view', 'money' => true, 'signatures' => [],
                'fields' => ['customer' => self::p('Bill to'), 'event' => self::p('Event', 'meta'), 'invoice_date' => self::p('Invoice date', 'meta'), 'guests' => self::p('Guests billed', 'meta'), 'subtotal' => self::p('Subtotal', 'total'), 'tax' => self::p('Tax', 'total'),
                    'total' => self::p('Total', 'total'), 'deposits' => self::p('Deposits applied', 'total'), 'account' => self::p('Charged to account', 'total'), 'balance' => self::p('Balance due', 'total')],
                'tables' => ['lines' => self::cols('Lines', ['description' => ['Description'], 'qty' => ['Qty', 'r'], 'unit_price' => ['Unit price', 'r'], 'amount' => ['Amount', 'r']])]],
            'ticket_order' => ['label' => 'Ticket order receipt', 'title' => 'Ticket Receipt', 'group' => 'banqueting', 'perm' => 'bookings.view', 'paper' => 'a5', 'money' => true, 'signatures' => [],
                'fields' => ['buyer' => self::p('Buyer'), 'event' => self::p('Event', 'meta'), 'method' => self::p('Paid by', 'meta'), 'reference' => self::p('Payment reference', 'meta'), 'status' => self::p('Status', 'meta'), 'total' => self::p('Total', 'total')],
                'tables' => ['lines' => self::cols('Tickets', ['description' => ['Ticket'], 'qty' => ['Qty', 'r'], 'amount' => ['Amount', 'r']])]],

            'till_shift' => ['label' => 'Till shift report', 'title' => 'Till Shift Report', 'group' => 'sales', 'perm' => 'shifts.view', 'paper' => 'a4', 'money' => true, 'signatures' => ['Cashier', 'Supervisor'],
                'fields' => ['site' => self::p('Site', 'meta'), 'cashier' => self::p('Cashier', 'meta'), 'opened' => self::p('Opened', 'meta'), 'closed' => self::p('Closed', 'meta'), 'status' => self::p('Status', 'meta'), 'variance' => self::p('Variance', 'total')],
                'tables' => ['cash' => self::cols('Cash count', ['label' => ['Line'], 'amount' => ['Amount', 'r']])]],
        ];
    }

    /** @return array<string, mixed> */
    public static function get(string $type): array
    {
        return self::all()[$type] ?? [];
    }

    public static function exists(string $type): bool
    {
        return isset(self::all()[$type]);
    }

    /** @return array<string, array{label: string, kind: string}> */
    public static function fields(string $type): array
    {
        return self::get($type)['fields'] ?? [];
    }

    /** @return array<string, array<string, array{label: string, align: string}>> table => column => meta */
    public static function columns(string $type): array
    {
        return collect(self::get($type)['tables'] ?? [])->map(fn ($t) => $t['cols'])->all();
    }
}
