<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockCountLine;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\PurchasingService;
use App\Services\StockControlService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The owner app: summary, approvals inbox, decisions, notifications and push subscriptions. */
class OwnerAppApiTest extends TestCase
{
    private function login(string $email, string $app = 'owner'): string
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => $app])->assertOk()->json('token');
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\User, 2: \App\Models\Site, 3: StockItem} */
    private function world(): array
    {
        Setting::put('require_second_approver', true);   // these tests are about a second person deciding
        $owner = $this->user('owner', ['email' => 'boss@example.com']);
        $mgr = $this->user('manager', ['email' => 'counter@example.com']);
        [$site] = $this->site('AAA');
        $flour = app(PurchasingService::class)->saveStockItem($mgr, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $flour->id, 'qty' => 10, 'type' => 'receipt']);

        return [$owner, $mgr, $site, $flour];
    }

    public function test_summary_shows_today_per_site_and_respects_site_scope(): void
    {
        [$owner, , $site] = $this->world();
        [$other] = $this->site('BBB');
        Sale::create(['site_id' => $site->id, 'pos_order_id' => 1, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'currency' => 'KES', 'total_cents' => 11600, 'paid_cents' => 11600]);
        Sale::create(['site_id' => $other->id, 'pos_order_id' => 1, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'currency' => 'KES', 'total_cents' => 5000, 'paid_cents' => 5000]);
        $t = $this->login('boss@example.com');
        $j = $this->withToken($t)->getJson('/api/v1/app/owner/summary')->assertOk()->json();
        $this->assertSame('KES', $j['currency']);
        $this->assertSame([11600, 5000], collect($j['sites'])->sortBy('name')->pluck('total_cents')->values()->all());
        $this->assertSame(16600, collect($j['week'])->last()['total_cents']);

        $scoped = $this->user('manager', ['email' => 'aaa@example.com', 'all_sites' => false]);
        DB::table('site_user')->insert(['user_id' => $scoped->id, 'site_id' => $site->id]);
        $s = $this->withToken($this->login('aaa@example.com'))->getJson('/api/v1/app/owner/summary')->assertOk()->json();
        $this->assertCount(1, $s['sites']);
        $this->assertSame(11600, $s['sites'][0]['total_cents']);
    }

    public function test_the_stock_app_token_cannot_use_the_owner_app(): void
    {
        $this->world();
        $this->withToken($this->login('counter@example.com', 'stock'))->getJson('/api/v1/app/owner/summary')->assertStatus(403)->assertJsonPath('code', 'WRONG_APP');
    }

    public function test_a_submitted_count_reaches_the_owner_inbox_and_only_another_person_can_approve_it(): void
    {
        [$owner, $mgr, $site, $flour] = $this->world();
        $svc = app(StockControlService::class);
        $c = $svc->startCount($mgr, $site->id, null);
        $line = StockCountLine::where('stock_count_id', $c->id)->first();
        $svc->saveCounts($mgr, $c, [$line->id => '8']);
        $svc->countAction($mgr, $c, 'submit');

        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $owner->id)->where('kind', 'count.submitted')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $mgr->id)->count(), 'the person who submitted is not told');

        $o = $this->login('boss@example.com');
        $items = $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->assertOk()->json('items');
        $this->assertSame('count', $items[0]['type']);
        $this->assertTrue($items[0]['can_decide']);
        $d = $this->withToken($o)->getJson("/api/v1/app/owner/approvals/count/{$c->id}")->assertOk()->json();
        $this->assertEquals(-2, $d['lines'][0]['variance']);

        $m = $this->login('counter@example.com', 'owner');
        $this->assertFalse($this->withToken($m)->getJson('/api/v1/app/owner/approvals')->json('items.0.can_decide'));
        $this->withToken($m)->postJson("/api/v1/app/owner/approvals/count/{$c->id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');

        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/count/{$c->id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertEquals(8.0, (float) StockLedger::where('site_id', $site->id)->where('stock_item_id', $flour->id)->sum('qty'));
        $this->assertSame([], $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->json('items'));
    }

    public function test_rejecting_needs_a_reason_and_a_purchase_order_can_be_approved(): void
    {
        [$owner, $mgr, $site, $flour] = $this->world();
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($mgr, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $po = $p->saveOrder($mgr, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], null, null);
        $p->transition($mgr, $po, 'submit');
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $owner->id)->where('kind', 'po.submitted')->count());

        $o = $this->login('boss@example.com');
        $item = $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->json('items.0');
        $this->assertSame('po', $item['type']);
        $this->assertStringContainsString('Fresh Foods', $item['summary']);
        $this->assertSame(3000, $this->withToken($o)->getJson("/api/v1/app/owner/approvals/po/{$po->id}")->json('total_cents'));
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/po/{$po->id}/reject")->assertStatus(422);
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/po/{$po->id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/po/{$po->id}/approve")->assertStatus(409);
    }

    public function test_notifications_can_be_read_and_push_subscriptions_are_kept_per_user(): void
    {
        [$owner] = $this->world();
        $o = $this->login('boss@example.com');
        \App\Services\Push\Notifier::toUser($owner->id, 'x', 'Hello', 'World');
        $this->assertSame(1, $this->withToken($o)->getJson('/api/v1/app/owner/notifications')->json('unread'));
        $this->withToken($o)->postJson('/api/v1/app/owner/notifications/read')->assertOk();
        $this->assertSame(0, $this->withToken($o)->getJson('/api/v1/app/owner/notifications')->json('unread'));

        $this->assertNotEmpty($this->withToken($o)->getJson('/api/v1/app/owner/push/key')->json('public_key'));
        $sub = ['endpoint' => 'https://push.example.com/abc', 'keys' => ['p256dh' => 'BPk', 'auth' => 'au']];
        $this->withToken($o)->postJson('/api/v1/app/owner/push/subscribe', $sub)->assertOk();
        $this->withToken($o)->postJson('/api/v1/app/owner/push/subscribe', $sub)->assertOk();
        $this->assertSame(1, DB::table('user_push_subscriptions')->count());
        $this->withToken($o)->postJson('/api/v1/app/owner/push/unsubscribe', ['endpoint' => $sub['endpoint']])->assertOk();
        $this->assertSame(0, DB::table('user_push_subscriptions')->count());
    }

    public function test_leave_requests_are_listed_and_decided_with_the_hr_rules(): void
    {
        [$owner, $mgr, $site] = $this->world();
        $hr = $this->user('hr');
        $h = app(\App\Services\HrService::class);
        $title = $h->saveTitle($mgr, null, ['name' => 'Waiter']);
        $e = $h->save($mgr, null, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'job_title_id' => $title->id, 'site_id' => $site->id, 'start_date' => now()->subDays(30)->toDateString()]);
        $h->act($mgr, $e, 'activate');
        $lv = app(\App\Services\LeaveService::class);
        $t = $lv->saveType($hr, null, ['code' => 'annual', 'name' => 'Annual', 'annual_days' => 21]);
        $lv->adjust($mgr, $e, $t->id, '10', 'Opening balance');
        $mon = now()->addWeeks(3)->startOfWeek();
        $req = $lv->request($mgr, $e->refresh(), $t->id, $mon->toDateString(), $mon->copy()->addDay()->toDateString(), false, 'Wedding');
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $owner->id)->where('kind', 'leave.requested')->count());

        $o = $this->login('boss@example.com');
        $item = $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->json('items.0');
        $this->assertSame('leave', $item['type']);
        $this->assertStringContainsString('Amina', $item['summary']);
        $d = $this->withToken($o)->getJson("/api/v1/app/owner/approvals/leave/{$req->id}")->assertOk()->json();
        $this->assertEquals(10, $d['balance']);
        $this->assertSame('Wedding', $d['note']);
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/leave/{$req->id}/reject")->assertStatus(422);
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/leave/{$req->id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertEquals(8, $lv->balance($e->id, $t->id));
    }

    public function test_expense_claims_are_decided_by_someone_other_than_the_claimant(): void
    {
        [$owner, $mgr, $site] = $this->world();
        Setting::put('require_second_approver', true);
        $acct = $this->user('accountant');
        $svc = app(\App\Services\ExpenseService::class);
        $cat = $svc->saveCategory($acct, null, 'Cleaning', true);
        $x = $svc->save($mgr, null, ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Mop and bucket', 'expense_date' => now()->toDateString(), 'amount' => '120.50', 'tax' => '16.62', 'receipt_ref' => 'R-1']);
        $svc->act($mgr, $x, 'submit');
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $owner->id)->where('kind', 'expense.submitted')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('user_id', $mgr->id)->count());

        $o = $this->login('boss@example.com');
        $item = $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->json('items.0');
        $this->assertSame('exp', $item['type']);
        $this->assertTrue($item['can_decide']);
        $this->assertSame(12050, $this->withToken($o)->getJson("/api/v1/app/owner/approvals/exp/{$x->id}")->json('amount_cents'));
        $this->withToken($o)->postJson("/api/v1/app/owner/approvals/exp/{$x->id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame([], $this->withToken($o)->getJson('/api/v1/app/owner/approvals')->json('items'));
    }

    public function test_a_quiet_till_is_reported_once_per_outage_and_a_dead_site_is_left_alone(): void
    {
        [$owner, , $site] = $this->world();
        [$dead] = $this->site('DDD');
        [$fine] = $this->site('FFF');
        $site->update(['last_seen_at' => now()->subMinutes(45)]);
        $dead->update(['last_seen_at' => now()->subDays(3)]);
        $fine->update(['last_seen_at' => now()->subMinutes(2)]);
        $this->artisan('alerts:till-quiet')->assertSuccessful();
        $this->artisan('alerts:till-quiet')->assertSuccessful();
        $rows = DB::table('user_notifications')->where('user_id', $owner->id)->where('kind', 'site.quiet')->get();
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('AAA', $rows[0]->title);
        // a new outage (it came back and went quiet again) is a new alert
        $site->update(['last_seen_at' => now()->subMinutes(30)]);
        $this->artisan('alerts:till-quiet')->assertSuccessful();
        $this->assertSame(2, DB::table('user_notifications')->where('kind', 'site.quiet')->where('user_id', $owner->id)->count());
    }
}
