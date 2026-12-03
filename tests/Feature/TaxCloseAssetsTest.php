<?php

namespace Tests\Feature;

use App\Models\FixedAsset;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\TaxCode;
use App\Services\ChartService;
use App\Services\CloseService;
use App\Services\EtimsService;
use App\Services\FinanceReportService;
use App\Services\TaxReportService;
use App\Services\TaxService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tax codes and stamping, eTIMS, depreciation, accruals and prepayments, and the close checklist. */
class TaxCloseAssetsTest extends TestCase
{
    private function invoice(Supplier $s, int $site, int $cents, string $status = 'approved'): SupplierInvoice
    {
        $po = DB::table('purchase_orders')->insertGetId(['supplier_id' => $s->id, 'site_id' => $site, 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('supplier_invoices')->insertGetId(['supplier_id' => $s->id, 'purchase_order_id' => $po, 'site_id' => $site, 'invoice_no' => 'INV-'.random_int(1000, 9999), 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'stated_total_cents' => $cents, 'lines_total_cents' => $cents, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return SupplierInvoice::find($id);
    }

    public function test_vat_is_taken_out_of_the_total_and_withholding_follows_the_supplier(): void
    {
        $tax = app(TaxService::class);
        $tax->seed();
        [$site] = $this->site('TAX');
        $s = Supplier::create(['name' => 'Acme', 'payment_terms_days' => 0, 'price_control' => 'off', 'is_active' => true, 'wht_code_id' => TaxCode::where('code', 'WHT5')->value('id')]);
        $inv = $tax->stampInvoice($this->invoice($s, $site->id, 11600));
        $this->assertSame(10000, (int) $inv->taxable_cents);
        $this->assertSame(1600, (int) $inv->tax_cents);
        $this->assertSame(500, (int) $inv->wht_cents);
        $x = Supplier::create(['name' => 'Exempt Co', 'payment_terms_days' => 0, 'price_control' => 'off', 'is_active' => true, 'vat_exempt' => true]);
        $e = $tax->stampInvoice($this->invoice($x, $site->id, 5000));
        $this->assertSame(0, (int) $e->tax_cents);
    }

    public function test_every_tax_report_runs_and_vat_return_adds_up(): void
    {
        $acc = $this->user('accountant');
        app(TaxService::class)->seed();
        [$site] = $this->site('TX2');
        $s = Supplier::create(['name' => 'Acme', 'payment_terms_days' => 0, 'price_control' => 'off', 'is_active' => true]);
        app(TaxService::class)->stampInvoice($this->invoice($s, $site->id, 11600));
        foreach (array_keys(TaxReportService::TYPES) as $type) {
            $res = app(FinanceReportService::class)->run($acc, $type, []);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
        $r = app(FinanceReportService::class)->run($acc, 'vat_return', []);
        $this->assertSame(1600, $r['rows'][3]['tax']);
        $this->assertSame(-1600, $r['rows'][4]['tax']);
    }

    public function test_etims_submission_records_acceptance_and_refusal(): void
    {
        $acc = $this->user('accountant');
        $tax = app(TaxService::class);
        $tax->seed();
        [$site] = $this->site('ET1');
        $svc = app(EtimsService::class);
        $svc->saveSettings($acc, ['etims_enabled' => 1, 'etims_url' => 'https://etims.test/api', 'etims_tin' => 'P051234567X', 'etims_item_class' => '5059690800', 'etims_cmc_key' => 'secret']);
        $s = Supplier::create(['name' => 'Acme', 'payment_terms_days' => 0, 'price_control' => 'off', 'is_active' => true, 'tax_pin' => 'A123456789Z']);
        $inv = $tax->stampInvoice($this->invoice($s, $site->id, 11600));
        Http::fake(['etims.test/*' => Http::sequence()->push(['resultCd' => '001', 'resultMsg' => 'Bad request'], 200)->push(['resultCd' => '000', 'resultMsg' => 'OK', 'data' => ['rcptNo' => 77, 'sdcId' => 'SDC1']], 200)]);
        $this->assertSame('rejected', $svc->submit($acc, $inv)->status);
        $ok = $svc->submit($acc, $inv->fresh());
        $this->assertSame('accepted', $ok->status);
        $this->assertSame(2, (int) $ok->attempts);
        $this->assertSame('accepted', $svc->submit($acc, $inv->fresh())->status);   // not sent a third time
        Http::assertSentCount(2);
    }

    public function test_etims_needs_a_supplier_pin_and_an_approved_invoice(): void
    {
        $acc = $this->user('accountant');
        app(TaxService::class)->seed();
        [$site] = $this->site('ET2');
        $svc = app(EtimsService::class);
        $svc->saveSettings($acc, ['etims_enabled' => 1, 'etims_url' => 'https://etims.test/api', 'etims_tin' => 'P051234567X', 'etims_item_class' => '5059690800']);
        $s = Supplier::create(['name' => 'NoPin', 'payment_terms_days' => 0, 'price_control' => 'off', 'is_active' => true]);
        $this->assertSame('BAD_STATE', $this->codeOf(fn () => $svc->submit($acc, $this->invoice($s, $site->id, 1000))));
        $this->assertSame('BAD_STATE', $this->codeOf(fn () => $svc->submit($acc, $this->invoice($s, $site->id, 1000, 'entered'))));
    }

    public function test_depreciation_is_straight_line_idempotent_and_stops_at_residual(): void
    {
        $acc = $this->user('accountant');
        $close = app(CloseService::class);
        $a = $close->saveAsset($acc, ['tag' => 'OVEN1', 'name' => 'Oven', 'acquired_on' => now()->subMonths(3)->startOfMonth()->toDateString(), 'cost' => '1200.00', 'residual' => '0', 'life_months' => 12,
            'asset_account_id' => ChartService::byKey('plant_equipment')->id, 'accum_account_id' => ChartService::byKey('accumulated_depreciation')->id, 'expense_account_id' => ChartService::byKey('depreciation')->id]);
        $p = now()->subMonths(2)->format('Y-m');
        $this->assertSame(1, $close->runDepreciation($acc, $p)['posted']);
        $this->assertSame(0, $close->runDepreciation($acc, $p)['posted']);     // same month again: nothing
        $this->assertSame(10000, app(ChartService::class)->balanceCents(ChartService::byKey('depreciation')));
        $this->assertSame(10000, $close->depreciationFor($a, now()->subMonth()->format('Y-m')));
        $this->assertSame(0, $close->depreciationFor($a, now()->subMonths(5)->format('Y-m')));   // before it was bought
    }

    public function test_prepayment_spreads_and_accrual_reverses_next_month(): void
    {
        $acc = $this->user('accountant');
        $close = app(CloseService::class);
        $m1 = now()->subMonths(3)->format('Y-m');
        $m2 = now()->subMonths(2)->format('Y-m');
        $pre = $close->saveDeferral($acc, ['kind' => 'prepayment', 'description' => 'Insurance', 'total' => '1000.00', 'start_period' => $m1, 'months' => 3, 'expense_account_id' => ChartService::byKey('expenses_general')->id, 'balance_account_id' => ChartService::byKey('plant_equipment')->id]);
        $this->assertSame(33333, $close->deferralFor($pre, $m1));
        $this->assertSame(33334, $close->deferralFor($pre, now()->subMonth()->format('Y-m')));   // the last month takes the rounding
        $acr = $close->saveDeferral($acc, ['kind' => 'accrual', 'description' => 'Power', 'total' => '200.00', 'start_period' => $m1, 'expense_account_id' => ChartService::byKey('expenses_general')->id, 'balance_account_id' => ChartService::byKey('accrued_expenses')->id]);
        $this->assertSame(20000, $close->deferralFor($acr, $m1));
        $this->assertSame(-20000, $close->deferralFor($acr, $m2));
        $this->assertSame(2, $close->runDeferrals($acc, $m1)['posted']);
        $this->assertSame(0, $close->runDeferrals($acc, $m1)['posted']);
        $this->assertSame(2, $close->runDeferrals($acc, $m2)['posted']);        // prepayment month 2 and the accrual reversal
    }

    public function test_close_checklist_blocks_when_required(): void
    {
        $acc = $this->user('accountant');
        $close = app(CloseService::class);
        $p = now()->subMonths(2)->format('Y-m');
        $manual = array_keys(CloseService::MANUAL);
        $rows = collect($close->checklist($acc, $p))->keyBy('key');
        foreach ($manual as $k) {
            $this->assertFalse($rows[$k]['done']);
        }
        Setting::put('close_requires_checklist', 1);
        $this->assertSame('BAD_STATE', $this->codeOf(fn () => app(\App\Services\AccountingService::class)->close($acc, $p, null)));
        foreach ($close->checklist($acc, $p) as $row) {        // sign every open item (a failing automatic one needs a note)
            if (! $row['done']) {
                $close->signOff($acc, $p, $row['key'], 'done', 'Reviewed');
            }
        }
        $this->assertSame('closed', app(\App\Services\AccountingService::class)->close($acc, $p, null)->status);
    }

    public function test_a_failing_automatic_check_needs_a_reason_to_sign_over(): void
    {
        $acc = $this->user('accountant');
        $close = app(CloseService::class);
        $p = now()->subMonths(2)->format('Y-m');
        app(\App\Services\AccountingService::class)->manual($acc, $p.'-10', 'Stuck', 'r', [['account' => '6100', 'debit' => '10.00', 'credit' => ''], ['account' => '1900', 'debit' => '', 'credit' => '10.00']], true);
        $row = collect($close->checklist($acc, $p))->firstWhere('key', 'journals');
        $this->assertFalse($row['ok']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $close->signOff($acc, $p, 'journals', 'done', '');
    }

    private function codeOf(callable $fn): ?string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        }

        return null;
    }
}
