<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Sale;
use App\Services\HrService;
use App\Services\LeaveService;
use Tests\TestCase;

/** The staff phone app: own profile, performance, leaderboard, leave and schedule. */
class StaffAppApiTest extends TestCase
{
    private function login(string $email, string $app = 'staff')
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => $app]);
    }

    /** @return array{0: string, 1: Employee, 2: \App\Models\User, 3: \App\Models\Site} token of a waiter linked to a login */
    private function world(): array
    {
        $hr = $this->user('hr');
        $mgr = $this->user('manager');
        $me = $this->user('staff', ['email' => 'amina@example.com', 'all_sites' => false]);
        [$site] = $this->site('AAA');
        $dept = Department::create(['name' => 'Service']);
        $hrs = app(HrService::class);
        $e = $hrs->save($mgr, null, ['first_name' => 'Amina', 'last_name' => 'Wanjiru', 'site_id' => $site->id]);
        $e->update(['status' => 'active', 'user_id' => $me->id, 'department_id' => $dept->id, 'email' => 'amina@example.com']);
        $type = LeaveType::create(['code' => 'ANNUAL', 'name' => 'Annual leave', 'is_paid' => true, 'annual_days' => 21, 'is_active' => true]);
        app(LeaveService::class)->adjust($hr, $e, $type->id, 10, 'Opening balance');
        $t = $this->login('amina@example.com')->assertOk()->json('token');

        return [$t, $e, $hr, $site];
    }

    public function test_a_login_not_linked_to_an_employee_cannot_use_the_app(): void
    {
        $this->user('staff', ['email' => 'nobody@example.com']);
        $this->login('nobody@example.com')->assertStatus(403)->assertJsonPath('code', 'NO_EMPLOYEE');
    }

    public function test_home_profile_and_schedule(): void
    {
        [$t, $e] = $this->world();
        $h = $this->withToken($t)->getJson('/api/v1/app/staff/home')->assertOk();
        $this->assertSame('Amina', $h->json('me.first_name'));
        $this->assertSame('service', mb_strtolower($h->json('me.department')));
        $this->assertSame('sales', $h->json('week.kind'));
        $this->assertSame(10.0, (float) $h->json('balances.0.balance'));
        $p = $this->withToken($t)->getJson('/api/v1/app/staff/profile')->assertOk();
        $this->assertSame('Amina Wanjiru', $p->json('profile.name'));
        $this->withToken($t)->getJson('/api/v1/app/staff/schedule')->assertOk()->assertJsonStructure(['shifts', 'leave', 'holidays']);
    }

    public function test_performance_counts_only_my_own_sales_and_the_board_ranks_the_department(): void
    {
        [$t, $e, , $site] = $this->world();
        $hrs = app(HrService::class);
        $mgr = $this->user('manager');
        $dept = $e->department_id;
        $other = $hrs->save($mgr, null, ['first_name' => 'Brian', 'last_name' => 'Otieno', 'site_id' => $site->id]);
        $other->update(['status' => 'active', 'department_id' => $dept]);
        $mk = fn (int $n, string $waiter, int $cents) => Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'currency' => 'KES', 'total_cents' => $cents, 'paid_cents' => $cents, 'waiter' => $waiter]);
        $mk(1, 'Amina Wanjiru', 50000);
        $mk(2, 'Amina Wanjiru', 30000);
        $mk(3, 'Brian Otieno', 200000);
        $perf = $this->withToken($t)->getJson('/api/v1/app/staff/performance?period=quarter')->assertOk();
        $this->assertSame(80000, $perf->json('sales.total_cents'));
        $this->assertSame(2, $perf->json('sales.orders'));
        $this->assertSame(2, $perf->json('rank.position'));
        $b = $this->withToken($t)->getJson('/api/v1/app/staff/leaderboard?period=quarter')->assertOk();
        $rows = $b->json('boards.0.rows');
        $this->assertSame(['Brian Otieno', 'Amina Wanjiru'], array_column($rows, 'name'));
        $this->assertTrue($rows[1]['me']);
        $this->assertArrayNotHasKey('email', $rows[0]);
    }

    public function test_leave_can_be_requested_and_withdrawn_by_the_employee_without_hr_rights(): void
    {
        [$t, $e] = $this->world();
        $type = LeaveType::first()->id;
        $day = now()->addDays(10)->next(\Carbon\Carbon::TUESDAY)->toDateString();
        $r = $this->withToken($t)->postJson('/api/v1/app/staff/leave', ['leave_type_id' => $type, 'from' => $day, 'to' => $day, 'note' => 'Family'])->assertOk();
        $this->assertSame('requested', $r->json('status'));
        $l = $this->withToken($t)->getJson('/api/v1/app/staff/leave')->assertOk();
        $this->assertCount(1, $l->json('requests'));
        $this->withToken($t)->postJson('/api/v1/app/staff/leave/'.$r->json('id').'/cancel', [])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->withToken($t)->postJson('/api/v1/app/staff/leave/'.$r->json('id').'/cancel', [])->assertStatus(409);
    }

    public function test_leave_beyond_the_balance_is_refused_and_someone_elses_request_cannot_be_withdrawn(): void
    {
        [$t, $e, $hr, $site] = $this->world();
        $type = LeaveType::first()->id;
        $from = now()->addDays(20)->toDateString();
        $to = now()->addDays(60)->toDateString();
        $this->withToken($t)->postJson('/api/v1/app/staff/leave', ['leave_type_id' => $type, 'from' => $from, 'to' => $to])->assertStatus(422);
        $mgr = $this->user('manager');
        $other = app(HrService::class)->save($mgr, null, ['first_name' => 'Zed', 'last_name' => 'Other', 'site_id' => $site->id]);
        $other->update(['status' => 'active']);
        app(LeaveService::class)->adjust($hr, $other, $type, 5, 'Opening');
        $day = now()->addDays(5)->next(\Carbon\Carbon::TUESDAY);
        while ($day->isWeekend()) {                                                  // a rest day has no working days to take
            $day->addDay();
        }
        $theirs = app(LeaveService::class)->request($hr, $other, $type, $day->toDateString(), $day->toDateString(), false, null);
        $this->withToken($t)->postJson('/api/v1/app/staff/leave/'.$theirs->id.'/cancel', [])->assertStatus(404);
    }

    public function test_the_other_apps_still_need_their_permission(): void
    {
        $this->world();
        $this->login('amina@example.com', 'owner')->assertStatus(403);
        $this->login('amina@example.com', 'stock')->assertStatus(403);
    }
}
