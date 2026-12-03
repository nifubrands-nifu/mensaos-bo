<?php

namespace Tests\Feature;

use App\Models\Sale;
use Tests\TestCase;

class WebTest extends TestCase
{
    public function test_pages_need_a_login_and_wrong_passwords_are_refused(): void
    {
        $this->get('/')->assertRedirect('/login');
        $u = $this->user('owner');
        $this->post('/login', ['email' => $u->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $u->email, 'password' => 'correct-horse-battery'])->assertRedirect('/');
        $this->get('/')->assertOk()->assertSee('Overview');
    }

    public function test_roles_are_enforced_on_the_server(): void
    {
        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->get('/sales')->assertOk();
        $this->actingAs($viewer)->get('/config/tax')->assertForbidden();
        $this->actingAs($viewer)->post('/config/tax', ['code' => 'X', 'name' => 'X', 'rate' => 1])->assertForbidden();
        $this->actingAs($viewer)->get('/users')->assertForbidden();
        $this->actingAs($viewer)->get('/audit')->assertForbidden();
        $cfg = $this->user('configurator');
        $pkg = \App\Models\ConfigPackage::firstOrCreate(['version' => 1], ['status' => 'draft', 'payload' => [], 'checksum' => str_repeat('a', 64)]);   // the route needs a real package to reach the permission check
        $this->actingAs($cfg)->post('/packages/'.$pkg->id.'/approve')->assertForbidden();
    }

    public function test_config_screens_create_a_row_and_retire_it(): void
    {
        $o = $this->user('owner');
        $this->actingAs($o)->get('/config/payment_type')->assertOk()->assertSee('Payment types');
        $this->actingAs($o)->post('/config/void_reason', ['code' => 'mistake', 'name' => 'Mistake'])->assertRedirect('/config/void_reason');
        $this->actingAs($o)->get('/config/void_reason')->assertSee('MISTAKE');
        $id = \App\Models\ConfigEntry::where('code', 'MISTAKE')->value('id');
        $this->actingAs($o)->post("/config/void_reason/$id/toggle")->assertRedirect();
        $this->assertFalse(\App\Models\ConfigEntry::find($id)->is_active);
        $this->actingAs($o)->post('/config/void_reason', ['code' => 'bad code!', 'name' => 'x'])->assertSessionHasErrors('code');
    }

    public function test_a_site_limited_user_only_sees_and_exports_their_own_sites_sales(): void
    {
        [$a] = $this->site('A');
        [$b] = $this->site('B');
        foreach ([[$a, 1, 'Alice order'], [$b, 2, 'Bob order']] as [$site, $n, $waiter]) {
            Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => $waiter, 'closed_at' => now(), 'business_date' => now()->toDateString(), 'total_cents' => 1000, 'paid_cents' => 1000, 'currency' => 'KES']);
        }
        $u = $this->user('accountant', ['all_sites' => false]);
        $u->sites()->sync([$a->id]);
        $this->actingAs($u)->get('/sales')->assertOk()->assertSee('data-dt-server', false);
        $d = $this->actingAs($u)->getJson('/sales/data?draw=1&start=0&length=25')->assertOk();
        $this->assertSame(['Alice order'], array_column($d->json('data'), 'waiter'));
        $this->assertSame(1, $d->json('recordsFiltered'));
        $this->assertSame([], $this->actingAs($u)->getJson('/sales/data?draw=2&start=0&length=25&site_id='.$b->id)->json('data'));   // cannot widen the filter
        $bobSale = Sale::where('site_id', $b->id)->first();
        $this->actingAs($u)->get('/sales/'.$bobSale->id)->assertNotFound();
        $csv = $this->actingAs($u)->get('/sales-export')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('B,2,closed', $csv);
        $this->assertStringContainsString('A,1,closed', $csv);
        $this->actingAs($u)->get('/sales/reports')->assertOk()->assertSee('business date');
    }

    public function test_the_last_owner_cannot_be_locked_out(): void
    {
        $o = $this->user('owner');
        $this->actingAs($o)->put("/users/{$o->id}", ['name' => 'Me', 'email' => $o->email, 'role' => 'viewer', 'is_active' => '1'])->assertSessionHasErrors('role');
        $this->assertSame('owner', $o->refresh()->role);
    }

    public function test_the_register_datatable_endpoint_filters_searches_sorts_and_pages(): void
    {
        [$a] = $this->site('A');
        foreach ([[1, 'Kerry', 500, 500], [2, 'James', 900, 400], [3, 'Kerry', 700, 700]] as [$n, $w, $t, $p]) {
            Sale::create(['site_id' => $a->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => $w, 'closed_at' => now()->subMinutes(10 - $n), 'business_date' => now()->toDateString(), 'total_cents' => $t, 'paid_cents' => $p, 'currency' => 'KES']);
        }
        $o = $this->user('owner');
        $get = fn (string $qs) => $this->actingAs($o)->getJson('/sales/data?draw=7&'.$qs)->assertOk();
        $all = $get('start=0&length=25');
        $this->assertSame(7, $all->json('draw'));
        $this->assertSame(3, $all->json('recordsTotal'));
        $this->assertSame(['#3', '#2', '#1'], array_column($all->json('data'), 'order'));   // newest first by default
        $this->assertSame(['#1', '#3'], array_column($get('start=0&length=25&search[value]=kerry&order[0][column]=6&order[0][dir]=asc')->json('data'), 'order'));   // search + sort by total
        $this->assertSame(1, $get('start=0&length=25&search[value]=2')->json('recordsFiltered'));                                                          // an order number
        $this->assertCount(2, $get('start=1&length=2&order[0][column]=1&order[0][dir]=asc')->json('data'));                                              // paging
        $row = $get('start=0&length=25&order[0][column]=1&order[0][dir]=asc')->json('data')[1];
        $this->assertSame(['label' => 'balance 5.00', 'class' => 'warn'], $row['status']);
        $this->assertSame('9.00', $row['total']);
        $get('start=0&length=25&order[0][column]=99&order[0][dir]=sideways')->assertOk();                                                                 // junk sort input is ignored
    }

    public function test_the_overview_shows_kpis_and_chart_data_limited_to_the_users_sites(): void
    {
        $o = $this->user('owner');
        [$a] = $this->site('DashA');
        [$b] = $this->site('DashB');
        foreach ([[$a, 1, 5000], [$a, 2, 2500], [$b, 3, 1000]] as [$site, $n, $t]) {
            Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => 'W', 'closed_at' => now(), 'business_date' => now()->toDateString(), 'total_cents' => $t, 'paid_cents' => $t, 'currency' => 'KES']);
        }
        $page = $this->actingAs($o)->get('/')->assertOk()->assertSee('Sales today', false)->assertSee('id="charts"', false)->assertSee('85.00', false);
        $json = $page->getContent();
        $this->assertStringContainsString('DashA', $json);
        $this->assertStringContainsString('chart.js@4', $json);
    }
}
