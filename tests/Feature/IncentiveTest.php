<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\IncentiveAccrual;
use App\Models\IncentiveProgram;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Site;
use App\Models\User;
use App\Services\IncentiveService;
use Tests\TestCase;

class IncentiveTest extends TestCase
{
    private function admin(): User
    {
        return $this->user('owner');
    }

    private function sale(Site $site, string $waiter, int $shift, array $lines, int $order, string $date = '2028-12-05'): void
    {
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => $order, 'status' => 'closed', 'waiter' => $waiter, 'pos_shift_id' => $shift, 'closed_at' => $date.' 20:00:00', 'business_date' => $date, 'total_cents' => array_sum(array_column($lines, 2))]);
        foreach ($lines as [$name, $cat, $total, $qty, $place]) {
            SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => $name, 'category' => $cat, 'qty' => $qty, 'unit_cents' => intdiv($total, max(1, $qty)), 'total_cents' => $total, 'production_place' => $place]);
        }
    }

    private function program(array $over): IncentiveProgram
    {
        return app(IncentiveService::class)->save($this->admin(), null, $over + ['name' => 'P', 'basis' => 'personal', 'mode' => 'revenue', 'period' => 'shift', 'employees' => [Employee::first()->id]]);
    }

    private function setup_(): array
    {
        [$site] = $this->site('INC');
        $e = Employee::create(['first_name' => 'Amina', 'last_name' => 'Otieno', 'display_name' => 'Amina Otieno', 'status' => 'active']);

        return [$site, $e];
    }

    public function test_percent_by_revenue_threshold_per_shift_and_recalculation_does_not_duplicate(): void
    {
        [$site, $e] = $this->setup_();
        $this->sale($site, 'Amina Otieno', 7, [['Steak', 'Food', 6000000, 4, 'kitchen']], 1);
        $p = $this->program(['tiers' => [['from' => '10000', 'percent' => 2], ['from' => '50000', 'percent' => 4]]]);
        $rows = app(IncentiveService::class)->calculate($p, '2028-12-01', '2028-12-31');
        $this->assertSame(240000, $rows[0]['amount_cents']);   // 4% of 60,000.00
        app(IncentiveService::class)->calculate($p, '2028-12-01', '2028-12-31');
        $this->assertSame(1, IncentiveAccrual::count());
    }

    public function test_quantity_bonus_drops_fractions_and_fixed_amount_tier_pays_once(): void
    {
        [$site, $e] = $this->setup_();
        $this->sale($site, 'Amina Otieno', 7, [['Tiramisu', 'Dessert', 150000, 25, null]], 1);
        $q = $this->program(['name' => 'Desserts', 'mode' => 'quantity', 'rules' => [['match' => 'Dessert', 'every' => 10, 'amount' => '100']]]);
        $this->assertSame(20000, app(IncentiveService::class)->calculate($q, '2028-12-01', '2028-12-31', false)[0]['amount_cents']);   // 2 whole tens
        $o = $this->program(['name' => 'Target', 'unit' => 'amount', 'once' => '1', 'tiers' => [['from' => '1000', 'amount' => '50'], ['from' => '1200', 'amount' => '80']]]);
        $this->assertSame(8000, app(IncentiveService::class)->calculate($o, '2028-12-01', '2028-12-31', false)[0]['amount_cents']);
    }

    public function test_sales_at_a_place_credit_everyone_or_split_and_information_is_not_payable(): void
    {
        [$site, $e] = $this->setup_();
        $b = Employee::create(['first_name' => 'Brian', 'last_name' => 'Kamau', 'display_name' => 'Brian Kamau', 'status' => 'active']);
        $this->sale($site, 'Someone Else', 7, [['Grill', 'Food', 100000, 1, 'grill'], ['Beer', 'Drinks', 50000, 1, 'bar']], 1);
        $mk = fn ($share, $kind = 'pay') => $this->program(['name' => 'Chef', 'basis' => 'place', 'place' => 'grill', 'mode' => 'fixed', 'unit' => 'percent', 'fixed_percent' => 10, 'share' => $share, 'kind' => $kind, 'employees' => [$e->id, $b->id]]);
        $all = app(IncentiveService::class)->calculate($mk('everyone'), '2028-12-01', '2028-12-31', false);
        $this->assertSame([10000, 10000], array_column($all, 'amount_cents'));
        $split = app(IncentiveService::class)->calculate($mk('split'), '2028-12-01', '2028-12-31', false);
        $this->assertSame(10000, array_sum(array_column($split, 'amount_cents')));
        $info = app(IncentiveService::class)->calculate($mk('everyone', 'info'), '2028-12-01', '2028-12-31', false);
        $this->assertFalse($info[0]['payable']);
    }

    public function test_screens_render_and_a_programme_is_validated(): void
    {
        [$site, $e] = $this->setup_();
        $u = $this->admin();
        $this->actingAs($u)->get(route('incentives.index'))->assertOk();
        $this->actingAs($u)->get(route('incentives.new'))->assertOk();
        $this->actingAs($u)->post(route('incentives.save'), ['name' => 'x', 'mode' => 'revenue', 'employees' => [$e->id]])->assertSessionHasErrors();
    }
}
