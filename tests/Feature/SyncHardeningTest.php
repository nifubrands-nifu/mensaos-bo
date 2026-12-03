<?php

namespace Tests\Feature;

use App\Models\PosEvent;
use App\Models\Sale;
use App\Models\SalePayment;
use Tests\TestCase;

/** Phase 8: the sync endpoint under replay, disorder, hostile input and a flood. The Back Office must never lose, double count or crash. */
class SyncHardeningTest extends TestCase
{
    private function ev(string $id, string $type, array $payload, string $at = '2026-11-02T10:00:00Z'): array
    {
        return ['event_id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $payload];
    }

    private function push(string $token, array $events, string $terminal = 'T1')
    {
        return $this->postJson('/api/v1/sync/events', ['terminal' => $terminal, 'events' => $events], $this->bearer($token));
    }

    private function order(int $n): array
    {
        return [
            $this->ev("payment.succeeded:$n", 'payment.succeeded', ['payment_id' => $n, 'order_id' => $n, 'method' => 'cash', 'amount_cents' => 1000 + $n]),
            $this->ev("order.closed:$n", 'order.closed', ['order_id' => $n, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000 + $n, 'lines' => [['name' => 'Tea', 'qty' => 1, 'unit_price_cents' => 1000 + $n, 'total_cents' => 1000 + $n]]]),
        ];
    }

    public function test_replaying_the_same_batch_many_times_changes_nothing(): void
    {
        [$site, $token] = $this->site('REP');
        $batch = array_merge($this->order(1), $this->order(2), $this->order(3));
        $this->push($token, $batch)->assertOk()->assertJsonCount(6, 'accepted');
        $before = [Sale::count(), SalePayment::count(), PosEvent::count(), Sale::sum('paid_cents'), Sale::sum('total_cents')];
        for ($i = 0; $i < 3; $i++) {
            $this->push($token, $batch)->assertOk()->assertJsonCount(0, 'accepted')->assertJsonCount(6, 'duplicates');
        }
        $this->assertSame($before, [Sale::count(), SalePayment::count(), PosEvent::count(), Sale::sum('paid_cents'), Sale::sum('total_cents')]);
    }

    public function test_the_same_event_twice_inside_one_batch_counts_once(): void
    {
        [$site, $token] = $this->site('DUP');
        [$pay, $closed] = $this->order(1);
        $this->push($token, [$pay, $pay, $closed, $closed])->assertOk();
        $this->assertSame(1, SalePayment::count());
        $this->assertSame(1, Sale::count());
        $this->assertSame(1001, (int) Sale::value('paid_cents'));
    }

    public function test_any_order_of_arrival_gives_the_same_result(): void
    {
        $events = array_merge($this->order(1), [$this->ev('refund.issued:1', 'refund.issued', ['refund_id' => 1, 'payment_id' => 1, 'amount_cents' => 200])]);
        $results = [];
        foreach ([[0, 1, 2], [2, 1, 0], [1, 2, 0], [2, 0, 1]] as $i => $perm) {
            [$site, $token] = $this->site('P'.$i);
            foreach ($perm as $k) {
                $this->push($token, [$events[$k]])->assertOk();
            }
            $s = Sale::where('site_id', $site->id)->firstOrFail();
            $results[] = [$s->paid_cents, $s->refunded_cents, $s->total_cents];
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $results)), 'Different arrival orders gave different sales: '.json_encode($results));
        $this->assertSame([1001, 200, 1001], $results[0]);
    }

    public function test_hostile_and_malformed_events_are_refused_without_a_server_error_or_a_sale(): void
    {
        [$site, $token] = $this->site('BAD');
        $bad = [
            ['event_id' => str_repeat('x', 300), 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => ['order_id' => 1]],
            ['event_id' => 'e1', 'type' => 'order.closed', 'occurred_at' => 'not a date', 'payload' => ['order_id' => 1, 'closed_at' => 'nope', 'total_cents' => 5]],
            ['event_id' => 'e2', 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => 'a string, not an object'],
            ['event_id' => 'e3', 'type' => ['array'], 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => []],
            ['event_id' => 'e4', 'type' => 'order.closed', 'occurred_at' => '2026-11-02T10:00:00Z', 'payload' => ['order_id' => 'abc; drop table sales', 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 'x']],
            ['event_id' => 'e5', 'type' => "order.closed\0", 'payload' => null],
            'just a string',
            42,
        ];
        foreach ($bad as $e) {
            $r = $this->push($token, [$e]);
            $this->assertLessThan(500, $r->getStatusCode(), 'Server error for '.json_encode($e));
        }
        $this->assertSame(0, Sale::where('pos_order_id', 0)->count());
        $this->assertSame(0, SalePayment::count());
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('sales'));
    }

    public function test_a_flood_in_capped_batches_is_all_accepted_once_and_totals_reconcile(): void
    {
        [$site, $token] = $this->site('FLD');
        config(['backoffice.sync.max_batch' => 100]);
        $all = [];
        for ($n = 1; $n <= 150; $n++) {
            $all = array_merge($all, $this->order($n));
        }
        $accepted = 0;
        foreach (array_chunk($all, 100) as $chunk) {
            $accepted += count($this->push($token, $chunk)->assertOk()->json('accepted'));
        }
        $this->assertSame(300, $accepted);
        $this->assertSame(150, Sale::count());
        $this->assertSame(array_sum(range(1001, 1150)), (int) Sale::sum('paid_cents'));
        $this->assertSame(Sale::sum('paid_cents'), Sale::sum('total_cents'));
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => array_slice($all, 0, 101)], $this->bearer($token))->assertStatus(413);
    }

    public function test_an_event_from_the_far_future_or_past_does_not_break_business_dates(): void
    {
        [$site, $token] = $this->site('CLK', 'Africa/Nairobi');
        $this->push($token, [$this->ev('order.closed:1', 'order.closed', ['order_id' => 1, 'closed_at' => '2099-01-01T00:00:00Z', 'total_cents' => 1]),
            $this->ev('order.closed:2', 'order.closed', ['order_id' => 2, 'closed_at' => '2001-01-01T00:00:00Z', 'total_cents' => 1])])->assertOk();
        $this->assertSame(['2001-01-01', '2099-01-01'], Sale::orderBy('pos_order_id', 'asc')->get()->map(fn ($s) => $s->business_date->toDateString())->sort()->values()->all());
    }

    public function test_one_site_cannot_write_into_another_sites_sales(): void
    {
        [$a, $ta] = $this->site('AAA');
        [$b, $tb] = $this->site('BBB');
        $this->push($ta, $this->order(1))->assertOk();
        $this->push($tb, [$this->ev('refund.issued:1', 'refund.issued', ['refund_id' => 1, 'payment_id' => 1, 'amount_cents' => 500])])->assertOk();
        $this->assertSame(0, (int) Sale::where('site_id', $a->id)->value('refunded_cents'));         // B's refund for "payment 1" is B's own, not A's
    }
}
