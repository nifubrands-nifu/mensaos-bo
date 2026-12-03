<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\Setting;
use App\Services\Ops\HealthService;
use App\Services\Ops\ReconciliationService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 8: derived figures must reconcile to the records they come from, and the checks must notice when they do not. */
class ReconciliationTest extends TestCase
{
    private function h_result(string $key): array
    {
        return collect(app(ReconciliationService::class)->run()['checks'])->firstWhere('key', $key);
    }

    private function push(string $token, array $events)
    {
        return $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => $events], $this->bearer($token));
    }

    private function ev(string $id, string $type, array $payload): array
    {
        return ['event_id' => $id, 'type' => $type, 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => $payload];
    }

    public function test_an_empty_system_passes_every_check(): void
    {
        $r = app(ReconciliationService::class)->run();
        $this->assertSame('pass', $r['status'], json_encode(collect($r['checks'])->where('status', '!=', 'pass')->values()));
        $this->assertSame('pass', Setting::get('reconcile_last')['status']);
    }

    public function test_an_unbalanced_journal_and_a_one_sided_line_are_caught(): void
    {
        $acc = DB::table('gl_accounts')->insertGetId(['code' => '1000', 'name' => 'Cash', 'type' => 'asset', 'created_at' => now(), 'updated_at' => now()]);
        $e = DB::table('journal_entries')->insertGetId(['description' => 'Broken', 'status' => 'posted', 'entry_date' => now()->toDateString()]);
        DB::table('journal_lines')->insert([['journal_entry_id' => $e, 'gl_account_id' => $acc, 'debit_cents' => 1000, 'credit_cents' => 0], ['journal_entry_id' => $e, 'gl_account_id' => $acc, 'debit_cents' => 0, 'credit_cents' => 900]]);
        $this->assertSame('fail', $this->h_result('journal_balanced')['status']);
        $this->assertSame([(string) $e], array_map('strval', $this->h_result('journal_balanced')['examples']));
        $this->assertSame('fail', $this->h_result('trial_balance')['status']);
        $bad = DB::table('journal_lines')->insertGetId(['journal_entry_id' => $e, 'gl_account_id' => $acc, 'debit_cents' => 5, 'credit_cents' => 5]);
        $this->assertSame('fail', $this->h_result('journal_lines_one_sided')['status']);
        $empty = DB::table('journal_entries')->insertGetId(['description' => 'Empty', 'status' => 'posted', 'entry_date' => now()->toDateString()]);
        $this->assertContains($empty, $this->h_result('journal_not_empty')['examples']);
    }

    public function test_a_stock_balance_that_differs_from_its_ledger_is_caught(): void
    {
        [$site] = $this->site('STK');
        $item = DB::table('stock_items')->insertGetId(['code' => 'flour', 'name' => 'Flour', 'unit' => 'kg', 'created_at' => now(), 'updated_at' => now()]);
        $st = (int) (DB::table('storages')->where('site_id', $site->id)->where('code', 'MAIN')->value('id') ?: DB::table('storages')->insertGetId(['site_id' => $site->id, 'code' => 'MAIN', 'name' => 'Main', 'created_at' => now(), 'updated_at' => now()]));
        DB::table('stock_ledger')->insert(['site_id' => $site->id, 'storage_id' => $st, 'stock_item_id' => $item, 'qty' => 10, 'type' => 'receipt']);
        $this->assertSame('fail', $this->h_result('stock_balances_vs_ledger')['status']);            // ledger says 10, there is no balance row
        DB::table('stock_balances')->insert(['storage_id' => $st, 'stock_item_id' => $item, 'qty' => 10, 'avg_cost' => 0]);
        $this->assertSame('pass', $this->h_result('stock_balances_vs_ledger')['status']);
        DB::table('stock_balances')->update(['qty' => 9]);
        $this->assertSame('fail', $this->h_result('stock_balances_vs_ledger')['status']);
    }

    public function test_sales_reconcile_to_their_payments_and_tampering_is_caught(): void
    {
        [$site, $token] = $this->site('SAL');
        $this->push($token, [
            $this->ev('payment.succeeded:1', 'payment.succeeded', ['payment_id' => 1, 'order_id' => 5, 'amount_cents' => 1000, 'method' => 'cash']),
            $this->ev('order.closed:5', 'order.closed', ['order_id' => 5, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000]),
            $this->ev('refund.issued:1', 'refund.issued', ['refund_id' => 1, 'payment_id' => 1, 'amount_cents' => 250]),
        ])->assertOk();
        $this->assertSame('pass', $this->h_result('sale_payments_vs_sales')['status']);
        $this->assertSame('pass', $this->h_result('refunds_within_payments')['status']);
        Sale::query()->update(['paid_cents' => 1]);
        $this->assertSame('fail', $this->h_result('sale_payments_vs_sales')['status']);
        DB::table('sale_payments')->update(['refunded_cents' => 5000]);
        $this->assertSame('fail', $this->h_result('refunds_within_payments')['status']);
    }

    public function test_a_refund_that_arrives_before_its_payment_is_kept_and_counted_once(): void
    {
        [$site, $token] = $this->site('OOO');
        $refund = $this->ev('refund.issued:1', 'refund.issued', ['refund_id' => 1, 'payment_id' => 1, 'amount_cents' => 250]);
        $this->push($token, [$refund])->assertOk();                                               // the payment is not here yet
        $this->push($token, [
            $this->ev('payment.succeeded:1', 'payment.succeeded', ['payment_id' => 1, 'order_id' => 5, 'amount_cents' => 1000, 'method' => 'cash']),
            $this->ev('order.closed:5', 'order.closed', ['order_id' => 5, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000]),
        ])->assertOk();
        $this->assertSame(250, Sale::where('pos_order_id', 5)->value('refunded_cents'));
        $this->assertSame(1000, Sale::where('pos_order_id', 5)->value('paid_cents'));
        $this->push($token, [$refund])->assertOk()->assertJsonPath('duplicates.0', 'refund.issued:1');   // the same event again changes nothing
        $this->assertSame(250, Sale::where('pos_order_id', 5)->value('refunded_cents'));
        $this->push($token, [$this->ev('refund.issued:2', 'refund.issued', ['refund_id' => 2, 'payment_id' => 1, 'amount_cents' => 100])])->assertOk();
        $this->assertSame(350, Sale::where('pos_order_id', 5)->value('refunded_cents'));          // a second, different refund adds
        $this->assertSame('pass', $this->h_result('sale_payments_vs_sales')['status']);
    }

    public function test_receipts_and_negative_balances_are_checked(): void
    {
        [$site] = $this->site('PO1');
        $sup = DB::table('suppliers')->insertGetId(['name' => 'S', 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('stock_items')->insertGetId(['code' => 'x', 'name' => 'X', 'unit' => 'kg', 'created_at' => now(), 'updated_at' => now()]);
        $po = DB::table('purchase_orders')->insertGetId(['site_id' => $site->id, 'supplier_id' => $sup, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);
        $line = DB::table('purchase_order_lines')->insertGetId(['purchase_order_id' => $po, 'stock_item_id' => $item, 'qty' => 5, 'received_qty' => 7, 'unit_cost_cents' => 100]);
        $this->assertSame('warn', $this->h_result('po_over_received')['status']);
        $this->assertSame('warn', $this->h_result('po_receipts_vs_lines')['status']);
        $gc = DB::table('gift_cards')->insertGetId(['number' => 'GC1', 'currency' => 'KES', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('gift_card_ledger')->insert(['gift_card_id' => $gc, 'type' => 'redeem', 'amount_cents' => -500]);
        $this->assertSame('fail', $this->h_result('gift_cards_not_negative')['status']);
    }

    public function test_health_follows_the_last_reconciliation_and_the_page_runs_it(): void
    {
        $status = fn () => collect(app(HealthService::class)->report()['checks'])->firstWhere('key', 'data');
        $this->assertSame('warn', $status()['status']);                                          // never run
        $u = $this->user('owner');
        $this->actingAs($u)->post(route('ops.data.run'))->assertRedirect()->assertSessionHas('reconcile');
        $this->assertSame('ok', $status()['status']);
        Setting::put('reconcile_last', ['status' => 'fail', 'at' => now()->toIso8601String(), 'failed' => ['journal_balanced'], 'warned' => []]);
        $this->assertSame('fail', $status()['status']);
        $this->actingAs($u)->get(route('ops.data'))->assertOk()->assertSee('Data checks');
    }
}
