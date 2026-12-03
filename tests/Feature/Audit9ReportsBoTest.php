<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Services\Ingestor;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Audit area 9: a terminal resending the same events must not inflate any figure. */
class Audit9ReportsBoTest extends TestCase
{
    use RefreshDatabase;

    private function events(): array
    {
        $t = Carbon::now()->utc()->setTime(12, 0)->toIso8601String();

        return [
            ['event_id' => 'dup-o1', 'type' => 'order.closed', 'occurred_at' => $t, 'payload' => ['order_id' => 1, 'order_type' => 'dine_in', 'waiter' => 'James', 'closed_at' => $t, 'currency' => 'KES', 'guests' => 2, 'subtotal_cents' => 10000, 'total_cents' => 10000, 'tax_cents' => 0,
                'lines' => [['name' => 'Burger', 'category' => 'Mains', 'qty' => 1, 'unit_price_cents' => 10000, 'total_cents' => 10000]]]],
            ['event_id' => 'dup-p1', 'type' => 'payment.succeeded', 'occurred_at' => $t, 'payload' => ['payment_id' => 1, 'order_id' => 1, 'method' => 'cash', 'tender_label' => 'Cash', 'amount_cents' => 10000, 'paid_at' => $t]],
        ];
    }

    public function test_replayed_events_do_not_double_count(): void
    {
        $u = $this->user('owner');
        [$s] = $this->site('A');
        $ing = app(Ingestor::class);
        $first = $ing->ingest($s, 'T1', $this->events());
        $this->assertSame([], $first['rejected'], 'the first send was refused: '.json_encode($first['rejected']));
        $ing->ingest($s, 'T1', $this->events());

        $f = ReportFilters::fromRequest($u, ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $k = collect(app(ReportEngine::class)->build('overview', $f)['kpis'])->keyBy('label');
        $dbg = 'sales='.json_encode(\Illuminate\Support\Facades\DB::table('sales')->get(['site_id', 'status', 'currency', 'business_date', 'closed_at', 'total_cents', 'refunded_cents'])).' filter='.json_encode(['sites' => $f->siteIds, 'from' => $f->from, 'to' => $f->to, 'cur' => $f->currency]).' tz='.config('app.timezone');
        $this->assertSame(10000, $k['Net revenue']['value'], $dbg);
        $this->assertSame(1, $k['Orders']['value']);
    }
}
