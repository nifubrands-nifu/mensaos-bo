<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\StoreBrand;
use App\Services\CustomerService;
use App\Services\LoyaltyCampaigns;
use App\Services\LoyaltyService;
use App\Services\MemberIdentity;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** QR identity, the campaign engine, commit/reverse idempotency, and the till's identify/quote calls. */
class LoyaltyEngineTest extends TestCase
{
    private function guest(): Customer
    {
        $m = $this->user('manager');
        $c = app(CustomerService::class)->save($m, null, ['display_name' => 'Amina Otieno']);
        app(LoyaltyService::class)->enroll($m, $c);

        return $c;
    }

    private function campaign(array $def, array $over = []): \App\Models\LoyaltyCampaign
    {
        $svc = app(LoyaltyCampaigns::class);
        $c = $svc->save($this->user('manager'), null, $over + ['code' => 'C'.random_int(100, 999), 'name' => 'Test', 'definition' => $def]);

        return $svc->setStatus($this->user('manager'), $c, 'active');
    }

    public function test_identity_token_is_one_time_and_expires(): void
    {
        [$site, $tok] = $this->site();
        $c = $this->guest();
        $svc = app(MemberIdentity::class);
        $t = $svc->issue($c, null)['token'];
        $card = $svc->resolve($site, $t, 'POS-1');
        $this->assertSame('Amina O.', $card['name']);
        $this->assertArrayNotHasKey('email', $card);
        try {
            $svc->resolve($site, $t, 'POS-2');
            $this->fail('A used code must be refused.');
        } catch (ApiError $e) {
            $this->assertSame('TOKEN_USED', $e->errorCode ?? $e->getCode());
        }
        $t2 = $svc->issue($c, null)['token'];
        DB::table('member_identity_tokens')->update(['expires_at' => now()->subSecond()]);
        $this->expectException(ApiError::class);
        $svc->resolve($site, $t2, null);
    }

    public function test_identity_for_one_store_is_refused_at_another(): void
    {
        [$a] = $this->site('A');
        [$b] = $this->site('B');
        $t = app(MemberIdentity::class)->issue($this->guest(), $a)['token'];
        $this->expectException(ApiError::class);
        app(MemberIdentity::class)->resolve($b, $t, null);
    }

    public function test_discount_bonus_conditions_and_trace(): void
    {
        [$site] = $this->site();
        $c = $this->guest();
        $this->campaign(['mode' => 'all', 'conditions' => [['type' => 'order_amount', 'op' => '>=', 'value' => 100000]], 'actions' => [['type' => 'discount_percent', 'value' => 10], ['type' => 'bonus_points', 'points' => 50]]], ['code' => 'BIG']);
        $svc = app(LoyaltyCampaigns::class);
        $hit = $svc->evaluate($site, $c, ['total_cents' => 200000, 'lines' => []]);
        $this->assertSame(20000, $hit['discount_cents']);
        $this->assertSame(50, $hit['bonus_points']);
        $miss = $svc->evaluate($site, $c, ['total_cents' => 5000, 'lines' => []]);
        $this->assertSame(0, $miss['discount_cents']);
        $this->assertFalse($miss['trace'][0]['applied']);
    }

    public function test_exclusive_and_stack_group(): void
    {
        [$site] = $this->site();
        $c = $this->guest();
        $this->campaign(['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'discount_amount', 'value' => 1000]]], ['code' => 'A1', 'priority' => 1, 'stack_group' => 'G']);
        $this->campaign(['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'discount_amount', 'value' => 5000]]], ['code' => 'A2', 'priority' => 2, 'stack_group' => 'G']);
        $r = app(LoyaltyCampaigns::class)->evaluate($site, $c, ['total_cents' => 100000, 'lines' => []]);
        $this->assertSame(1000, $r['discount_cents']);
    }

    public function test_commit_is_once_per_order_and_reversal_takes_points_back(): void
    {
        [$site] = $this->site();
        $c = $this->guest();
        $camp = $this->campaign(['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'bonus_points', 'points' => 40]]], ['code' => 'WELCOME']);
        $svc = app(LoyaltyCampaigns::class);
        $applied = [['campaign_id' => $camp->id, 'version' => $camp->version, 'discount_cents' => 0]];
        $svc->commit($site, 77, $c, $applied, ['total_cents' => 1000, 'lines' => []]);
        $svc->commit($site, 77, $c, $applied, ['total_cents' => 1000, 'lines' => []]);
        $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
        $this->assertSame(40, (int) LoyaltyLedger::where('loyalty_account_id', $acct->id)->sum('points'));
        $svc->reverseOrder($site, 77);
        $svc->reverseOrder($site, 77);
        $this->assertSame(0, (int) LoyaltyLedger::where('loyalty_account_id', $acct->id)->sum('points'));
    }

    public function test_editing_a_campaign_keeps_the_old_version(): void
    {
        $camp = $this->campaign(['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'bonus_points', 'points' => 10]]], ['code' => 'V']);
        app(LoyaltyCampaigns::class)->save($this->user('manager'), $camp, ['code' => 'V', 'name' => 'Test', 'definition' => ['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'bonus_points', 'points' => 99]]]]);
        $this->assertSame(2, $camp->fresh()->version);
        $old = json_decode(DB::table('loyalty_campaign_versions')->where('campaign_id', $camp->id)->where('version', 1)->value('definition'), true);
        $this->assertSame(10, $old['actions'][0]['points']);
    }

    public function test_till_identify_and_quote_endpoints(): void
    {
        [$site, $tok] = $this->site();
        $c = $this->guest();
        $this->campaign(['mode' => 'all', 'conditions' => [], 'actions' => [['type' => 'discount_percent', 'value' => 10]]], ['code' => 'TEN']);
        $t = app(MemberIdentity::class)->issue($c, $site)['token'];
        $ref = $this->postJson('/api/v1/sync/loyalty/identify', ['token' => $t], $this->bearer($tok))->assertOk()->json('guest.ref');
        $this->postJson('/api/v1/sync/loyalty/identify', ['token' => $t], $this->bearer($tok))->assertStatus(409);
        $this->postJson('/api/v1/sync/loyalty/quote', ['ref' => $ref, 'total_cents' => 10000, 'lines' => []], $this->bearer($tok))->assertOk()->assertJsonPath('discount_cents', 1000);
    }

    public function test_guest_app_brand_is_public_only_when_published(): void
    {
        [$site] = $this->site('KIL');
        $this->getJson('/api/v1/app/member/brand?store=KIL')->assertStatus(404);
        StoreBrand::create(['site_id' => $site->id, 'display_name' => 'Kilimani Cafe', 'primary_color' => '#112233', 'accent_color' => '#FD6E88', 'published' => true, 'version' => 1]);
        $this->getJson('/api/v1/app/member/brand?store=KIL')->assertOk()->assertJsonPath('brand.name', 'Kilimani Cafe');
        $this->getJson('/api/v1/app/member/manifest/KIL')->assertOk()->assertJsonPath('theme_color', '#112233');
    }
}
