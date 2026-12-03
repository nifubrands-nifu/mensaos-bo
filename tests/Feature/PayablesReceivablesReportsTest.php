<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\FinanceReportService;
use App\Services\PayablesReportService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Accounts payable, procurement and receivables reports. */
class PayablesReceivablesReportsTest extends TestCase
{
    private function svc(): FinanceReportService
    {
        return app(FinanceReportService::class);
    }

    private function invoice(int $siteId, int $supplierId, int $poId, string $no, string $status, int $cents, string $date, string $due, ?array $ex = null): int
    {
        return DB::table('supplier_invoices')->insertGetId(['supplier_id' => $supplierId, 'purchase_order_id' => $poId, 'site_id' => $siteId, 'invoice_no' => $no, 'invoice_date' => $date, 'due_date' => $due, 'stated_total_cents' => $cents, 'lines_total_cents' => $cents,
            'status' => $status, 'exceptions' => $ex ? json_encode($ex) : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_every_payables_and_receivables_report_runs_on_empty_data(): void
    {
        $acc = $this->user('accountant');
        foreach (array_keys(PayablesReportService::TYPES) as $type) {
            $res = $this->svc()->run($acc, $type, []);
            $this->assertArrayHasKey('columns', $res, $type);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
    }

    public function test_ap_ageing_duplicates_and_discrepancies(): void
    {
        $acc = $this->user('accountant');
        [$site] = $this->site('AAA');
        $sup = DB::table('suppliers')->insertGetId(['name' => 'Fresh Foods', 'payment_terms_days' => 30, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $po = DB::table('purchase_orders')->insertGetId(['number' => 'PO-1', 'site_id' => $site->id, 'supplier_id' => $sup, 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        $this->invoice($site->id, $sup, $po, 'INV-001', 'approved', 50000, now()->subDays(60)->toDateString(), now()->subDays(40)->toDateString());
        $this->invoice($site->id, $sup, $po, 'INV-002', 'approved', 30000, now()->subDays(5)->toDateString(), now()->addDays(25)->toDateString());
        $this->invoice($site->id, $sup, $po, 'inv 001', 'entered', 50000, now()->subDays(2)->toDateString(), now()->addDays(28)->toDateString(), ['Chicken: invoiced 100 but only 90 received and not yet invoiced.']);
        $age = collect($this->svc()->run($acc, 'ap_ageing', [])['rows'])->firstWhere('supplier', 'Fresh Foods');
        $this->assertSame(50000, $age['d31_60']);
        $this->assertSame(30000, $age['current']);
        $this->assertSame(80000, $age['total']);
        $dup = $this->svc()->run($acc, 'duplicate_invoices', [])['rows'];
        $this->assertNotEmpty($dup);
        $this->assertStringContainsString('Same invoice number', $dup[0]['why']);
        $dis = $this->svc()->run($acc, 'invoice_discrepancy', [])['rows'];
        $this->assertCount(1, $dis);
        $this->assertStringContainsString('only 90 received', $dis[0]['finding']);
        $up = $this->svc()->run($acc, 'upcoming_payments', ['days' => 30])['rows'];
        $this->assertSame('Overdue', $up[0]['when']);
        $bal = collect($this->svc()->run($acc, 'supplier_balances', [])['rows'])->firstWhere('supplier', 'Fresh Foods');
        $this->assertSame(80000, $bal['approved']);
        $this->assertSame(50000, $bal['entered']);
    }

    public function test_bad_debt_provision_uses_the_rates(): void
    {
        $acc = $this->user('accountant');
        Setting::put('bad_debt_rates', '0,10,10,10,100');
        $cust = DB::table('customers')->insertGetId(['display_name' => 'Acme Ltd', 'type' => 'company', 'status' => 'active', 'source' => 'staff', 'created_at' => now(), 'updated_at' => now()]);
        $ca = DB::table('corporate_accounts')->insertGetId(['customer_id' => $cust, 'status' => 'active', 'credit_limit_cents' => 100000, 'terms_days' => 30, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customer_ledger')->insert(['corporate_account_id' => $ca, 'type' => 'charge', 'amount_cents' => 40000, 'business_date' => now()->subDays(200)->toDateString(), 'created_at' => now()]);
        DB::table('customer_ledger')->insert(['corporate_account_id' => $ca, 'type' => 'charge', 'amount_cents' => 20000, 'business_date' => now()->subDays(10)->toDateString(), 'created_at' => now()]);
        $rows = collect($this->svc()->run($acc, 'bad_debt_provision', [])['rows']);
        $r = $rows->firstWhere('account', 'Acme Ltd');
        $this->assertSame(40000, $r['d90_plus']);
        $this->assertSame(40000, $r['provision']);
        $this->assertSame(60000, $r['owed']);
        $rev = $this->svc()->run($acc, 'credit_limit_review', [])['rows'];
        $this->assertStringContainsString('more than 90 days late', $rev[0]['why']);
        $this->assertSame(60000, $this->svc()->run($acc, 'customer_balances', [])['rows'][0]['balance']);
    }
}
