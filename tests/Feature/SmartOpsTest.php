<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\SmartOps;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Not executed in the authoring environment: run `php artisan test` before relying on it. */
class SmartOpsTest extends TestCase
{
    private function snapshot(): array
    {
        return ['terminal' => 'T1', 'at' => now()->toIso8601String(), 'kpis' => ['open_bills' => 1, 'open_value_cents' => 5000, 'guests' => 2, 'tables_total' => 2, 'tables_occupied' => 1, 'occupancy_pct' => 50, 'waiters_active' => 1, 'staff_clocked_in' => 1,
            'orders_today' => 3, 'voids_today' => 1, 'sensitive_today' => 2, 'bills_waiting_payment' => 0], 'sections' => [['name' => 'Main', 'occupied' => 1, 'total' => 2, 'tables' => []]], 'orders' => [], 'waiters' => []];
    }

    public function test_a_till_sends_its_live_floor_and_sensitive_operations(): void
    {
        [$site, $token] = $this->site('SO');
        $this->postJson('/api/v1/sync/live', $this->snapshot(), $this->bearer($token))->assertOk();
        $this->postJson('/api/v1/sync/live', $this->snapshot(), $this->bearer($token))->assertOk();   // only the latest is kept
        $this->assertSame(1, DB::table('smart_ops_snapshots')->where('site_id', $site->id)->count());
        $ev = ['event_id' => 'ops.sensitive:7', 'type' => 'ops.sensitive', 'occurred_at' => now()->toDateTimeString(), 'payload' => ['audit_id' => 7, 'kind' => 'void', 'severity' => 'high', 'title' => 'Order voided', 'order_id' => 12, 'place' => 'T4', 'actor' => 'Amina', 'amount_cents' => 4500, 'at' => now()->toIso8601String()]];
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [$ev]], $this->bearer($token))->assertOk()->assertJsonPath('accepted.0', 'ops.sensitive:7');
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [$ev]], $this->bearer($token))->assertOk()->assertJsonPath('duplicates.0', 'ops.sensitive:7');
        $this->assertSame(1, DB::table('smart_ops_events')->where('site_id', $site->id)->count());
    }

    public function test_the_plugin_is_off_until_switched_on(): void
    {
        $owner = $this->user('owner');
        $this->assertFalse(SmartOps::enabled());
        $this->actingAs($owner);
        Setting::put('plugin.smart_ops', ['enabled' => true] + SmartOps::DEFAULTS);
        $this->assertTrue(SmartOps::enabled());
    }
}
