<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Services\Ingestor;
use App\Services\Reports\DemoSalesService;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportsHubTest extends TestCase
{
    use RefreshDatabase;

    private function sale(Site $s, int $id, string $at, int $total, string $waiter = 'James', string $method = 'cash', array $extra = []): array
    {
        $t = Carbon::parse($at)->utc()->toIso8601String();

        return [
            ['event_id' => "o$id".$s->id, 'type' => 'order.closed', 'occurred_at' => $t, 'payload' => $extra + ['order_id' => $id, 'order_type' => 'dine_in', 'waiter' => $waiter, 'closed_at' => $t, 'currency' => 'KES', 'guests' => 2, 'subtotal_cents' => $total, 'total_cents' => $total, 'tax_cents' => 0,
                'lines' => [['name' => 'Burger', 'category' => 'Mains', 'qty' => 1, 'unit_price_cents' => $total, 'total_cents' => $total]]]],
            ['event_id' => "p$id".$s->id, 'type' => 'payment.succeeded', 'occurred_at' => $t, 'payload' => ['payment_id' => $id, 'order_id' => $id, 'method' => $method, 'tender_label' => ucfirst($method), 'amount_cents' => $total, 'paid_at' => $t]],
        ];
    }

    private function load(Site $s, array ...$groups): void
    {
        app(Ingestor::class)->ingest($s, 'T1', array_merge(...$groups));
    }

    public function test_every_report_builds_on_demo_data_and_returns_the_common_shape(): void
    {
        $u = $this->user('owner');
        [$a] = $this->site('A', 'Africa/Nairobi');
        [$b] = $this->site('B', 'Africa/Nairobi');
        $d = app(DemoSalesService::class);
        $d->run($a, 1, 6);
        $d->run($b, 2, 6);
        $f = ReportFilters::fromRequest($u, ['from' => now()->subDays(5)->toDateString(), 'to' => now()->toDateString()]);
        $engine = app(ReportEngine::class);
        foreach (array_keys(ReportEngine::catalog()) as $key) {
            $r = $engine->build($key, $f);
            foreach (['title', 'kpis', 'charts', 'tables', 'notes', 'empty', 'scope'] as $k) {
                $this->assertArrayHasKey($k, $r, "$key lacks $k");
            }
            in_array($key, ['attendance', 'complimentary_detail', 'house_accounts_detail'], true) || $this->assertFalse($r['empty'], "$key should not be empty with demo data");
            foreach ($r['charts'] as $c) {
                foreach ($c['series'] as $s) {
                    $this->assertCount(count($c['labels']), $s['data'], "$key chart {$c['id']} labels and data differ");
                }
            }
        }
    }

    public function test_the_figures_add_up_and_refunds_come_off_the_net(): void
    {
        $u = $this->user('owner');
        [$s] = $this->site('A');
        $today = now()->utc()->setTime(12, 0)->toDateTimeString();
        $this->load($s, $this->sale($s, 1, $today, 10000), $this->sale($s, 2, $today, 5000, 'Lily', 'card'),
            [['event_id' => 'r1', 'type' => 'refund.issued', 'occurred_at' => $today, 'payload' => ['refund_id' => 1, 'payment_id' => 2, 'order_id' => 2, 'amount_cents' => 1000]]]);
        $f = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $o = app(ReportEngine::class)->build('overview', $f);
        $k = collect($o['kpis'])->keyBy('label');
        $this->assertSame(14000, $k['Net revenue']['value']);
        $this->assertSame(2, $k['Orders']['value']);
        $this->assertSame(1000, $k['Refunded']['value']);
        $pay = app(ReportEngine::class)->build('revenue_by_type', $f);
        $rows = collect($pay['tables'][0]['rows'])->keyBy('name');
        $this->assertEquals(100.0, $rows['Cash']['net']);
        $this->assertEquals(40.0, $rows['Card']['net']);
        $w = app(ReportEngine::class)->build('revenue_by_waiter', $f);
        $this->assertSame(['James', 'Lily'], array_column($w['tables'][0]['rows'], 'name'));
    }

    public function test_the_previous_period_comparison_shows_growth(): void
    {
        $u = $this->user('owner');
        [$s] = $this->site('A');
        $this->load($s, $this->sale($s, 1, now()->subDay()->utc()->setTime(12, 0)->toDateTimeString(), 10000), $this->sale($s, 2, now()->utc()->setTime(12, 0)->toDateTimeString(), 15000));
        $f = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $k = collect(app(ReportEngine::class)->build('overview', $f)['kpis'])->keyBy('label');
        $this->assertSame(50.0, $k['Net revenue']['delta']);
        $f2 = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'compare' => '0']);
        $this->assertNull(collect(app(ReportEngine::class)->build('overview', $f2)['kpis'])->firstWhere('label', 'Net revenue')['delta']);
    }

    public function test_hours_follow_the_sites_own_time(): void
    {
        $u = $this->user('owner');
        [$s] = $this->site('A', 'Africa/Nairobi');
        $this->load($s, $this->sale($s, 1, now()->utc()->setTime(9, 30)->toDateTimeString(), 10000));   // 09:30 UTC = 12:30 Nairobi
        $f = ReportFilters::fromRequest($u, ['from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]);
        $r = app(ReportEngine::class)->build('revenue_per_hour', $f);
        $this->assertSame('12:00', $r['tables'][0]['rows'][0]['hour']);
    }

    public function test_a_person_only_sees_their_own_sites(): void
    {
        [$a] = $this->site('A');
        [$b] = $this->site('B');
        $u = $this->user('manager', ['all_sites' => false]);
        $u->sites()->attach($a->id);
        $t = now()->utc()->setTime(12, 0)->toDateTimeString();
        $this->load($a, $this->sale($a, 1, $t, 10000));
        $this->load($b, $this->sale($b, 1, $t, 99900));
        $f = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString(), 'site_id' => $b->id]);
        $this->assertSame([$a->id], $f->siteIds);
        $k = collect(app(ReportEngine::class)->build('overview', $f)['kpis'])->keyBy('label');
        $this->assertSame(10000, $k['Net revenue']['value']);
    }

    public function test_pages_need_the_right_permission_and_exports_are_audited(): void
    {
        [$s] = $this->site('A');
        $t = now()->utc()->setTime(12, 0)->toDateTimeString();
        $this->load($s, $this->sale($s, 1, $t, 10000));
        $this->get(route('reports.index'))->assertRedirect();
        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->get(route('reports.index'))->assertOk()->assertSee('Analytics dashboard');
        $this->actingAs($viewer)->get(route('reports.show', 'item_sales'))->assertOk()->assertSee('Burger');
        $this->actingAs($viewer)->get(route('reports.export', ['revenue_by_type', 'csv']))->assertForbidden();
        $this->actingAs($viewer)->get(route('reports.show', 'nope'))->assertNotFound();
        $acc = $this->user('accountant');
        $res = $this->actingAs($acc)->get(route('reports.export', ['daily_summary', 'csv']).'?from='.now()->toDateString().'&to='.now()->toDateString());
        $res->assertOk();
        $this->assertStringContainsString('Daily summary', $res->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $res->streamedContent() : $res->getContent());
        $this->assertDatabaseHas('audit_log', ['action' => 'report.exported', 'entity_id' => 'daily_summary']);
    }

    public function test_exports_neutralise_formulas_and_excel_is_a_zip(): void
    {
        $r = ['title' => 'T', 'scope' => ['label' => 'x'], 'generated_at' => 'now', 'kpis' => [], 'tables' => [['title' => 'Names', 'columns' => [['key' => 'n', 'label' => 'Name', 'type' => 'text']], 'rows' => [['n' => '=HYPERLINK("http://x")'], ['n' => 'Ann']], 'totals' => null, 'note' => null]]];
        $this->assertStringContainsString("'=HYPERLINK", ReportExporter::csv($r));
        if (ReportExporter::excelAvailable()) {
            $p = ReportExporter::xlsx($r);
            $this->assertSame('PK', substr(file_get_contents($p), 0, 2));
            @unlink($p);
        }
    }

    public function test_demo_data_can_be_removed_without_touching_real_sales(): void
    {
        [$s] = $this->site('A');
        $t = now()->utc()->setTime(12, 0)->toDateTimeString();
        $this->load($s, $this->sale($s, 1, $t, 10000));
        $d = app(DemoSalesService::class);
        $d->run($s, 1, 3);
        $this->assertGreaterThan(1, \App\Models\Sale::count());
        $d->wipe();
        $this->assertSame(1, \App\Models\Sale::count());
        $this->assertSame(1, \App\Models\SalePayment::count());
    }

    public function test_the_demo_command_creates_demo_sites_when_there_are_none(): void
    {
        $this->artisan('demo:sales', ['--days' => 2])->assertSuccessful();
        $this->assertSame(2, Site::where('code', 'like', 'DEMO-%')->count());
        $this->assertGreaterThan(0, \App\Models\Sale::count());
    }

    public function test_tips_writeoffs_staff_meals_chefs_and_fiscal_receipts_reach_their_reports(): void
    {
        $u = $this->user('owner');
        [$s] = $this->site('A');
        $now = now()->utc()->setTime(12, 0);
        $t = $now->toIso8601String();
        $this->load($s, $this->sale($s, 1, $now->toDateTimeString(), 10000), [
            ['event_id' => 'c1', 'type' => 'tip.cancelled', 'occurred_at' => $t, 'payload' => ['tip_id' => 7, 'voided_at' => $t, 'reason' => 'twice']],   // arrives before the tip
            ['event_id' => 't7', 'type' => 'tip.recorded', 'occurred_at' => $t, 'payload' => ['tip_id' => 7, 'kind' => 'tip', 'amount_cents' => 500, 'currency' => 'KES', 'method' => 'cash', 'tender_label' => 'Cash', 'waiter' => 'James', 'at' => $t]],
            ['event_id' => 't8', 'type' => 'tip.recorded', 'occurred_at' => $t, 'payload' => ['tip_id' => 8, 'kind' => 'tip', 'amount_cents' => 700, 'currency' => 'KES', 'method' => 'card', 'tender_label' => 'Card', 'waiter' => 'James', 'at' => $t]],
            ['event_id' => 't9', 'type' => 'tip.recorded', 'occurred_at' => $t, 'payload' => ['tip_id' => 9, 'kind' => 'charity', 'amount_cents' => 300, 'currency' => 'KES', 'method' => 'card', 'tender_label' => 'Card', 'at' => $t]],
            ['event_id' => 'w1', 'type' => 'writeoff.recorded', 'occurred_at' => $t, 'payload' => ['line_id' => 5, 'order_id' => 1, 'item' => 'Burger', 'qty' => 1, 'value_cents' => 1200, 'reason' => 'Spoiled', 'bearer_type' => 'employee', 'bearer' => 'Eugene', 'at' => $t]],
            ['event_id' => 'w2', 'type' => 'writeoff.recorded', 'occurred_at' => $t, 'payload' => ['line_id' => 6, 'order_id' => 1, 'item' => 'Burger', 'qty' => 2, 'value_cents' => 2400, 'reason' => 'Quality', 'bearer_type' => 'house', 'at' => $t]],
            ['event_id' => 'k1', 'type' => 'kitchen.prepared', 'occurred_at' => $t, 'payload' => ['line_id' => 5, 'chef' => 'Chef A', 'item' => 'Burger', 'qty' => 1, 'cooking_at' => $now->copy()->subMinutes(10)->toIso8601String(), 'ready_at' => $t]],
            ['event_id' => 'f2', 'type' => 'fiscal.receipt', 'occurred_at' => $t, 'payload' => ['receipt_id' => 1, 'order_id' => 1, 'status' => 'submitted', 'at' => $now->copy()->addMinutes(5)->toIso8601String(), 'created_at' => $t]],
            ['event_id' => 'f1', 'type' => 'fiscal.receipt', 'occurred_at' => $t, 'payload' => ['receipt_id' => 1, 'order_id' => 1, 'status' => 'failed', 'at' => $now->copy()->addMinute()->toIso8601String(), 'created_at' => $t]],   // older, late: must not undo
        ]);
        $f = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $e = app(ReportEngine::class);
        $k = fn ($key) => collect($e->build($key, $f)['kpis'])->keyBy('label');
        $this->assertSame(700, $k('tips')['Tips']['value']);                  // the cancelled one is out
        $this->assertSame(300, $k('tips')['Charitable contributions']['value']);
        $this->assertSame(3600, $k('written_off')['Written off']['value']);
        $this->assertSame(1200, $k('staff_meals')['Meals value']['value']);
        $this->assertSame(1, $k('chef_production')['Items prepared']['value']);
        $this->assertSame(1, $k('cash_roll')['Sent']['value']);
        $this->assertSame(0, $k('cash_roll')['Waiting or failed']['value']);
        $c = $e->build('consumption', $f);
        $this->assertEquals(3, $c['kpis'][2]['value']);                       // 3 units written off
        $this->assertSame([], ReportEngine::POS_ONLY);
    }
}
