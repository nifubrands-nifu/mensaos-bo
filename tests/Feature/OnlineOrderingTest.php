<?php

namespace Tests\Feature;

use App\Models\OnlineOrder;
use App\Models\Site;
use App\Models\Website;
use App\Services\Geo;
use App\Services\OnlineOrderService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OnlineOrderingTest extends TestCase
{
    private function zone(array $data, string $name = 'Zone'): \App\Models\ConfigEntry
    {
        return \App\Models\ConfigEntry::create(['entity' => 'delivery_zone', 'code' => strtoupper(substr($name, 0, 4)), 'name' => $name, 'data' => $data, 'is_active' => true, 'revision' => 1]);
    }

    private function order(Site $s, array $over = []): OnlineOrder
    {
        static $n = 0;
        $w = Website::firstOrCreate(['slug' => 'main'], ['name' => 'Main', 'mode' => 'delivery', 'site_id' => $s->id, 'is_active' => true, 'payments' => ['cash']]);

        return OnlineOrder::create($over + ['number' => 'W'.(++$n), 'token' => bin2hex(random_bytes(8)), 'website_id' => $w->id, 'site_id' => $s->id, 'mode' => 'pickup', 'status' => 'new',
            'customer' => ['name' => 'Ann', 'phone' => '0712345678'], 'lines' => [['sku' => 'TEA', 'name' => 'Tea', 'size' => '', 'qty' => 1, 'unit' => 100, 'total' => 100, 'note' => '']],
            'subtotal_cents' => 10000, 'fee_cents' => 0, 'total_cents' => 10000, 'payment_method' => 'cash', 'payment_status' => 'unpaid']);
    }

    public function test_geo_distance_and_polygon(): void
    {
        $this->assertEqualsWithDelta(1112, Geo::metres(0, 0, 0.01, 0), 5);   // 0.01 degree of latitude is about 1.1 km
        $sq = Geo::polygon("0,0\n0,2\n2,2\n2,0");
        $this->assertTrue(Geo::inside(1, 1, $sq));
        $this->assertFalse(Geo::inside(3, 1, $sq));
        $this->assertNull(Geo::polygon("0,0\nnot a point"));
    }

    public function test_zone_by_radius_polygon_and_district(): void
    {
        [$site] = $this->site();
        $site->update(['latitude' => -1.2921, 'longitude' => 36.8219]);
        $svc = app(OnlineOrderService::class);
        $this->zone(['shape' => 'radius', 'radius_m' => 2000, 'priority' => 1], 'Near');
        $this->zone(['shape' => 'district', 'areas' => 'Westlands, Kilimani', 'priority' => 2], 'Districts');
        $this->assertSame('Near', $svc->zoneFor($site->refresh(), -1.2925, 36.8225, null)?->name);
        $this->assertNull($svc->zoneFor($site, -1.40, 36.95, null), 'far away and no district');
        $this->assertSame('Districts', $svc->zoneFor($site, null, null, ' westlands ')?->name);
    }

    public function test_fee_tiers_free_over_flat_and_peak(): void
    {
        $svc = app(OnlineOrderService::class);
        $tiers = $this->zone(['fee_tiers' => "0 | 200\n1000 | 100\n2000 | 0"], 'Tiered');
        $this->assertEquals(200, $svc->feeFor($tiers, 500));
        $this->assertEquals(100, $svc->feeFor($tiers, 1500));
        $this->assertEquals(0, $svc->feeFor($tiers, 2500));
        $flat = $this->zone(['fee' => 150, 'free_over' => 3000], 'Flat');
        $this->assertEquals(150, $svc->feeFor($flat, 2999));
        $this->assertEquals(0, $svc->feeFor($flat, 3000));
        $peak = $this->zone(['fee' => 100, 'peak_from' => '18:00', 'peak_to' => '21:00', 'peak_extra' => 50], 'Peak');
        $this->assertEquals(150, $svc->feeFor($peak, 10, \Illuminate\Support\Carbon::parse('2026-11-26 19:00')));
        $this->assertEquals(100, $svc->feeFor($peak, 10, \Illuminate\Support\Carbon::parse('2026-11-26 12:00')));
    }

    public function test_till_pulls_acks_and_reports_states(): void
    {
        [$site, $token] = $this->site();
        [, $other] = $this->site('OTHR');
        $paid = $this->order($site, ['payment_method' => 'mpesa', 'payment_status' => 'paid']);
        $this->order($site, ['payment_method' => 'mpesa', 'payment_status' => 'pending']);   // money not confirmed: not offered
        $res = $this->withToken($token)->getJson('/api/v1/sync/online-orders')->assertOk();
        $this->assertSame(1, collect($res->json('orders'))->where('ref', $paid->number)->count());
        $this->assertCount(1, $res->json('orders'), 'the unconfirmed M-Pesa order is not offered');
        $this->withToken($other)->getJson('/api/v1/sync/online-orders')->assertOk()->assertJsonCount(0, 'orders');   // another outlet sees nothing
        $this->withToken($token)->postJson('/api/v1/sync/online-orders/ack', ['refs' => [$paid->number]])->assertOk()->assertJsonPath('acked', 1);
        $this->withToken($token)->getJson('/api/v1/sync/online-orders')->assertOk()->assertJsonCount(0, 'orders');
        $this->withToken($token)->postJson('/api/v1/sync/online-orders/states', ['states' => [$paid->number => 'ready', 'nope' => 'ready']])->assertOk();
        $this->assertSame('ready', $paid->refresh()->status);
        $this->withToken($token)->postJson('/api/v1/sync/online-orders/states', ['states' => [$paid->number => 'bogus']])->assertOk();
        $this->assertSame('ready', $paid->refresh()->status, 'an unknown state is ignored');
    }

    public function test_public_page_rules(): void
    {
        [$site] = $this->site();
        Website::create(['name' => 'Menu', 'slug' => 'menu', 'mode' => 'qr_menu', 'site_id' => $site->id, 'is_active' => true]);
        Website::create(['name' => 'Off', 'slug' => 'off', 'mode' => 'delivery', 'site_id' => $site->id, 'is_active' => false, 'payments' => ['cash']]);
        $this->get('/w/menu')->assertOk();
        $this->get('/w/off')->assertNotFound();
        $this->get('/w/missing')->assertNotFound();
        $this->postJson('/w/menu/quote', ['lines' => [['sku' => 'X', 'qty' => 1]]])->assertNotFound();   // a browse-only menu takes no orders
    }

    /** A burger with a required Cooking group (one) and an optional Extras group (up to two), on a dine-in website. */
    private function burgerSite(string $mode = 'dine_in'): array
    {
        [$site, $token] = $this->site();
        $mk = fn (string $entity, string $code, array $data, string $name = '') => \App\Models\ConfigEntry::create(['entity' => $entity, 'code' => $code, 'name' => $name ?: $code, 'data' => $data, 'is_active' => true, 'revision' => 1]);
        $mk('modifier_group', 'COOK', ['min_select' => 1, 'max_select' => 1, 'options' => "Rare\nMedium | 0 | default\nWell done"], 'Cooking');
        $mk('modifier_group', 'XTRA', ['min_select' => 0, 'max_select' => 2, 'options' => "Cheese | 1.50\nBacon | 2\nEgg | 1"], 'Extras');
        $mk('item', 'BURGER', ['modifier_groups' => ['COOK', 'XTRA']], 'Burger');
        $mk('price_list', 'STD', ['is_default' => true], 'Standard');
        $mk('list_price', 'STD-BURGER', ['price_list' => 'STD', 'sku' => 'BURGER', 'price' => 10]);
        $w = Website::create(['name' => 'Cafe', 'slug' => 'cafe', 'mode' => $mode, 'site_id' => $site->id, 'is_active' => true, 'payments' => ['cash'], 'user_fields' => []]);

        return [$w, $site, $token];
    }

    public function test_modifier_choices_are_checked_and_priced_on_the_server(): void
    {
        [$w] = $this->burgerSite();
        $svc = app(OnlineOrderService::class);
        $line = fn (array $mods) => ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 2, 'mods' => $mods]]];
        $q = $svc->quote($w, $line([['group' => 'COOK', 'option' => 'Rare'], ['group' => 'XTRA', 'option' => 'Cheese'], ['group' => 'XTRA', 'option' => 'Bacon']]));
        $this->assertEquals(2 * (10 + 1.5 + 2), $q['subtotal'], 'extras are added to each portion');
        $this->assertSame('Rare', $q['lines'][0]['mods'][0]['option']);
        foreach ([
            'missing required group' => [],
            'two of a one-only group' => [['group' => 'COOK', 'option' => 'Rare'], ['group' => 'COOK', 'option' => 'Medium']],
            'too many extras' => [['group' => 'COOK', 'option' => 'Rare'], ['group' => 'XTRA', 'option' => 'Cheese'], ['group' => 'XTRA', 'option' => 'Bacon'], ['group' => 'XTRA', 'option' => 'Egg']],
            'option that does not exist' => [['group' => 'COOK', 'option' => 'Rare'], ['group' => 'XTRA', 'option' => 'Gold leaf']],
            'group the item does not offer' => [['group' => 'COOK', 'option' => 'Rare'], ['group' => 'NOPE', 'option' => 'x']],
        ] as $why => $mods) {
            try {
                $svc->quote($w, $line($mods));
                $this->fail("should refuse: $why");
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_general_qr_makes_a_tab_with_name_and_table_number(): void
    {
        [$w, $site, $token] = $this->burgerSite();
        $svc = app(OnlineOrderService::class);
        $base = ['general' => true, 'lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Medium']]]], 'payment_method' => 'cash'];
        foreach ([['table' => '7', 'customer' => ['name' => '']], ['table' => '', 'customer' => ['name' => 'Ann']]] as $bad) {
            try {
                $svc->place($w, $base + $bad);
                $this->fail('a tab needs both a name and a table number');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertTrue(true);
            }
        }
        $o = $svc->place($w, $base + ['table' => 'Patio 7', 'customer' => ['name' => 'Ann'], 'idem' => 'k1'])['order'];
        $this->assertTrue($o->as_tab);
        $this->assertSame('Patio 7', $o->table_label);
        $this->assertSame($o->id, $svc->place($w, $base + ['table' => 'Patio 7', 'customer' => ['name' => 'Ann'], 'idem' => 'k1'])['order']->id, 'the same checkout twice is one order');
        $sent = $this->withToken($token)->getJson('/api/v1/sync/online-orders')->assertOk()->json('orders.0');
        $this->assertTrue($sent['as_tab']);
        $this->assertTrue($sent['settle'], 'settling is on by default');
        $this->assertFalse($sent['etims'], 'eTIMS is off until the website switches it on');
        $w->update(['rules' => ['etims' => true, 'auto_settle' => false]]);
        $o2 = $svc->place($w->refresh(), $base + ['table' => '8', 'customer' => ['name' => 'Bo']])['order'];
        $second = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o2->number);
        $this->assertTrue($second['etims']);
        $this->assertFalse($second['settle']);
    }

    public function test_a_table_code_still_needs_a_known_table(): void
    {
        [$w] = $this->burgerSite();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(OnlineOrderService::class)->place($w, ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]], 'table' => 'Nowhere', 'payment_method' => 'cash']);
    }

    public function test_opening_hours_decide_when_orders_are_taken_not_till_shifts(): void
    {
        [$site] = $this->site();
        $site->update(['timezone' => 'Africa/Nairobi']);
        $w = Website::create(['name' => 'H', 'slug' => 'hrs', 'mode' => 'delivery', 'site_id' => $site->id, 'is_active' => true, 'payments' => ['cash']]);
        $at = fn (string $t) => \Illuminate\Support\Carbon::parse("2026-11-26 $t", 'Africa/Nairobi');   // a Thursday
        $this->assertTrue(OnlineOrderService::status($w, $at('03:00'))['open'], 'no hours saved: always open');
        $w->update(['rules' => ['hours' => ['4' => ['open' => '08:00', 'close' => '22:00'], '5' => ['open' => '18:00', 'close' => '02:00']], 'last_order_minutes' => 30]]);
        $w = $w->refresh();
        $this->assertTrue(OnlineOrderService::status($w, $at('12:00'))['open']);
        $this->assertFalse(OnlineOrderService::status($w, $at('07:59'))['open']);
        $this->assertFalse(OnlineOrderService::status($w, $at('21:45'))['open'], 'orders stop 30 minutes before closing');
        $closed = OnlineOrderService::status($w, $at('23:00'));
        $this->assertFalse($closed['open']);
        $this->assertStringContainsString('tomorrow at 18:00', $closed['message']);
        $fri = fn (string $t) => \Illuminate\Support\Carbon::parse("2026-11-27 $t", 'Africa/Nairobi');
        $this->assertTrue(OnlineOrderService::status($w, $fri('23:30'))['open']);
        $this->assertTrue(OnlineOrderService::status($w, \Illuminate\Support\Carbon::parse('2026-11-28 01:00', 'Africa/Nairobi'))['open'], 'Friday hours run past midnight into Saturday');
        $this->assertFalse(OnlineOrderService::status($w, \Illuminate\Support\Carbon::parse('2026-11-28 12:00', 'Africa/Nairobi'))['open'], 'Saturday has no hours: closed');
    }

    public function test_orders_are_refused_while_closed(): void
    {
        [$w] = $this->burgerSite();
        $w->update(['rules' => ['hours' => [(string) now($w->site->timezone ?: 'UTC')->addDay()->isoWeekday() => ['open' => '08:00', 'close' => '22:00']]]]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(OnlineOrderService::class)->quote($w->refresh(), ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]]]);
    }

    /** A signed-in member with 100 points (each worth 0.50), on the burger website, plus a Burger + Cola combo that saves 3. */
    private function memberAndCombo(): array
    {
        [$w, $site, $token] = $this->burgerSite();
        \App\Models\ConfigEntry::create(['entity' => 'item', 'code' => 'COLA', 'name' => 'Cola', 'data' => [], 'is_active' => true, 'revision' => 1]);
        \App\Models\ConfigEntry::create(['entity' => 'list_price', 'code' => 'STD-COLA', 'name' => 'STD-COLA', 'data' => ['price_list' => 'STD', 'sku' => 'COLA', 'price' => 3], 'is_active' => true, 'revision' => 1]);
        $by = $this->user('manager');
        $e = app(\App\Services\ComboEngine::class);
        $combo = $e->save($by, null, ['code' => 'BC', 'name' => 'Burger and cola', 'price_cents' => 1000, 'auto' => true, 'starts_on' => null, 'ends_on' => null, 'groups' => [['name' => 'Main', 'skus' => ['BURGER'], 'qty' => 1], ['name' => 'Drink', 'skus' => ['COLA'], 'qty' => 1]]]);
        $e->setStatus($by, $combo->id, 'active');
        \App\Models\LoyaltyRule::create(['effective_from' => '2020-01-01', 'earn_unit_cents' => 100, 'points_per_unit' => 1, 'redeem_value_cents' => 50, 'min_redeem_points' => 10]);
        $c = \App\Models\Customer::create(['display_name' => 'Ann Guest', 'type' => 'person', 'source' => 'web']);
        $c->update(['number' => 'CUS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);
        $acct = \App\Models\LoyaltyAccount::create(['customer_id' => $c->id, 'enrolled_on' => '2020-01-01']);
        \App\Models\LoyaltyLedger::create(['loyalty_account_id' => $acct->id, 'type' => 'bonus', 'points' => 100, 'source_key' => 'test:seed', 'reason' => 'seed']);

        return [$w, $site, $token, $c, $acct];
    }

    public function test_combos_apply_to_any_guest_and_the_till_gets_the_discount(): void
    {
        [$w, $site, $token] = $this->memberAndCombo();
        $svc = app(OnlineOrderService::class);
        $in = ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]], ['sku' => 'cola', 'size' => '', 'qty' => 1]], 'table' => '', 'general' => true, 'customer' => ['name' => 'Bo'], 'payment_method' => 'cash'];
        $q = $svc->quote($w, $in);
        $this->assertEquals(13.0, $q['subtotal']);
        $this->assertEquals(3.0, $q['discount'], 'the combo saves 3 for a guest with no account');
        $this->assertEquals(10.0, $q['total']);
        $o = $svc->place($w, array_merge($in, ['table' => '4']))['order'];
        $sent = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o->number);
        $this->assertSame(300, $sent['discount_cents']);
        $this->assertSame(1000, $sent['total_cents']);
        $this->assertNotEmpty($sent['loyalty']['combos'], 'the combo travels with the order so the till records it');
        $this->assertNull($sent['loyalty']['guest'], 'no member signed in');
    }

    public function test_every_order_from_a_member_tells_the_till_who_they_are_even_with_no_discount(): void
    {
        [$w, $site, $token, $c, $acct] = $this->memberAndCombo();
        $svc = app(OnlineOrderService::class);
        $in = ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]], 'table' => '4', 'general' => true, 'customer' => ['name' => 'Ann'], 'payment_method' => 'cash'];
        $o = $svc->place($w, $in, $c)['order'];
        $sent = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o->number);
        $this->assertSame($c->number, $sent['loyalty']['guest'], 'a plain order still earns points: the till must know the member');
        $this->assertSame(0, $sent['discount_cents']);
    }

    public function test_the_owner_of_the_phone_number_earns_points_without_signing_in_but_cannot_spend_them(): void
    {
        [$w, $site, $token, $c, $acct] = $this->memberAndCombo();
        $w->update(['user_fields' => ['name', 'phone']]);
        \App\Models\CustomerContact::create(['customer_id' => $c->id, 'kind' => 'phone', 'value' => '0712 345 678', 'normalized' => '254712345678', 'is_primary' => true]);
        $svc = app(OnlineOrderService::class);
        $in = ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]], 'table' => '4', 'customer' => ['name' => 'Ann', 'phone' => '0712345678'], 'payment_method' => 'cash'];
        $o = $svc->place($w, $in)['order'];   // nobody signed in
        $this->assertSame($c->id, $o->customer_id);
        $sent = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o->number);
        $this->assertSame($c->number, $sent['loyalty']['guest']);
        $this->assertSame(0, $sent['discount_cents'], 'a phone number alone never gives a discount');
        $this->assertSame(0, (int) $sent['loyalty']['redeem_points']);
        $this->assertSame(100, app(\App\Services\LoyaltyService::class)->balance($acct), 'no points were spent');
    }

    public function test_a_member_spends_points_and_gets_them_back_when_the_order_is_cancelled(): void
    {
        [$w, $site, $token, $c, $acct] = $this->memberAndCombo();
        $svc = app(OnlineOrderService::class);
        $loy = app(\App\Services\LoyaltyService::class);
        $in = ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]], 'table' => '4', 'general' => true, 'customer' => ['name' => 'Ann'], 'payment_method' => 'cash', 'redeem_points' => 20];
        $q = $svc->quote($w, $in, $c);
        $this->assertEquals(10.0, $q['discount'], '20 points are worth 10.00');
        $this->assertEquals(0.0, $q['total']);
        $this->assertSame(100, $q['loyalty']['member']['points']);
        try {
            $svc->quote($w, ['redeem_points' => 500] + $in, $c);
            $this->fail('cannot spend more points than there is room for');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertTrue(true);
        }
        $o = $svc->place($w, $in, $c)['order'];
        $this->assertSame($c->id, $o->customer_id);
        $this->assertSame(80, $loy->balance($acct), 'the points are spent when the order is placed');
        $sent = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o->number);
        $this->assertSame($c->number, $sent['loyalty']['guest'], 'the till is told who the member is, so their points and offers are recorded when the order closes');
        $svc->ack($site, [$o->number]);
        $svc->states($site, [$o->number => 'cancelled']);
        $this->assertSame(100, $loy->balance($acct), 'a cancelled order gives the points back');
        $svc->releaseLoyalty($o->refresh());
        $this->assertSame(100, $loy->balance($acct), 'and only once');
    }

    public function test_a_campaign_surcharge_is_added_for_a_member_and_travels_to_the_till(): void
    {
        [$w, $site, $token, $c] = $this->memberAndCombo();
        $camp = \App\Models\LoyaltyCampaign::create(['code' => 'SUR', 'name' => 'Service charge', 'status' => 'active', 'version' => 1, 'priority' => 1,
            'definition' => app(\App\Services\LoyaltyCampaigns::class)->cleanDefinition(['conditions' => [], 'actions' => [['type' => 'surcharge_amount', 'value' => 150]]])]);
        DB::table('loyalty_campaign_versions')->insert(['campaign_id' => $camp->id, 'version' => 1, 'name' => 'Service charge', 'definition' => json_encode($camp->definition), 'created_at' => now()]);
        $svc = app(OnlineOrderService::class);
        $in = ['lines' => [['sku' => 'burger', 'size' => '', 'qty' => 1, 'mods' => [['group' => 'COOK', 'option' => 'Rare']]]], 'table' => '4', 'general' => true, 'customer' => ['name' => 'Ann'], 'payment_method' => 'cash'];
        $this->assertEquals(0.0, $svc->quote($w, $in)['surcharge'], 'a guest who is not signed in gets no campaign');
        $q = $svc->quote($w, $in, $c);
        $this->assertEquals(1.5, $q['surcharge']);
        $this->assertEquals(round($q['subtotal'] + 1.5, 2), $q['total']);
        $o = $svc->place($w, $in, $c)['order'];
        $sent = collect($this->withToken($token)->getJson('/api/v1/sync/online-orders')->json('orders'))->firstWhere('ref', $o->number);
        $this->assertSame(150, $sent['loyalty']['surcharge_cents']);
        $this->assertSame((int) round($q['total'] * 100), $sent['total_cents']);
    }

    public function test_the_website_sign_in_creates_the_central_customer_and_rewards_account(): void
    {
        [$w] = $this->burgerSite();
        \Illuminate\Support\Facades\Mail::fake();
        config(['backoffice.member.allow_signup' => true, 'backoffice.member.enabled' => true]);
        $this->postJson('/w/cafe/member/code', ['email' => 'New.Guest@example.com', 'name' => 'New Guest'])->assertOk();
        $code = null;
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\MemberCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $res = $this->postJson('/w/cafe/member/verify', ['email' => 'new.guest@example.com', 'code' => $code])->assertOk()->assertJsonPath('created', true)->json();
        $c = \App\Models\Customer::findOrFail(\App\Models\CustomerContact::where('normalized', 'new.guest@example.com')->firstOrFail()->customer_id);
        $this->assertSame('web', $c->source);
        $this->assertTrue(\App\Models\LoyaltyAccount::where('customer_id', $c->id)->exists());
        $this->postJson('/w/cafe/member/me', ['member' => $res['token']])->assertOk()->assertJsonPath('name', 'New');
        $this->postJson('/w/cafe/member/me', ['member' => 'mt_nonsense'])->assertStatus(401);
    }
}
