<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\PurchasingService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phone sign-in (stock app) and the blind stock count over the app API. */
class StockAppApiTest extends TestCase
{
    private int $ruleId = 0;

    private function setup_(): array
    {
        $mgr = $this->user('manager', ['email' => 'counter@example.com']);
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $flour = $p->saveStockItem($mgr, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $milk = $p->saveStockItem($mgr, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l']);
        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $flour->id, 'qty' => 10, 'type' => 'receipt']);
        StockLedger::create(['site_id' => $site->id, 'stock_item_id' => $milk->id, 'qty' => 4, 'type' => 'receipt']);
        DB::table('item_barcodes')->insert(['barcode' => '6001234567890', 'stock_item_id' => $flour->id, 'created_at' => now(), 'updated_at' => now()]);

        // Stock taking is planned first: an all-day shift with five counts, with this manager responsible.
        $this->ruleId = app(\App\Services\StockTakePlanService::class)->save($mgr, null, ['site_id' => $site->id, 'name' => 'All day', 'starts_at' => '00:00', 'ends_at' => '23:59', 'days' => [1, 2, 3, 4, 5, 6, 7], 'takes' => 5, 'user_ids' => [$mgr->id]])->id;

        return [$mgr, $site, $flour, $milk];
    }

    private function token(string $app = 'stock', string $email = 'counter@example.com'): string
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => $app, 'device_name' => 'Phone'])->assertOk()->json('token');
    }

    public function test_sign_in_gives_a_hashed_app_scoped_token(): void
    {
        $this->setup_();
        $t = $this->token();
        $this->assertStringStartsWith('ut_', $t);
        $this->assertDatabaseMissing('user_tokens', ['token_hash' => $t]);
        $this->withToken($t)->getJson('/api/v1/app/auth/me')->assertOk()->assertJsonPath('user.role', 'manager');
        $this->withToken($t)->getJson('/api/v1/app/stock/sites')->assertOk()->assertJsonPath('sites.0.code', 'AAA');
    }

    public function test_wrong_password_lockout_role_and_app_scope(): void
    {
        $this->setup_();
        $this->postJson('/api/v1/app/auth/login', ['email' => 'counter@example.com', 'password' => 'nope', 'app' => 'stock'])->assertStatus(401)->assertJsonPath('code', 'BAD_LOGIN');
        $this->user('viewer', ['email' => 'viewer@example.com']);
        $this->postJson('/api/v1/app/auth/login', ['email' => 'viewer@example.com', 'password' => 'correct-horse-battery', 'app' => 'stock'])->assertStatus(403);
        // a token for the owner app cannot count stock
        $o = $this->token('owner');
        $this->withToken($o)->getJson('/api/v1/app/stock/sites')->assertStatus(403)->assertJsonPath('code', 'WRONG_APP');
        $this->flushHeaders()->getJson('/api/v1/app/stock/sites')->assertStatus(401)->assertJsonPath('code', 'TOKEN_INVALID');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/app/auth/login', ['email' => 'counter@example.com', 'password' => 'x', 'app' => 'stock']);
        }
        $this->postJson('/api/v1/app/auth/login', ['email' => 'counter@example.com', 'password' => 'correct-horse-battery', 'app' => 'stock'])->assertStatus(429)->assertJsonPath('code', 'LOCKED');
    }

    public function test_switching_a_user_off_or_logging_out_kills_the_token(): void
    {
        [$mgr] = $this->setup_();
        $t = $this->token();
        $this->withToken($t)->postJson('/api/v1/app/auth/logout')->assertOk();
        $this->withToken($t)->getJson('/api/v1/app/auth/me')->assertStatus(401);
        $t2 = $this->token();
        $mgr->update(['is_active' => false]);
        $this->withToken($t2)->getJson('/api/v1/app/auth/me')->assertStatus(401);
    }

    public function test_a_count_is_blind_until_submitted_then_shows_variances(): void
    {
        [, $site, $flour] = $this->setup_();
        $t = $this->token();
        $id = $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => $this->ruleId])->assertOk()->assertJsonPath('count.blind', true)->json('count.id');
        $show = $this->withToken($t)->getJson("/api/v1/app/stock/counts/$id")->assertOk();
        $line = collect($show->json('count.lines'))->firstWhere('code', 'FLOUR');
        $this->assertArrayNotHasKey('expected', $line);                      // the counter never sees what the books say
        $this->assertSame(['6001234567890'], $line['barcodes']);
        $milk = collect($show->json('count.lines'))->firstWhere('code', 'MILK');
        $this->withToken($t)->putJson("/api/v1/app/stock/counts/$id/lines", ['counts' => [$line['id'] => 8.5, $milk['id'] => '']])->assertOk()->assertJsonPath('counted', 1);
        $this->withToken($t)->putJson("/api/v1/app/stock/counts/$id/lines", ['counts' => [$line['id'] => 8.5]])->assertOk();    // a replay changes nothing
        $this->withToken($t)->postJson("/api/v1/app/stock/counts/$id/submit")->assertOk()->assertJsonPath('count.status', 'submitted')->assertJsonPath('count.blind', false);
        $after = collect($this->withToken($t)->getJson("/api/v1/app/stock/counts/$id")->json('count.lines'))->firstWhere('code', 'FLOUR');
        $this->assertSame(10.0, (float) $after['expected']);
        $this->assertSame(-1.5, (float) $after['variance']);
        // no further changes once submitted
        $this->withToken($t)->putJson("/api/v1/app/stock/counts/$id/lines", ['counts' => [$line['id'] => 9]])->assertStatus(409);
    }

    public function test_one_count_at_a_time_bad_numbers_and_other_sites_are_refused(): void
    {
        [, $site] = $this->setup_();
        $t = $this->token();
        $id = $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => $this->ruleId])->assertOk()->json('count.id');
        $this->withToken($t)->postJson('/api/v1/app/stock/counts', ['site' => $site->id, 'rule_id' => $this->ruleId])->assertStatus(409)->assertJsonPath('code', 'COUNT_IN_PROGRESS');
        $line = $this->withToken($t)->getJson("/api/v1/app/stock/counts/$id")->json('count.lines.0.id');
        $this->withToken($t)->putJson("/api/v1/app/stock/counts/$id/lines", ['counts' => [$line => -3]])->assertStatus(422);
        $this->withToken($t)->postJson("/api/v1/app/stock/counts/$id/submit")->assertStatus(422);   // nothing counted yet
        // a manager limited to another site cannot touch this count
        [$other] = $this->site('ZZZ');
        $limited = $this->user('manager', ['email' => 'limited@example.com', 'all_sites' => false]);
        $limited->sites()->attach($other->id);
        $lt = $this->token('stock', 'limited@example.com');
        $this->withToken($lt)->getJson("/api/v1/app/stock/counts/$id")->assertStatus(403);
        $this->withToken($lt)->getJson('/api/v1/app/stock/counts')->assertOk()->assertJsonCount(0, 'counts');
    }
}
