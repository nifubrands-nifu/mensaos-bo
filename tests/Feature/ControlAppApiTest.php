<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Smart Control: the till's live picture rides on the heartbeat and the phone app reads it. */
class ControlAppApiTest extends TestCase
{
    private function snapshot(): array
    {
        $at = now()->toIso8601String();

        return ['at' => $at, 'since' => $at, 'currency' => 'KES', 'symbol' => 'KSh',
            'revenue' => ['open_cents' => 10170, 'closed_cents' => 26260, 'expected_cents' => 36430, 'open' => 4, 'closed' => 4],
            'channels' => ['hall' => ['open' => 4, 'open_cents' => 6370, 'closed' => 4, 'closed_cents' => 20010], 'delivery' => ['open' => 3, 'open_cents' => 3800, 'closed' => 4, 'closed_cents' => 6250], 'pickup' => ['open' => 0, 'open_cents' => 0, 'closed' => 0, 'closed_cents' => 0]],
            'hall' => ['tables' => 10, 'busy' => 4, 'free' => 6, 'occupancy_pct' => 40, 'guests' => 9, 'seats' => 40, 'sections' => []],
            'staff' => [['id' => 1, 'name' => 'Waiter Smith', 'guests' => 9, 'open' => 4, 'open_cents' => 6370, 'closed' => 7, 'closed_cents' => 24910, 'events' => 1]],
            'people' => ['on_shift' => 2, 'names' => ['Waiter Smith', 'User One']], 'bookings' => ['expected' => 5, 'banquets' => 1, 'guests' => 20, 'seated' => 0],
            'danger' => ['count' => 1, 'by_group' => ['voids' => 1]], 'groups' => ['orders' => 'Orders', 'voids' => 'Voids and deletions'],
            'events' => [['id' => 2, 'at' => $at, 'type' => 'order_voided', 'group' => 'voids', 'label' => 'Void receipt', 'danger' => true, 'order_id' => 131, 'who' => 'Waiter Smith', 'detail' => null, 'cents' => 11600],
                ['id' => 1, 'at' => $at, 'type' => 'order_closed', 'group' => 'orders', 'label' => 'Closing order', 'danger' => false, 'order_id' => 131, 'who' => 'Waiter Smith', 'detail' => null, 'cents' => 11600]],
            'orders' => []];
    }

    private function token(string $email): string
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => 'control'])->assertOk()->json('token');
    }

    public function test_the_heartbeat_keeps_the_latest_picture_and_the_app_reads_it(): void
    {
        $owner = $this->user('owner', ['email' => 'boss@example.com']);
        [$site, $token] = $this->site('AAA');
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'live' => $this->snapshot()], $this->bearer($token))->assertOk();
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'live' => $this->snapshot()], $this->bearer($token))->assertOk();
        $this->assertSame(1, DB::table('site_live_snapshots')->count());   // replaced, not piled up
        $h = ['Authorization' => 'Bearer '.$this->token('boss@example.com'), 'Accept' => 'application/json'];
        $r = $this->getJson('/api/v1/app/control/live', $h)->assertOk();
        $this->assertSame(36430, $r->json('totals.expected_cents'));
        $this->assertSame(1, $r->json('totals.danger'));
        $this->assertSame('live', $r->json('sites.0.state'));
        $e = $this->getJson('/api/v1/app/control/events?site='.$site->id.'&danger=1', $h)->assertOk();
        $this->assertCount(1, $e->json('events'));
        $this->assertSame('Void receipt', $e->json('events.0.label'));
    }

    public function test_a_site_without_a_picture_says_so_and_other_apps_tokens_are_refused(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        [$site] = $this->site('AAA');
        $h = ['Authorization' => 'Bearer '.$this->token('boss@example.com'), 'Accept' => 'application/json'];
        $this->getJson('/api/v1/app/control/live', $h)->assertOk()->assertJsonPath('sites.0.state', 'never');
        $owner = $this->postJson('/api/v1/app/auth/login', ['email' => 'boss@example.com', 'password' => 'correct-horse-battery', 'app' => 'owner'])->json('token');
        $this->getJson('/api/v1/app/control/live', ['Authorization' => 'Bearer '.$owner, 'Accept' => 'application/json'])->assertStatus(403);
    }
}
