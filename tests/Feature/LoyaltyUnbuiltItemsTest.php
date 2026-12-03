<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Setting;
use App\Services\AssistedLookup;
use App\Services\BirthdayReminders;
use App\Services\CustomerFeedService;
use App\Services\LoyaltyCampaigns;
use App\Services\LoyaltyPeriodic;
use App\Services\LoyaltyService;
use App\Services\MfaService;
use App\Services\Totp;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Coupons, gift-card series, surcharges, item discounts, scheduled actions, birthday lists, phone OTP, MFA and visited-only sync. Written but never run where this was built. */
class LoyaltyUnbuiltItemsTest extends TestCase
{
    private function member(string $name = 'Ann Guest'): array
    {
        \App\Models\LoyaltyRule::firstOrCreate(['effective_from' => '2020-01-01'], ['earn_unit_cents' => 100, 'points_per_unit' => 1, 'redeem_value_cents' => 50, 'min_redeem_points' => 10]);
        $c = Customer::create(['display_name' => $name, 'type' => 'person', 'source' => 'test']);
        $c->update(['number' => 'CUS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);
        $a = LoyaltyAccount::create(['customer_id' => $c->id, 'enrolled_on' => '2020-01-01']);

        return [$c, $a];
    }

    private function eval1(array $def, ?Customer $c = null, array $order = []): array
    {
        [$site] = $this->site();
        $svc = app(LoyaltyCampaigns::class);
        $list = [['id' => 1, 'code' => 'T', 'name' => 'T', 'version' => 1, 'stack_group' => null, 'exclusive' => false, 'definition' => $svc->cleanDefinition($def)]];

        return $svc->evaluate($site, $c, $order + ['order_type' => 'dine_in', 'total_cents' => 10000, 'lines' => []], $list);
    }

    public function test_item_discount_takes_percent_or_amount_off_chosen_items_only(): void
    {
        $lines = [['id' => 1, 'sku' => 'LATTE', 'category' => 'Drinks', 'qty' => 2, 'unit_price_cents' => 500, 'mod_cents' => 100], ['id' => 2, 'sku' => 'CAKE', 'category' => 'Food', 'qty' => 1, 'unit_price_cents' => 800, 'mod_cents' => 0]];
        $r = $this->eval1(['conditions' => [], 'actions' => [['type' => 'item_discount', 'skus' => ['latte'], 'percent' => 10]]], null, ['total_cents' => 1800 + 200, 'lines' => $lines]);
        $this->assertSame(100, $r['discount_cents'], '10% of the 500 base price x 2; modifiers are left alone');
        $r = $this->eval1(['conditions' => [], 'actions' => [['type' => 'item_discount', 'categories' => ['food'], 'amount' => 300, 'include_modifiers' => true]]], null, ['total_cents' => 2000, 'lines' => $lines]);
        $this->assertSame(300, $r['discount_cents']);
        $r = $this->eval1(['conditions' => [], 'actions' => [['type' => 'item_discount', 'skus' => ['LATTE'], 'amount' => 900]]], null, ['total_cents' => 2000, 'lines' => $lines]);
        $this->assertSame(1000, $r['discount_cents'], 'a per-item amount is capped at the item price');
    }

    public function test_surcharges_and_custom_discount_allowance(): void
    {
        $r = $this->eval1(['conditions' => [], 'actions' => [['type' => 'surcharge_amount', 'value' => 250], ['type' => 'surcharge_percent', 'value' => 10, 'max_cents' => 600], ['type' => 'custom_discount', 'percent' => 15]]]);
        $this->assertSame(250 + 600, $r['surcharge_cents'], '10% of 10000 is capped at 600');
        $this->assertEquals(15.0, $r['custom_discount_percent']);
        $this->assertSame(0, $r['discount_cents']);
    }

    public function test_new_actions_are_validated(): void
    {
        $svc = app(LoyaltyCampaigns::class);
        foreach ([['type' => 'item_discount', 'percent' => 10], ['type' => 'item_discount', 'skus' => ['A']], ['type' => 'surcharge_amount', 'value' => 0], ['type' => 'surcharge_percent', 'value' => 101], ['type' => 'custom_discount', 'percent' => 0], ['type' => 'auto_topup', 'amount' => 100], ['type' => 'auto_topup', 'program' => 'W', 'amount' => 0]] as $bad) {
            try {
                $svc->cleanDefinition(['conditions' => [], 'actions' => [$bad]]);
                $this->fail('accepted '.json_encode($bad));
            } catch (ApiError) {
                $this->addToAssertionCount(1);
            }
        }
        $ok = $svc->cleanDefinition(['conditions' => [], 'actions' => [['type' => 'auto_topup', 'program' => 'w', 'amount' => 5000, 'every' => 'month', 'on' => 40, 'at' => '9:99']]]);
        $this->assertSame('W', $ok['actions'][0]['program']);
        $this->assertSame(31, $ok['actions'][0]['on']);
        $this->assertSame('06:00', $ok['actions'][0]['at']);
    }

    public function test_coupon_condition_needs_the_guest_to_hold_one_and_commit_spends_it_once(): void
    {
        [$c] = $this->member();
        $def = ['conditions' => [['type' => 'coupon', 'codes' => ['spring']]], 'actions' => [['type' => 'discount_amount', 'value' => 500]]];
        $this->assertSame(0, $this->eval1($def, $c)['discount_cents'], 'no coupon yet');
        $v = DB::table('vouchers')->insertGetId(['code' => 'SPR-1', 'kind' => 'amount', 'value_cents' => 1, 'min_spend_cents' => 0, 'max_uses' => 1, 'uses' => 0, 'customer_id' => $c->id, 'campaign' => 'Spring', 'status' => 'issued', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(500, $this->eval1($def, $c)['discount_cents']);

        [$site] = $this->site('C2');
        $camp = \App\Models\LoyaltyCampaign::create(['code' => 'CPN', 'name' => 'Coupon', 'status' => 'active', 'version' => 1, 'priority' => 1, 'definition' => app(LoyaltyCampaigns::class)->cleanDefinition($def)]);
        DB::table('loyalty_campaign_versions')->insert(['campaign_id' => $camp->id, 'version' => 1, 'name' => 'Coupon', 'definition' => json_encode($camp->definition), 'created_at' => now()]);
        $svc = app(LoyaltyCampaigns::class);
        $svc->commit($site, 900, $c, [['campaign_id' => $camp->id, 'version' => 1, 'discount_cents' => 500]], ['order_type' => 'dine_in', 'total_cents' => 10000, 'lines' => []]);
        $svc->commit($site, 900, $c, [['campaign_id' => $camp->id, 'version' => 1, 'discount_cents' => 500]], ['order_type' => 'dine_in', 'total_cents' => 10000, 'lines' => []]);
        $this->assertSame(1, (int) DB::table('vouchers')->where('id', $v)->value('uses'));
        $this->assertSame(1, DB::table('voucher_redemptions')->where('voucher_id', $v)->count());
        $this->assertSame(0, $this->eval1($def, $c)['discount_cents'], 'the coupon is spent');
    }

    public function test_gift_card_series_condition(): void
    {
        $def = ['conditions' => [['type' => 'gift_card_series', 'codes' => ['xmas']]], 'actions' => [['type' => 'discount_amount', 'value' => 200]]];
        $this->assertSame(200, $this->eval1($def, null, ['gift_card_series' => 'XMAS'])['discount_cents']);
        $this->assertSame(0, $this->eval1($def, null, ['gift_card_series' => 'OTHER'])['discount_cents']);
        $this->assertSame(0, $this->eval1($def)['discount_cents']);
    }

    public function test_periodic_due_rules(): void
    {
        $p = new LoyaltyPeriodic;
        $this->assertTrue($p->due(['every' => 'month', 'on' => 1, 'at' => '03:00'], Carbon::parse('2026-12-01 03:00')));
        $this->assertFalse($p->due(['every' => 'month', 'on' => 1, 'at' => '03:00'], Carbon::parse('2026-12-01 02:59')));
        $this->assertTrue($p->due(['every' => 'month', 'on' => 31, 'at' => '00:00'], Carbon::parse('2027-02-28 10:00')), 'day 31 falls on the last day of a short month');
        $this->assertTrue($p->due(['every' => 'week', 'on' => 1, 'at' => '00:00'], Carbon::parse('2026-11-30 10:00')));
        $this->assertFalse($p->due(['every' => 'week', 'on' => 1, 'at' => '00:00'], Carbon::parse('2026-12-01 10:00')));
    }

    public function test_zero_out_points_runs_once_per_day(): void
    {
        [$site] = $this->site();
        [$c, $a] = $this->member();
        LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'bonus', 'points' => 120, 'source_key' => 'seed:1', 'reason' => 'seed']);
        $def = app(LoyaltyCampaigns::class)->cleanDefinition(['conditions' => [], 'actions' => [['type' => 'zero_out_points', 'every' => 'day', 'at' => '00:00']]]);
        \App\Models\LoyaltyCampaign::create(['code' => 'ZERO', 'name' => 'Zero', 'status' => 'active', 'version' => 1, 'priority' => 1, 'definition' => $def]);
        $now = Carbon::parse('2026-12-01 10:00');
        $r = (new LoyaltyPeriodic)->run($now);
        $this->assertSame(1, $r['done']);
        $this->assertSame(0, app(LoyaltyService::class)->balance($a));
        LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'bonus', 'points' => 30, 'source_key' => 'seed:2', 'reason' => 'seed']);
        $r2 = (new LoyaltyPeriodic)->run($now);
        $this->assertSame(0, $r2['done'], 'the same day never runs twice');
        $this->assertSame(30, app(LoyaltyService::class)->balance($a));
    }

    public function test_totp_matches_rfc6238_vectors_and_codes_cannot_be_replayed(): void
    {
        $secret = Totp::base32('12345678901234567890');
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame(intdiv(59, 30), Totp::verify($secret, '287082', 59));
        $this->assertNull(Totp::verify($secret, '287082', 59 + 300));

        $u = $this->user();
        $m = app(MfaService::class);
        $s = $m->begin($u);
        $this->assertFalse($m->enrolled($u));
        $code = Totp::code($s, intdiv(time(), 30));
        $this->assertTrue($m->check($u, $code, true));
        $this->assertTrue($m->enrolled($u));
        $this->assertFalse($m->check($u, $code), 'the same code twice is refused');
    }

    public function test_assisted_lookup_is_generic_expires_and_limits_tries(): void
    {
        [$site] = $this->site();
        [$c] = $this->member('Phone Guest');
        \App\Models\CustomerContact::create(['customer_id' => $c->id, 'kind' => 'phone', 'value' => '0712345678', 'normalized' => '254712345678', 'is_primary' => true, 'is_active' => true]);
        $svc = app(AssistedLookup::class);
        $this->assertSame($svc->start($site, '0799000111')['sent'], $svc->start($site, '0712345678')['sent'], 'a known and an unknown number answer alike');
        $this->assertSame(1, DB::table('outbound_messages')->where('kind', 'otp')->count(), 'only the known number was texted');
        $this->expectException(ApiError::class);
        try {
            $svc->verify($site, '0712345678', '000000');
        } finally {
            $row = DB::table('customer_assist_codes')->where('phone', '254712345678')->first();
            $this->assertSame(1, (int) $row->attempts);
        }
    }

    public function test_birthday_list_and_due_run(): void
    {
        Mail::fake();
        [$site] = $this->site();
        [$c] = $this->member('Bday Guest');
        [$far] = $this->member('Far Guest');
        $c->update(['birthday' => '1990-12-03']);
        $far->update(['birthday' => '1990-06-20']);
        foreach ([$c, $far] as $i => $g) {
            DB::table('sales')->insert(['site_id' => $site->id, 'pos_order_id' => 10 + $i, 'status' => 'closed', 'customer_id' => $g->id, 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $svc = app(BirthdayReminders::class);
        $list = $svc->upcoming($site, 7, Carbon::parse('2026-11-28'));
        $this->assertSame(['Bday Guest'], array_column($list, 'name'));
        $this->assertSame([], $svc->upcoming($site, 3, Carbon::parse('2026-11-28')));

        $svc->save($site, ['enabled' => true, 'interval_days' => 7, 'days_ahead' => 7, 'recipient' => 'mgr@example.com']);
        $this->assertSame(1, $svc->runDue());
        $this->assertSame(0, $svc->runDue(), 'the next send is booked, so a second run the same day does nothing');
        Mail::assertSentCount(1);
        $this->expectException(ApiError::class);
        $svc->save($site, ['enabled' => true, 'interval_days' => 60, 'days_ahead' => 7, 'recipient' => 'mgr@example.com']);
    }

    public function test_visited_only_customer_feed(): void
    {
        [$a] = $this->site('A1');
        [$b] = $this->site('B1');
        [$c1] = $this->member('Visited');
        [$c2] = $this->member('Elsewhere');
        DB::table('sales')->insert(['site_id' => $a->id, 'pos_order_id' => 1, 'status' => 'closed', 'customer_id' => $c1->id, 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $names = fn ($f) => collect($f['customers'])->pluck('name')->all();
        $this->assertEqualsCanonicalizing(['Visited', 'Elsewhere'], $names(app(CustomerFeedService::class)->feed($a)));
        Setting::put('customer_sync_scope', 'visited');
        $this->assertSame(['Visited'], $names(app(CustomerFeedService::class)->feed($a)));
        $this->assertSame([], $names(app(CustomerFeedService::class)->feed($b)));
    }
}
