<?php

namespace Tests\Feature;

use App\Models\Dimension;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Services\AccountingService;
use App\Services\ChartService;
use App\Services\DimensionService;
use App\Services\FinanceReportService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Journal states, locked posted entries, replacement, line dimensions and the finance reports. */
class FinanceLedgerCoreTest extends TestCase
{
    private function lines(string $amount = '100.00'): array
    {
        return [['account' => '6100', 'debit' => $amount, 'credit' => ''], ['account' => '1900', 'debit' => '', 'credit' => $amount]];
    }

    public function test_draft_then_submit_posts_and_a_draft_does_not_count(): void
    {
        $acc = $this->user('accountant');
        $gl = app(AccountingService::class);
        $d = $gl->manual($acc, now()->toDateString(), 'Fuel', 'Receipt 12', $this->lines(), true);
        $this->assertSame('draft', $d->status);
        $this->assertSame(0, app(ChartService::class)->balanceCents(ChartService::byKey('expenses_general')));
        $gl->updateDraft($acc, $d, now()->toDateString(), 'Fuel and oil', 'Receipt 12', $this->lines('150.00'));
        $e = $gl->submit($acc, $d->fresh());
        $this->assertSame('posted', $e->status);
        $this->assertSame(15000, app(ChartService::class)->balanceCents(ChartService::byKey('expenses_general')));
        $this->assertNotNull($e->posted_at);
    }

    public function test_second_approver_and_separate_posting_step(): void
    {
        Setting::put('require_second_approver', 1);
        Setting::put('separate_posting_step', 1);
        $a = $this->user('accountant');
        $b = $this->user('accountant');
        $gl = app(AccountingService::class);
        $e = $gl->manual($a, now()->toDateString(), 'Rent', 'March', $this->lines());
        $this->assertSame('pending', $e->status);
        $gl->decide($b, $e, 'approve', null);
        $this->assertSame('approved', $e->fresh()->status);
        $this->assertSame(0, app(ChartService::class)->balanceCents(ChartService::byKey('expenses_general')));
        $gl->postApproved($b, $e->fresh());
        $this->assertSame('posted', $e->fresh()->status);
        $this->assertSame(10000, app(ChartService::class)->balanceCents(ChartService::byKey('expenses_general')));
    }

    public function test_posted_journals_cannot_be_edited_or_deleted(): void
    {
        $acc = $this->user('accountant');
        $e = app(AccountingService::class)->manual($acc, now()->toDateString(), 'Fuel', 'r', $this->lines());
        $this->assertSame('POSTED_LOCKED', $this->code(fn () => $e->update(['description' => 'Changed'])));
        $this->assertSame('POSTED_LOCKED', $this->code(fn () => $e->lines()->first()->update(['debit_cents' => 1])));
        $this->assertSame('POSTED_LOCKED', $this->code(fn () => $e->delete()));
        $this->assertSame('POSTED_LOCKED', $this->code(fn () => app(AccountingService::class)->updateDraft($acc, $e, now()->toDateString(), 'x', 'r', $this->lines())));
    }

    public function test_replace_reverses_and_posts_a_linked_correction(): void
    {
        $acc = $this->user('accountant');
        $gl = app(AccountingService::class);
        $e = $gl->manual($acc, now()->toDateString(), 'Fuel', 'r', $this->lines('100.00'));
        $res = $gl->replace($acc, $e, now()->toDateString(), 'Fuel (corrected)', 'Wrong amount', $this->lines('80.00'));
        $this->assertSame($e->id, $res['reversal']->reverses_id);
        $this->assertSame($e->id, $res['replacement']->fresh()->replaces_id);
        $this->assertSame(8000, app(ChartService::class)->balanceCents(ChartService::byKey('expenses_general')));
        $this->assertSame('reversed', $e->fresh()->state());
        $this->assertSame('BAD_STATE', $this->code(fn () => $gl->replace($acc, $e->fresh(), now()->toDateString(), 'x', 'r', $this->lines())));
    }

    public function test_lines_carry_dimensions_and_system_lines_get_company_and_outlet(): void
    {
        $acc = $this->user('accountant');
        [$site] = $this->site('AAA');
        $gl = app(AccountingService::class);
        $cc = Dimension::create(['kind' => 'cost_centre', 'code' => 'KIT', 'name' => 'Kitchen']);
        $lines = $this->lines();
        $lines[0]['cost_centre'] = $cc->id;
        $lines[0]['site'] = $site->id;
        $lines[0]['category'] = 'Food';
        $e = $gl->manual($acc, now()->toDateString(), 'Gas', 'r', $lines);
        $l = $e->lines()->orderBy('id')->first();
        $this->assertSame($cc->id, $l->cost_centre_id);
        $this->assertSame('Food', $l->category);
        $this->assertNotNull($l->company_id);
        $this->assertNotNull($l->outlet_id);
        $bad = $this->lines();
        $bad[0]['cost_centre'] = 99999;
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, now()->toDateString(), 'Gas', 'r', $bad)));
        $this->assertCount(1, Dimension::where('kind', 'company')->get());
        $this->assertSame($l->company_id, app(DimensionService::class)->company());
    }

    public function test_every_finance_report_runs_on_an_empty_ledger(): void
    {
        $acc = $this->user('accountant');
        foreach (array_keys(FinanceReportService::TYPES) as $type) {
            $res = app(FinanceReportService::class)->run($acc, $type, []);
            $this->assertArrayHasKey('columns', $res, $type);
            $this->assertIsArray($res['rows'], $type);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
    }

    public function test_every_finance_report_page_renders_with_its_tiles_and_charts(): void
    {
        $acc = $this->user('accountant');
        $this->actingAs($acc)->get(route('finreports.index'))->assertOk();
        foreach (array_keys(FinanceReportService::TYPES) as $type) {
            $this->actingAs($acc)->get(route('finreports.show', $type))->assertOk();
        }
    }

    public function test_reports_page_and_csv(): void
    {
        $acc = $this->user('accountant');
        $this->actingAs($acc)->get(route('finreports.index'))->assertOk()->assertSee('Daily sales report');
        $this->actingAs($acc)->get(route('finreports.show', 'journal_register'))->assertOk();
        $this->actingAs($acc)->get(route('finreports.show', 'daily_sales').'?csv=1')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->actingAs($acc)->get(route('accounting.dimensions'))->assertOk();
        $this->actingAs($acc)->get(route('accounting.new'))->assertOk()->assertSee('Save as draft');
    }

    public function test_journal_register_and_trial_by_dimension(): void
    {
        $acc = $this->user('accountant');
        $gl = app(AccountingService::class);
        $gl->manual($acc, now()->toDateString(), 'Gas', 'r', $this->lines());
        $gl->manual($acc, now()->toDateString(), 'Draft one', 'r', $this->lines(), true);
        $reg = app(FinanceReportService::class)->run($acc, 'journal_register', []);
        $this->assertCount(2, $reg['rows']);
        $states = collect($reg['rows'])->pluck('state')->all();
        $this->assertContains('Draft', $states);
        $un = app(FinanceReportService::class)->run($acc, 'unposted_journals', []);
        $this->assertCount(1, $un['rows']);
        $glr = app(FinanceReportService::class)->run($acc, 'general_ledger', []);
        $this->assertSame(0, end($glr['rows'])['close'], 'the books balance');
        $this->assertSame(10000, collect(app(FinanceReportService::class)->run($acc, 'expenses_by_branch', [])['rows'])->firstWhere('account', 'TOTAL')['amount']);
    }

    public function test_sales_reports_from_receipts(): void
    {
        $acc = $this->user('accountant');
        [$site] = $this->site('AAA');
        $day = now()->toDateString();
        foreach ([[1, 11000, 1000, 500, 0], [2, 5000, 500, 0, 600]] as [$n, $total, $tax, $fee, $disc]) {
            DB::table('sales')->insert(['site_id' => $site->id, 'pos_order_id' => $n, 'order_type' => 'dine_in', 'status' => 'closed', 'waiter' => 'Amina', 'guests' => 2, 'closed_at' => now(), 'business_date' => $day, 'subtotal_cents' => $total, 'discount_cents' => $disc,
                'fee_cents' => $fee, 'tax_cents' => $tax, 'total_cents' => $total, 'paid_cents' => $total, 'refunded_cents' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sale_payments')->insert(['site_id' => $site->id, 'pos_payment_id' => $n, 'pos_order_id' => $n, 'method' => $n === 1 ? 'cash' : 'card', 'amount_cents' => $total, 'refunded_cents' => 0]);
        }
        $svc = app(FinanceReportService::class);
        $daily = $svc->run($acc, 'daily_sales', []);
        $row = $daily['rows'][0];
        $this->assertSame(2, $row['receipts']);
        $this->assertSame(16000, $row['total']);
        $this->assertSame(16000 - 1500 - 500, $row['net']);
        $this->assertSame(8000, $row['avg']);
        $pay = collect($svc->run($acc, 'revenue_by_payment', [])['rows']);
        $this->assertSame(11000, $pay->firstWhere('method', 'Cash')['net']);
        $this->assertSame(5000, $pay->firstWhere('method', 'Card')['net']);
        $w = $svc->run($acc, 'sales_by_waiter', [])['rows'];
        $this->assertSame('Amina', $w[0]['waiter']);
        $this->assertSame(600, $svc->run($acc, 'discounts', [])['rows'][0]['discounts']);
        $rec = $svc->run($acc, 'sales_reconciliation', [])['rows'][0];
        $this->assertSame('Not posted', $rec['status']);
        $this->assertSame(500, collect($svc->run($acc, 'service_charge', [])['rows'])->firstWhere('branch', 'TOTAL')['service']);
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (\Illuminate\Validation\ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }
}
