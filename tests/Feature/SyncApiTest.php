<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Support\Canonical;
use Tests\TestCase;

class SyncApiTest extends TestCase
{
    private function ev(string $id, string $type, array $payload, string $at = '2026-11-02T10:00:00Z'): array
    {
        return ['event_id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $payload];
    }

    private function push(string $token, array $events, string $terminal = 'T1')
    {
        return $this->postJson('/api/v1/sync/events', ['terminal' => $terminal, 'events' => $events], $this->bearer($token));
    }

    public function test_the_site_token_is_required_and_a_switched_off_site_is_refused(): void
    {
        [$site, $token] = $this->site();
        $this->getJson('/api/v1/sync/config')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/sync/config', $this->bearer('bo_nope'))->assertStatus(401);
        $this->getJson('/api/v1/sync/config', $this->bearer($token))->assertOk();
        $site->update(['is_active' => false]);
        $this->getJson('/api/v1/sync/config', $this->bearer($token))->assertStatus(403)->assertJsonPath('code', 'SITE_INACTIVE');
        $this->assertNotSame($token, \App\Models\Site::where('code', 'MAIN')->value('token_hash'));   // only the hash is stored
    }

    public function test_config_is_filtered_to_the_site_checksummed_and_up_to_date_aware(): void
    {
        [$a, $ta] = $this->site('A');
        [$b, $tb] = $this->site('B');
        $o = $this->user('owner');
        $this->entry($o, 'payment_type', ['code' => 'CASH', 'name' => 'Cash', 'family' => 'cash', 'plugin_id' => 'cash']);
        $this->entry($o, 'payment_type', ['code' => 'MPESA', 'name' => 'M-Pesa', 'family' => 'mobile_money', 'plugin_id' => 'mpesa-daraja', 'site_ids' => [$a->id]]);
        $this->getJson('/api/v1/sync/config', $this->bearer($ta))->assertOk();
        $pkg = \App\Models\ConfigPackage::where('status', 'published')->orderByDesc('version')->first() ?? $this->publish();   // the owner's changes publish themselves

        $ra = $this->getJson('/api/v1/sync/config?have=0', $this->bearer($ta))->assertOk()->assertJsonPath('version', $pkg->version)->assertJsonPath('up_to_date', false);
        $rb = $this->getJson('/api/v1/sync/config', $this->bearer($tb))->assertOk();
        $this->assertSame(['CASH', 'MPESA'], array_column($ra->json('entities.payment_type'), 'code'));
        $this->assertSame(['CASH'], array_column($rb->json('entities.payment_type'), 'code'));
        $this->assertSame($ra->json('checksum'), Canonical::checksum($ra->json('entities')));   // the POS can verify what it got
        $this->assertNotSame($ra->json('checksum'), $rb->json('checksum'));
        $this->getJson('/api/v1/sync/config?have='.$pkg->version, $this->bearer($ta))->assertOk()->assertJsonPath('up_to_date', true);
    }

    public function test_ack_records_what_each_terminal_applied_and_failures_are_audited(): void
    {
        [$site, $token] = $this->site();
        $this->entry($this->user('owner'), 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $pkg = $this->publish();
        $this->postJson('/api/v1/sync/ack', ['terminal' => 'T1', 'version' => 99, 'result' => 'applied'], $this->bearer($token))->assertStatus(404);
        $this->postJson('/api/v1/sync/ack', ['terminal' => 'T1', 'version' => $pkg->version, 'result' => 'applied'], $this->bearer($token))->assertOk();
        $this->assertSame($pkg->version, $site->refresh()->active_version);
        $this->assertDatabaseHas('package_acks', ['package_id' => $pkg->id, 'site_id' => $site->id, 'terminal_code' => 'T1', 'result' => 'applied']);
        $this->postJson('/api/v1/sync/ack', ['terminal' => 'T2', 'version' => $pkg->version, 'result' => 'failed', 'error' => 'bad checksum'], $this->bearer($token))->assertOk();
        $this->assertDatabaseHas('audit_log', ['action' => 'package.apply_failed']);
    }

    public function test_events_are_idempotent_and_the_sale_is_built_whichever_event_comes_first(): void
    {
        [$site, $token] = $this->site('MAIN', 'Africa/Nairobi');
        $pay = $this->ev('payment.succeeded:7', 'payment.succeeded', ['payment_id' => 7, 'order_id' => 41, 'method' => 'cash', 'tender_label' => 'Cash', 'amount_cents' => 600, 'shift_id' => 3, 'paid_at' => '2026-11-02T20:59:00Z']);
        $closed = $this->ev('order.closed:41', 'order.closed', ['order_id' => 41, 'order_type' => 'table', 'waiter' => 'James', 'table' => 'T4', 'closed_at' => '2026-11-02T21:30:00Z',
            'subtotal_cents' => 600, 'tax_cents' => 83, 'total_cents' => 600, 'currency' => 'KES', 'lines' => [['name' => 'Lemon cake', 'qty' => 1, 'unit_price_cents' => 600, 'total_cents' => 600]], 'config_version' => 2]);
        $r = $this->push($token, [$pay, $closed])->assertOk();
        $this->assertSame(['payment.succeeded:7', 'order.closed:41'], $r->json('accepted'));
        $s = Sale::firstOrFail();
        $this->assertSame(600, $s->paid_cents);
        $this->assertSame('2026-11-03', $s->business_date->toDateString());   // 21:30 UTC is already tomorrow in Nairobi
        $this->assertSame('James', $s->waiter);

        $again = $this->push($token, [$pay, $closed])->assertOk();
        $this->assertSame([], $again->json('accepted'));
        $this->assertSame(['payment.succeeded:7', 'order.closed:41'], $again->json('duplicates'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, SalePayment::count());
    }

    public function test_refunds_shifts_voids_and_movements_are_projected(): void
    {
        [$site, $token] = $this->site();
        $this->push($token, [
            $this->ev('payment.succeeded:1', 'payment.succeeded', ['payment_id' => 1, 'order_id' => 5, 'amount_cents' => 1000, 'method' => 'cash']),
            $this->ev('order.closed:5', 'order.closed', ['order_id' => 5, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1000]),
            $this->ev('refund.issued:1', 'refund.issued', ['refund_id' => 1, 'payment_id' => 1, 'amount_cents' => 250]),
            $this->ev('order.voided:6', 'order.voided', ['order_id' => 6, 'voided_at' => '2026-11-02T11:00:00Z', 'reason' => 'Kitchen error']),
            $this->ev('shift.opened:3', 'shift.opened', ['shift_id' => 3, 'cashier' => 'James', 'opened_at' => '2026-11-02T06:00:00Z', 'opening_cents' => 5000, 'open_note' => 'Float']),
            $this->ev('shift.closed:3', 'shift.closed', ['shift_id' => 3, 'closed_at' => '2026-11-02T18:00:00Z', 'expected_cents' => 6000, 'counted_cents' => 5900, 'variance_cents' => -100, 'note' => 'tip back']),
            $this->ev('cash.movement:9', 'cash.movement', ['movement_id' => 9, 'shift_id' => 3, 'type' => 'withdrawal', 'amount_cents' => 2000, 'reason' => 'change run']),
        ])->assertOk()->assertJsonCount(7, 'accepted');
        $this->assertSame(250, Sale::where('pos_order_id', 5)->value('refunded_cents'));
        $this->assertSame('voided', Sale::where('pos_order_id', 6)->value('status'));
        $this->assertSame('Kitchen error', Sale::where('pos_order_id', 6)->value('void_reason'));
        $sh = Shift::firstOrFail();
        $this->assertSame('closed', $sh->status);
        $this->assertSame(5000, $sh->opening_cents);
        $this->assertSame(-100, $sh->variance_cents);
        $this->assertDatabaseHas('cash_movements', ['pos_movement_id' => 9, 'amount_cents' => 2000]);
    }

    public function test_bad_and_unknown_events_do_not_spoil_the_batch(): void
    {
        [$site, $token] = $this->site();
        $r = $this->push($token, [
            $this->ev('order.closed:1', 'order.closed', ['order_id' => 1]),                                  // missing keys
            ['event_id' => '', 'type' => 'order.closed', 'payload' => []],
            $this->ev('future:1', 'loyalty.points', ['x' => 1]),                                             // a newer POS than this back office
            $this->ev('order.closed:2', 'order.closed', ['order_id' => 2, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 100]),
        ])->assertOk();
        $this->assertSame(['future:1', 'order.closed:2'], $r->json('accepted'));
        $this->assertCount(2, $r->json('rejected'));
        $this->assertDatabaseHas('pos_events', ['event_id' => 'future:1', 'status' => 'ignored']);
        $this->assertSame(1, Sale::count());
    }

    public function test_batches_are_capped_and_two_sites_never_share_event_ids(): void
    {
        [$a, $ta] = $this->site('A');
        [$b, $tb] = $this->site('B');
        config(['backoffice.sync.max_batch' => 2]);
        $e = fn ($i) => $this->ev("x:$i", 'order.closed', ['order_id' => $i, 'closed_at' => '2026-11-02T10:00:00Z', 'total_cents' => 1]);
        $this->push($ta, [$e(1), $e(2), $e(3)])->assertStatus(413)->assertJsonPath('code', 'BATCH_TOO_LARGE');
        $this->push($ta, [$e(1)])->assertOk()->assertJsonCount(1, 'accepted');
        $this->push($tb, [$e(1)])->assertOk()->assertJsonCount(1, 'accepted');
        $this->assertSame(2, Sale::count());
    }

    public function test_heartbeat_updates_the_terminal_and_reports_the_latest_version(): void
    {
        [$site, $token] = $this->site();
        $this->entry($this->user('owner'), 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $pkg = $this->publish();
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'app_version' => '10m', 'active_version' => 1, 'pending_events' => 4], $this->bearer($token))
            ->assertOk()->assertJsonPath('latest_version', $pkg->version);
        $this->assertDatabaseHas('terminals', ['site_id' => $site->id, 'code' => 'T1', 'pending_events' => 4, 'app_version' => '10m']);
        $this->assertNotNull($site->refresh()->last_seen_at);
    }

    public function test_the_heartbeat_tells_a_till_whether_its_pos_version_is_current(): void
    {
        [$site, $token] = $this->site();
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'app_version' => '2026.12.2'], $this->bearer($token))->assertOk()->assertJsonPath('versions.pos', null);   // the portal has not answered yet

        \App\Services\VersionInfo::store(['backoffice' => ['latest' => '2027.12.0'], 'pos' => ['latest' => '2026.12.9', 'notes' => 'Guest prompt', 'min_supported' => null, 'required_by' => null]]);
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'app_version' => '2026.12.2'], $this->bearer($token))->assertOk()
            ->assertJsonPath('versions.pos.state', 'update_available')->assertJsonPath('versions.pos.latest', '2026.12.9')->assertJsonPath('versions.pos.current', '2026.12.2');
        $this->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1', 'app_version' => '2026.12.9'], $this->bearer($token))->assertOk()->assertJsonPath('versions.pos.state', 'current');
    }

}
