<?php

namespace Tests\Feature;

use App\Models\HouseEntry;
use App\Models\SaleLine;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 11f: house account journal, sale lines, and the by-shift / waiter / item / category reports. */
class ReportsHouseTest extends TestCase
{
    private function ev(string $id, string $type, array $payload, string $at = '2026-11-02T10:00:00Z'): array
    {
        return ['event_id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $payload];
    }

    private function push(string $token, array $events)
    {
        return $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => $events], $this->bearer($token));
    }

    private function sale(int $id, string $waiter, array $lines, int $shift = 1, int $total = 1000, int $guests = 2): array
    {
        return $this->ev("order.closed:$id", 'order.closed', ['order_id' => $id, 'order_type' => 'table', 'waiter' => $waiter, 'guests' => $guests, 'closed_at' => '2026-11-02T10:00:00Z', 'currency' => 'KES', 'subtotal_cents' => $total,
            'total_cents' => $total, 'shift_id' => $shift, 'lines' => $lines]);
    }

    private function h_seed(string $token): void
    {
        $cake = ['name' => 'Lemon cake', 'sku' => 'lemon-cake', 'category' => 'Desserts', 'size' => null, 'qty' => 2, 'unit_price_cents' => 300, 'total_cents' => 600];
        $tea = ['name' => 'Tea', 'sku' => 'tea', 'category' => 'Drinks', 'size' => null, 'qty' => 1, 'unit_price_cents' => 400, 'total_cents' => 400];
        $old = ['name' => 'Legacy item', 'qty' => 1, 'unit_price_cents' => 500, 'total_cents' => 500];   // sent before sku/category existed
        $this->push($token, [
            $this->ev('shift.opened:1', 'shift.opened', ['shift_id' => 1, 'cashier' => 'Kerry', 'opened_at' => '2026-11-02T06:00:00Z', 'opening_cents' => 5000]),
            $this->sale(1, 'Kerry', [$cake, $tea]),
            $this->sale(2, 'James', [$tea, $old], 1, 900, 3),
            $this->ev('payment.succeeded:1', 'payment.succeeded', ['payment_id' => 1, 'order_id' => 1, 'amount_cents' => 1000, 'method' => 'cash', 'shift_id' => 1]),
            $this->ev('payment.succeeded:2', 'payment.succeeded', ['payment_id' => 2, 'order_id' => 2, 'amount_cents' => 900, 'method' => 'card', 'shift_id' => 1]),
            $this->ev('cash.movement:1', 'cash.movement', ['movement_id' => 1, 'shift_id' => 1, 'type' => 'withdrawal', 'amount_cents' => 200]),
            $this->ev('shift.closed:1', 'shift.closed', ['shift_id' => 1, 'closed_at' => '2026-11-02T14:00:00Z', 'expected_cents' => 5800, 'counted_cents' => 5800, 'variance_cents' => 0]),
        ])->assertOk();
    }

    public function test_lines_are_stored_once_even_when_an_order_closes_event_is_repeated_with_changes(): void
    {
        [$site, $token] = $this->site();
        $this->push($token, [$this->sale(1, 'Kerry', [['name' => 'Tea', 'sku' => 'tea', 'category' => 'Drinks', 'qty' => 1, 'unit_price_cents' => 400, 'total_cents' => 400]])]);
        $this->assertSame(1, SaleLine::count());
        // the same order closing again (reopened and re-closed) replaces its lines instead of doubling them
        $this->push($token, [$this->ev('order.closed:1b', 'order.closed', ['order_id' => 1, 'closed_at' => '2026-11-02T11:00:00Z', 'total_cents' => 800, 'lines' => [
            ['name' => 'Tea', 'sku' => 'tea', 'category' => 'Drinks', 'qty' => 2, 'unit_price_cents' => 400, 'total_cents' => 800]]])]);
        $this->assertSame(1, SaleLine::count());
        $this->assertEquals(2, SaleLine::first()->qty);
    }

    public function test_the_four_reports_add_up(): void
    {
        [$site, $token] = $this->site();
        $this->h_seed($token);
        $u = $this->user('owner');
        $q = app(\App\Services\ReportQuery::class);

        $cat = collect($q->run($u, 'category', '2026-11-01', '2026-11-03', null)['rows'])->keyBy('category');
        $this->assertSame(600, $cat['Desserts']['total']);
        $this->assertSame(800, $cat['Drinks']['total']);
        $this->assertSame(500, $cat['Uncategorised']['total']);
        $this->assertSame(2.0, $cat['Desserts']['qty']);

        $item = collect($q->run($u, 'item', '2026-11-01', '2026-11-03', null)['rows']);
        $this->assertSame('tea', $item->firstWhere('name', 'Tea')['sku']);
        $this->assertSame(800, $item->firstWhere('name', 'Tea')['total']);
        $this->assertSame(2, $item->firstWhere('name', 'Tea')['bills']);

        $w = collect($q->run($u, 'waiter', '2026-11-01', '2026-11-03', null)['rows'])->keyBy('waiter');
        $this->assertSame(1000, $w['Kerry']['total']);
        $this->assertSame(300, $w['James']['avg_guest']);

        $sh = $q->run($u, 'shift', '2026-11-01', '2026-11-03', null)['rows'];
        $this->assertCount(1, $sh);
        $this->assertEquals(['cash' => 1000, 'other' => 900, 'sales' => 2, 'paid_out' => 200, 'opening' => 5000], array_intersect_key($sh[0], array_flip(['cash', 'other', 'sales', 'paid_out', 'opening'])));

        // outside the period nothing shows
        $this->assertSame([], $q->run($u, 'item', '2026-12-01', '2026-12-02', null)['rows']);
    }

    public function test_report_pages_export_and_site_limits(): void
    {
        [$a, $ta] = $this->site('A');
        [$b, $tb] = $this->site('B');
        $this->h_seed($ta);
        $owner = $this->user('owner');
        foreach (['shift', 'waiter', 'item', 'category'] as $t) {
            $this->actingAs($owner)->get("/sales/report/$t?from=2026-11-01&to=2026-11-03")->assertOk();
        }
        $csv = $this->actingAs($owner)->get('/sales/report/category/export?from=2026-11-01&to=2026-11-03')->assertOk()->streamedContent();
        $this->assertStringContainsString('Desserts', $csv);
        $this->assertStringContainsString('6.00', $csv);
        $this->actingAs($owner)->get('/sales/report/nonsense')->assertNotFound();

        $limited = $this->user('manager', ['all_sites' => false]);
        $limited->sites()->sync([$b->id]);
        $rows = app(\App\Services\ReportQuery::class)->run($limited->refresh(), 'item', '2026-11-01', '2026-11-03', null)['rows'];
        $this->assertSame([], $rows);   // site A's sales are not theirs
    }

    public function test_house_accounts_balances_statements_and_staff_bulk_creation(): void
    {
        [$site, $token] = $this->site();
        $o = $this->user('owner');
        $this->entry($o, 'house_account', ['code' => 'MGMT', 'name' => 'Boardroom Hospitality', 'kind' => 'complimentary']);
        try {
            $this->entry($o, 'house_account', ['code' => 'STAFF-X', 'name' => 'X', 'kind' => 'staff']);
            $this->fail('a staff account without an employee was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('employee', $e->errors());
        }
        $hr = app(\App\Services\HrService::class);
        $title = $hr->saveTitle($o, null, ['name' => 'Waiter']);
        $k = $hr->save($o, null, ['first_name' => 'Kerry', 'last_name' => 'Mwangi', 'job_title_id' => $title->id, 'site_id' => $site->id]);
        $j = $hr->save($o, null, ['first_name' => 'James', 'last_name' => 'Otieno', 'job_title_id' => $title->id, 'site_id' => $site->id]);
        $this->actingAs($o)->post('/house/staff', ['employees' => [$k->number, $j->number, $k->number]])->assertRedirect();
        $this->assertSame(2, \App\Models\ConfigEntry::where('entity', 'house_account')->whereJsonContains('data->kind', 'staff')->count());
        $this->actingAs($o)->post('/house/staff', ['employees' => [$k->number]]);   // already has one: skipped
        $this->assertSame(2, \App\Models\ConfigEntry::where('entity', 'house_account')->whereJsonContains('data->kind', 'staff')->count());
        $kerry = \App\Models\ConfigEntry::where('entity', 'house_account')->where('name', 'Kerry Mwangi')->firstOrFail();

        $this->push($token, [
            $this->ev('house.entry:1', 'house.charge', ['entry_id' => 1, 'account_code' => $kerry->code, 'account_name' => 'Kerry', 'kind' => 'staff', 'employee' => 'Kerry', 'amount_cents' => 1500, 'order_id' => 7, 'at' => '2026-11-02T10:00:00Z']),
            $this->ev('house.entry:2', 'house.repayment', ['entry_id' => 2, 'account_code' => $kerry->code, 'account_name' => 'Kerry', 'kind' => 'staff', 'amount_cents' => 500, 'method' => 'payroll', 'at' => '2026-11-03T10:00:00Z']),
            $this->ev('house.entry:3', 'house.charge', ['entry_id' => 3, 'account_code' => 'MGMT', 'amount_cents' => 700, 'order_id' => 8, 'at' => '2026-11-02T11:00:00Z']),
            $this->ev('house.entry:4', 'house.charge', ['entry_id' => 4, 'account_code' => null, 'account_name' => 'Old POS account', 'kind' => 'other', 'amount_cents' => 300, 'at' => '2026-11-02T12:00:00Z']),
        ])->assertOk()->assertJsonCount(4, 'accepted');
        $this->push($token, [$this->ev('house.entry:1', 'house.charge', ['entry_id' => 1, 'amount_cents' => 1500])])->assertOk()->assertJsonCount(1, 'duplicates');
        $this->assertSame(4, HouseEntry::count());

        $page = $this->actingAs($o)->get('/house')->assertOk();
        $page->assertSee('10.00');   // Kerry owes 15.00 - 5.00
        $page->assertSee('Old POS account');
        $page->assertSee('POS only');
        $this->actingAs($o)->get('/house?kind=staff')->assertOk()->assertDontSee('Boardroom Hospitality');
        $this->actingAs($o)->get('/house/statement?code='.$kerry->code)->assertOk()->assertSee('Repayment')->assertSee('10.00');
        $this->actingAs($o)->get('/house/statement?name=Old+POS+account')->assertOk()->assertSee('3.00');
    }
}
