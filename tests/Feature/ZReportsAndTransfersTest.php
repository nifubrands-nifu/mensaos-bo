<?php

namespace Tests\Feature;

use App\Models\Shift;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Z reports from the tills, and what the main till found missing from a till's cash. */
class ZReportsAndTransfersTest extends TestCase
{
    private function send(string $token, array $events): void
    {
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => $events], $this->bearer($token))->assertOk();
    }

    public function test_z_reports_are_kept_once_and_listed(): void
    {
        [$site, $token] = $this->site();
        $at = now()->utc()->setTime(20, 0)->toIso8601String();
        $z = ['mode' => 'till', 'register' => 'Counter 2', 'cashier' => 'Kerry', 'closed_by' => 'Kerry', 'closed_at' => $at, 'opened_at' => $at, 'orders' => 4, 'sales' => ['total' => 150000],
            'cash' => ['expected' => 90000, 'counted' => 89000, 'variance' => -1000]];
        $this->send($token, [['event_id' => 'z1', 'type' => 'z_report.closed', 'occurred_at' => $at, 'payload' => ['shift_id' => 7, 'report' => $z]]]);
        $this->send($token, [['event_id' => 'z1b', 'type' => 'z_report.closed', 'occurred_at' => $at, 'payload' => ['shift_id' => 7, 'report' => $z]]]);   // a reprint
        $this->assertSame(1, DB::table('pos_z_reports')->count());
        $f = ReportFilters::fromRequest($this->user('owner'), ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $r = app(ReportEngine::class)->build('z_reports', $f);
        $k = collect($r['kpis'])->keyBy('label');
        $this->assertSame(1, $k['Z reports']['value']);
        $this->assertSame(1, $k['With a cash shortage']['value']);
        $row = $r['tables'][0]['rows'][0];
        $this->assertSame('Counter 2', $row['register']);
        $this->assertSame('Till close', $row['kind']);
    }

    public function test_a_difference_found_at_the_main_till_adds_to_that_tills_shortage_once(): void
    {
        [$site, $token] = $this->site();
        $at = now()->utc()->setTime(20, 0)->toIso8601String();
        $this->send($token, [['event_id' => 's1', 'type' => 'shift.closed', 'occurred_at' => $at, 'payload' => ['shift_id' => 9, 'closed_at' => $at, 'cashier' => 'Kerry', 'count_result' => 'short', 'shortage_cents' => 200]]]);
        $d = ['shift_id' => 9, 'transfer_id' => 3, 'declared_cents' => 9000, 'received_cents' => 8500, 'shortage_cents' => 500, 'surplus_cents' => 0];
        $this->send($token, [['event_id' => 'd1', 'type' => 'shift.transfer_difference', 'occurred_at' => $at, 'payload' => $d]]);
        $this->send($token, [['event_id' => 'd1', 'type' => 'shift.transfer_difference', 'occurred_at' => $at, 'payload' => $d]]);   // sent again: same event id
        $s = Shift::where('pos_shift_id', 9)->firstOrFail();
        $this->assertSame(700, (int) $s->shortage_cents);
        $this->assertSame(-500, (int) $s->transfer_difference_cents);
    }
}
