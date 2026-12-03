<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The owner app's business tabs: sales, money, costs and people. */
class OwnerReportsApiTest extends TestCase
{
    private function login(string $email): string
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => 'owner'])->assertOk()->json('token');
    }

    public function test_sales_tab_totals_compares_and_splits(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $mk = fn ($site, $n, $date, $cents) => Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'business_date' => $date, 'closed_at' => now(), 'currency' => 'KES', 'total_cents' => $cents, 'paid_cents' => $cents, 'waiter' => 'Amina']);
        $mk($a, 1, now()->toDateString(), 100000);
        $mk($b, 1, now()->toDateString(), 50000);
        $mk($a, 2, now()->subDays(10)->toDateString(), 90000);   // previous 7-day window, not this one
        $mk($a, 3, now()->subDays(8)->toDateString(), 30000);
        $t = $this->login('boss@example.com');
        $j = $this->withToken($t)->getJson('/api/v1/app/owner/sales?period=7d')->assertOk()->json();
        $this->assertSame(150000, $j['kpi']['total_cents']);
        $this->assertSame(120000, $j['kpi']['before_cents']);
        $this->assertSame(2, $j['kpi']['orders']);
        $this->assertCount(7, $j['daily']);
        $this->assertSame([100000, 50000], array_column($j['by_site'], 'cents'));
        $this->assertCount(24, $j['by_hour']);
        $one = $this->withToken($t)->getJson('/api/v1/app/owner/sales?period=7d&site='.$a->id)->assertOk()->json();
        $this->assertSame(100000, $one['kpi']['total_cents']);
    }

    public function test_every_tab_answers_for_an_owner_and_unknown_periods_fall_back(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        $this->site('AAA');
        $t = $this->login('boss@example.com');
        foreach (['sales' => ['kpi', 'daily'], 'money' => ['expenses', 'cash'], 'costs' => ['wastage', 'stock_takes'], 'people' => ['headcount', 'by_department']] as $tab => $keys) {
            $r = $this->withToken($t)->getJson("/api/v1/app/owner/$tab?period=bogus")->assertOk();
            $this->assertSame('7d', $r->json('period'));
            foreach ($keys as $k) {
                $this->assertArrayHasKey($k, $r->json(), "$tab.$k");
            }
        }
    }

    public function test_wastage_is_valued_from_the_stock_ledger(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        [$site] = $this->site('AAA');
        $item = app(\App\Services\PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => 'TOM', 'name' => 'Tomatoes', 'unit' => 'kg']);
        DB::table('stock_ledger')->insert(['site_id' => $site->id, 'stock_item_id' => $item->id, 'qty' => -3, 'unit_cost_cents' => 20000, 'type' => 'waste', 'reason' => 'Spoilage: left out', 'created_at' => now()]);
        $t = $this->login('boss@example.com');
        $j = $this->withToken($t)->getJson('/api/v1/app/owner/costs?period=7d')->assertOk()->json('wastage');
        $this->assertSame(60000, $j['total_cents']);
        $this->assertSame('Spoilage', $j['by_reason'][0]['name']);
        $this->assertSame('Tomatoes', $j['by_item'][0]['name']);
    }

    public function test_a_viewer_sees_sales_but_not_costs(): void
    {
        $this->user('viewer', ['email' => 'view@example.com']);
        $this->site('AAA');
        $this->postJson('/api/v1/app/auth/login', ['email' => 'view@example.com', 'password' => 'correct-horse-battery', 'app' => 'owner'])->assertOk();
        $t = $this->postJson('/api/v1/app/auth/login', ['email' => 'view@example.com', 'password' => 'correct-horse-battery', 'app' => 'owner'])->json('token');
        $this->withToken($t)->getJson('/api/v1/app/owner/sales')->assertOk();
        $this->withToken($t)->getJson('/api/v1/app/owner/costs')->assertStatus(403);
    }
}
