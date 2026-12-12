<?php

namespace Tests\Feature;

use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Voids from the till, and the staff-to-pay statement. */
class VoidRegisterTest extends TestCase
{
    private function send(string $token, array $events): void
    {
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => $events], $this->bearer($token))->assertOk();
    }

    public function test_voids_are_kept_once_and_listed_with_who_when_and_stock_effect(): void
    {
        [$site, $token] = $this->site();
        $at = now()->utc()->setTime(12, 0)->toIso8601String();
        $v = ['ref' => 'line:5', 'scope' => 'item', 'order_id' => 1, 'item' => 'Burger', 'qty' => 2, 'value_cents' => 2400, 'reason_code' => 'KITCHEN', 'reason' => 'Kitchen error', 'voided_by' => 'Kerry', 'authorized_by' => 'James',
            'posted_by' => 'Kerry', 'posted_at' => $at, 'voided_at' => $at, 'stock_effect' => 'Written off from stock', 'writes_off' => true, 'bearer_type' => 'employee', 'bearer' => 'Eugene', 'currency' => 'KES'];
        $this->send($token, [['event_id' => 'v1', 'type' => 'void.recorded', 'occurred_at' => $at, 'payload' => $v]]);
        $this->send($token, [['event_id' => 'v1b', 'type' => 'void.recorded', 'occurred_at' => $at, 'payload' => $v]]);   // re-sent
        $this->assertSame(1, DB::table('pos_voids')->count());
        $f = ReportFilters::fromRequest($this->user('owner'), ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $r = app(ReportEngine::class)->build('void_register', $f);
        $k = collect($r['kpis'])->keyBy('label');
        $this->assertSame(1, $k['Voids']['value']);
        $this->assertSame(2400, $k['Value voided']['value']);
        $this->assertSame(1, $k['Written off from stock']['value']);
        $row = collect($r['tables'])->firstWhere('title', 'Every void')['rows'][0];
        $this->assertSame('Kerry', $row['voided_by']);
        $this->assertSame('James', $row['auth']);
        $this->assertSame('Yes', $row['wo']);
        $this->assertSame('Employee: Eugene', $row['bearer']);
    }

    public function test_staff_to_pay_shows_opening_charged_repaid_and_closing(): void
    {
        [$site, $token] = $this->site();
        $old = now()->subDays(10)->utc()->setTime(12, 0)->toIso8601String();
        $now = now()->utc()->setTime(12, 0)->toIso8601String();
        $e = fn ($id, $type, $amt, $when) => ['event_id' => "h$id", 'type' => $type, 'occurred_at' => $when, 'payload' => ['entry_id' => $id, 'amount_cents' => $amt, 'account_name' => 'Eugene', 'kind' => 'staff', 'employee' => 'Eugene', 'at' => $when]];
        $this->send($token, [$e(1, 'house.charge', 5000, $old), $e(2, 'house.charge', 3000, $now), $e(3, 'house.repayment', 2000, $now)]);
        $f = ReportFilters::fromRequest($this->user('owner'), ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $r = app(ReportEngine::class)->build('staff_to_pay', $f);
        $row = collect($r['tables'])->firstWhere('title', 'Statement by employee')['rows'][0];
        $this->assertEquals(50.0, $row['open']);
        $this->assertEquals(30.0, $row['charged']);
        $this->assertEquals(20.0, $row['repaid']);
        $this->assertEquals(60.0, $row['close']);
    }
}
