<?php

namespace Tests\Feature;

use App\Models\WaiterTeam;
use App\Services\HrService;
use App\Services\WaiterTeamService;
use App\Support\ApiError;
use Tests\TestCase;

/** Waiter teams in the Back Office: setup, one team per waiter, the staff feed to the tills, and the team board. */
class WaiterTeamsTest extends TestCase
{
    private function world(): array
    {
        $mgr = $this->user('manager');
        [$site, $token] = $this->site('AAA');
        $hr = app(HrService::class);
        $title = $hr->saveTitle($mgr, null, ['name' => 'Waiter']);
        $emps = [];
        foreach (['Amina', 'Brian', 'Cheche'] as $n) {
            $e = $hr->save($mgr, null, ['first_name' => $n, 'last_name' => 'Test', 'job_title_id' => $title->id, 'site_id' => $site->id]);
            $hr->act($mgr, $e, 'activate');
            $emps[$n] = $e->refresh();
        }

        return [$mgr, $site, $emps];
    }

    public function test_a_team_holds_waiters_and_a_waiter_is_in_one_team_only(): void
    {
        [$mgr, $site, $e] = $this->world();
        $svc = app(WaiterTeamService::class);
        $lions = $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Lions', 'members' => [$e['Amina']->id, $e['Brian']->id]]);
        $this->assertSame(2, $lions->members()->count());
        $eagles = $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Eagles', 'members' => [$e['Brian']->id, $e['Cheche']->id]]);
        $this->assertSame(1, $lions->members()->count(), 'Brian moved to the Eagles');
        $this->assertSame(['code' => 'TM-'.$eagles->id, 'name' => 'Eagles'], $svc->forEmployee($e['Brian']->id));
        $svc->save($mgr, $lions, ['name' => 'Lions', 'members' => []]);
        $this->assertNull($svc->forEmployee($e['Amina']->id));
        try {
            $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'lions']);
            $this->fail('duplicate name');
        } catch (ApiError $x) {
            $this->assertSame('DUPLICATE', $x->errorCode);
        }
    }

    public function test_only_hr_managers_set_teams_up_and_an_inactive_team_is_not_sent(): void
    {
        [$mgr, $site, $e] = $this->world();
        $svc = app(WaiterTeamService::class);
        try {
            $svc->save($this->user('viewer'), null, ['site_id' => $site->id, 'name' => 'Sneaky']);
            $this->fail('forbidden');
        } catch (ApiError $x) {
            $this->assertSame('FORBIDDEN', $x->errorCode);
        }
        $t = $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Lions', 'members' => [$e['Amina']->id]]);
        $svc->save($mgr, $t, ['name' => 'Lions', 'is_active' => false, 'members' => [$e['Amina']->id]]);
        $this->assertNull($svc->forEmployee($e['Amina']->id));
    }

    public function test_the_staff_feed_carries_the_team_to_the_till(): void
    {
        [$mgr, $site, $e] = $this->world();
        $hr = app(HrService::class);
        $svc = app(WaiterTeamService::class);
        $t = $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Lions', 'members' => [$e['Amina']->id]]);
        $before = $hr->feedFor($site);
        $row = collect($before['staff'])->firstWhere('code', $e['Amina']->number);
        $this->assertSame(['code' => 'TM-'.$t->id, 'name' => 'Lions'], $row['team']);
        $svc->save($mgr, $t, ['name' => 'Lions', 'members' => []]);
        $this->assertNotSame($before['checksum'], $hr->feedFor($site)['checksum'], 'a change of team makes the tills fetch the staff list again');
    }

    public function test_the_team_board_adds_up_the_members_sales(): void
    {
        [$mgr, $site, $e] = $this->world();
        $svc = app(WaiterTeamService::class);
        $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Lions', 'members' => [$e['Amina']->id, $e['Brian']->id]]);
        $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Eagles', 'members' => [$e['Cheche']->id]]);
        foreach ([[$e['Amina'], 30000], [$e['Brian'], 20000], [$e['Cheche'], 90000]] as $i => [$emp, $cents]) {
            \Illuminate\Support\Facades\DB::table('sales')->insert(['site_id' => $site->id, 'status' => 'closed', 'business_date' => now()->toDateString(), 'waiter' => $emp->display_name, 'total_cents' => $cents,
                'pos_order_id' => 100 + $i, 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $board = $svc->board($mgr, now()->startOfMonth()->toDateString(), now()->toDateString());
        $this->assertSame(['Eagles', 'Lions'], array_map(fn ($b) => $b['team']->name, $board), 'best first');
        $this->assertSame(90000, $board[0]['cents']);
        $this->assertSame(50000, $board[1]['cents']);
        $this->assertSame(2, $board[1]['orders']);
        $this->assertSame(25000, $board[1]['avg_cents']);
    }

    public function test_the_teams_page_and_save_form_work(): void
    {
        [$mgr, $site, $e] = $this->world();
        $this->actingAs($mgr)->get(route('hr.teams'))->assertOk()->assertSee('Waiter teams')->assertSee('Amina Test');
        $this->actingAs($mgr)->post(route('hr.teams.create'), ['site_id' => $site->id, 'name' => 'Lions', 'is_active' => 1, 'members' => [$e['Amina']->id]])->assertRedirect();
        $t = WaiterTeam::firstOrFail();
        $this->actingAs($mgr)->get(route('hr.teams'))->assertOk()->assertSee('Lions');
        $this->actingAs($mgr)->post(route('hr.teams.save', $t), ['name' => 'Lions', 'members' => []])->assertRedirect();
        $this->assertSame(0, $t->members()->count());
        $this->actingAs($mgr)->delete(route('hr.teams.delete', $t))->assertRedirect();
        $this->assertSame(0, WaiterTeam::count());
    }
}
