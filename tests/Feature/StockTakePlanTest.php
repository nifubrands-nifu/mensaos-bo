<?php

namespace Tests\Feature;

use App\Services\StockTakePlanService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Stock taking is configured first: shifts, how many counts, who is responsible. */
class StockTakePlanTest extends TestCase
{
    private function rule(array $over = []): array
    {
        $mgr = $this->user('manager', ['email' => 'counter@example.com']);
        [$site] = $this->site('AAA');
        $svc = app(StockTakePlanService::class);
        $r = $svc->save($mgr, null, $over + ['site_id' => $site->id, 'name' => 'Closing', 'starts_at' => '22:00', 'ends_at' => '01:00', 'days' => [1, 2, 3, 4, 5, 6, 7], 'takes' => 2, 'user_ids' => [$mgr->id]]);

        return [$mgr, $site, $r, $svc];
    }

    public function test_a_night_shift_belongs_to_the_day_it_started(): void
    {
        [, $site, $r, $svc] = $this->rule();
        $w = $svc->window($r, $site, Carbon::parse('2030-03-05 23:30', 'UTC'));
        $this->assertSame('2030-03-05', $w['date']);
        $after = $svc->window($r, $site, Carbon::parse('2030-03-06 00:40', 'UTC'));
        $this->assertSame('2030-03-05', $after['date']);
        $this->assertNull($svc->window($r, $site, Carbon::parse('2030-03-06 03:00', 'UTC')));
        $this->assertNotNull($svc->window($r, $site, Carbon::parse('2030-03-06 01:20', 'UTC')), 'a count may start in the grace period');
    }

    public function test_only_the_responsible_person_may_start_and_only_the_planned_number(): void
    {
        [$mgr, $site, $r, $svc] = $this->rule();
        $now = Carbon::parse('2030-03-05 23:00', 'UTC');
        $this->assertSame(1, $svc->authorise($mgr, $r->id, $site->id, $now)['take']);
        $other = $this->user('manager', ['email' => 'other@example.com']);
        try {
            $svc->authorise($other, $r->id, $site->id, $now);
            $this->fail('another person must not start it');
        } catch (\App\Support\ApiError $e) {
            $this->assertSame('NOT_RESPONSIBLE', $e->errorCode);
        }
        try {
            $svc->authorise($mgr, $r->id, $site->id, Carbon::parse('2030-03-05 15:00', 'UTC'));
            $this->fail('outside the shift');
        } catch (\App\Support\ApiError $e) {
            $this->assertSame('OUTSIDE_SHIFT', $e->errorCode);
        }
    }

    public function test_the_app_refuses_a_count_when_nothing_is_planned_and_stops_after_the_planned_takes(): void
    {
        $mgr = $this->user('manager', ['email' => 'counter@example.com']);
        [$site] = $this->site('AAA');
        app(\App\Services\PurchasingService::class)->saveStockItem($mgr, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $t = $this->postJson('/api/v1/app/auth/login', ['email' => 'counter@example.com', 'password' => 'correct-horse-battery', 'app' => 'stock'])->json('token');
        $this->withToken($t)->getJson('/api/v1/app/stock/plan')->assertOk()->assertJsonPath('configured', false)->assertJsonCount(0, 'shifts');
        $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => 999])->assertStatus(422)->assertJsonPath('code', 'NOT_PLANNED');
        $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id])->assertStatus(422);

        $rule = app(StockTakePlanService::class)->save($mgr, null, ['site_id' => $site->id, 'name' => 'All day', 'starts_at' => '00:00', 'ends_at' => '23:59', 'days' => [1, 2, 3, 4, 5, 6, 7], 'takes' => 1, 'user_ids' => [$mgr->id]]);
        $plan = $this->withToken($t)->getJson('/api/v1/app/stock/plan')->assertOk()->assertJsonPath('configured', true)->assertJsonPath('shifts.0.takes', 1)->assertJsonPath('shifts.0.can_start', true);
        $id = $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => $rule->id])->assertOk()->json('count.id');
        $first = $this->withToken($t)->getJson("/api/v1/app/stock/counts/$id")->assertOk()->json('count.lines.0.id');
        $this->withToken($t)->putJson("/api/v1/app/stock/counts/$id/lines", ['counts' => [$first => 1]])->assertOk();     // a count needs at least one item counted
        $this->withToken($t)->postJson("/api/v1/app/stock/counts/$id/submit", [])->assertOk();
        $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => $rule->id])->assertStatus(422)->assertJsonPath('code', 'TAKES_DONE');
        $this->withToken($t)->getJson('/api/v1/app/stock/plan')->assertJsonPath('shifts.0.done', 1)->assertJsonPath('shifts.0.can_start', false);
    }

    public function test_setup_checks_its_input(): void
    {
        [$mgr, $site, , $svc] = $this->rule();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'Bad', 'starts_at' => '9am', 'ends_at' => '10:00', 'days' => [1], 'takes' => 1, 'user_ids' => [$mgr->id]]);
    }

    public function test_a_viewer_cannot_be_made_responsible(): void
    {
        [$mgr, $site, , $svc] = $this->rule();
        $viewer = $this->user('viewer', ['email' => 'v@example.com']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->save($mgr, null, ['site_id' => $site->id, 'name' => 'X', 'starts_at' => '06:00', 'ends_at' => '09:00', 'days' => [1], 'takes' => 1, 'user_ids' => [$viewer->id]]);
    }
}
