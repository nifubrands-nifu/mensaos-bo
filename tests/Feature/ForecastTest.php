<?php

namespace Tests\Feature;

use App\Models\ForecastFactor;
use App\Models\Reservation;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\ForecastService;
use App\Services\PurchasingService;
use App\Services\RecipeService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** The business forecast: covers and sales by weekday, bookings, dishes, and what to buy. */
class ForecastTest extends TestCase
{
    /** One closed sale. */
    private function sale($site, string $date, int $guests, int $cents, int $n, ?string $sku = 'burger', int $qty = 2): Sale
    {
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => 'Wanjiru', 'guests' => $guests, 'closed_at' => $date.' 19:00:00', 'business_date' => $date, 'total_cents' => $cents, 'currency' => 'KES']);
        $sku && SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => 'Burger', 'sku' => $sku, 'qty' => $qty, 'unit_cents' => intdiv($cents, max(1, $qty)), 'total_cents' => $cents]);

        return $s;
    }

    /** Every day for the last eight weeks: 10 guests spending 5000 each (50000), on a Saturday 20 guests. Returns the site. */
    private function history(int $guests = 10, int $weeks = 8)
    {
        [$site] = $this->site('FCT');
        $site->update(['latitude' => -1.2921, 'longitude' => 36.8219]);   // a place, so the weather note does not appear
        $n = 1;
        for ($i = 1; $i <= $weeks * 7; $i++) {
            $d = CarbonImmutable::today()->subDays($i);
            $g = $d->isSaturday() ? $guests * 2 : $guests;
            $this->sale($site, $d->toDateString(), $g, $g * 5000, $n++);
        }

        return $site;
    }

    public function test_the_forecast_follows_the_same_weekday_and_knows_its_trust(): void
    {
        $site = $this->history();
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 14);
        $this->assertCount(14, $f['days']);
        foreach ($f['days'] as $d) {
            $want = CarbonImmutable::parse($d['date'])->isSaturday() ? 20 : 10;
            $this->assertSame($want, $d['covers'], $d['date']);
            $this->assertSame($want * 5000, $d['sales'], 'sales follow the weekday too');
            $this->assertSame('high', $d['confidence'], 'steady history is trusted');
            $this->assertSame(5000, $d['spend']);
        }
        $this->assertSame('covers', $f['meta']['basis']);
        $this->assertSame(100, $f['meta']['coverage']);
        $this->assertSame([], $f['meta']['warnings']);
    }

    public function test_too_little_history_says_so_and_does_not_guess(): void
    {
        [$site] = $this->site('FCT');
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 7);
        $this->assertNull($f['days'][0]['covers']);
        $this->assertNotEmpty($f['meta']['warnings']);
        $this->actingAs($this->user('owner'))->get(route('forecast.index', ['tab' => 'days']))->assertOk()->assertSee('Not enough history');
    }

    public function test_the_trend_is_applied_gently_and_closed_days_are_not_counted_as_zero(): void
    {
        [$site] = $this->site('FCT');
        $n = 1;
        for ($i = 1; $i <= 56; $i++) {
            $d = CarbonImmutable::today()->subDays($i);
            if ($d->isMonday()) {
                continue;   // closed on Mondays
            }
            $g = $i <= 28 ? 12 : 10;   // the last four weeks are 20% busier than the four before
            $this->sale($site, $d->toDateString(), $g, $g * 5000, $n++);
        }
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 7);
        $tue = collect($f['days'])->first(fn ($d) => $d['dow'] === 'Tue');
        $this->assertGreaterThanOrEqual(11, $tue['covers'], 'a rising trend lifts the forecast above the old level');
        $this->assertLessThanOrEqual(12, $tue['covers'], 'but never past the new level');
        $this->assertGreaterThan(3, $f['meta']['trend']['covers']);
        $this->assertLessThan(6, $f['meta']['trend']['covers'], 'the trend shown is the held-back half');
    }

    public function test_bookings_lift_a_busy_day_and_events_are_shown_not_added(): void
    {
        $site = $this->history();
        $in3 = CarbonImmutable::today()->addDays(3);
        // bookings usually make up half of the covers on days that have them
        foreach (range(1, 6) as $i) {
            $d = CarbonImmutable::today()->subDays($i * 2);
            $cov = Sale::where('business_date', $d->toDateString())->value('guests');
            Reservation::create(['site_id' => $site->id, 'number' => 'RSV-FCT-0000'.$i, 'guest_name' => 'G'.$i, 'party_size' => (int) ($cov / 2), 'starts_at' => $d->setTime(18, 0), 'status' => 'completed']);
        }
        Reservation::create(['site_id' => $site->id, 'number' => 'RSV-FCT-000100', 'guest_name' => 'Big party', 'party_size' => 40, 'starts_at' => $in3->setTime(19, 0), 'status' => 'confirmed']);
        Reservation::create(['site_id' => $site->id, 'number' => 'RSV-FCT-000101', 'guest_name' => 'Pending', 'party_size' => 2, 'starts_at' => $in3->setTime(20, 0), 'status' => 'requested']);
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 7);
        $day = collect($f['days'])->firstWhere('date', $in3->toDateString());
        $usual = $in3->isSaturday() ? 20 : 10;
        $this->assertSame(40, $day['booked']);
        $this->assertSame(1, $day['requested']);
        $this->assertTrue($day['adjusted']);
        $this->assertGreaterThanOrEqual(40, $day['covers'], 'never below what is already booked');
        $this->assertGreaterThan($usual, $day['covers']);
        $this->assertNotNull($f['meta']['booking_share']);
        $other = collect($f['days'])->first(fn ($d) => $d['booked'] === 0);
        $this->assertFalse($other['adjusted']);
    }

    public function test_when_guest_counts_are_missing_the_forecast_uses_sales_value(): void
    {
        [$site] = $this->site('FCT');
        $n = 1;
        for ($i = 1; $i <= 40; $i++) {
            $d = CarbonImmutable::today()->subDays($i)->toDateString();
            $this->sale($site, $d, $i % 5 === 0 ? 4 : 0, 40000, $n++);
        }
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 7);
        $this->assertSame('sales', $f['meta']['basis']);
        $this->assertLessThan(90, $f['meta']['coverage']);
        $this->assertStringContainsString('Guest counts are entered on', implode(' ', $f['meta']['warnings']));
    }

    public function test_dishes_and_raw_materials_follow_the_forecast_and_the_buying_list_is_sensible(): void
    {
        $site = $this->history();
        $beef = app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => 'BEEF', 'name' => 'Beef', 'unit' => 'kg']);
        $salt = app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => 'SALT', 'name' => 'Salt', 'unit' => 'kg']);
        $this->entry($this->user('owner'), 'item', ['code' => 'burger', 'name' => 'Burger']);
        app(RecipeService::class)->save($this->user('manager'), 'burger', 'BEEF, 0.25');
        \App\Services\SiteStorages::ensure($site);
        $sid = \App\Models\Storage::where('site_id', $site->id)->orderBy('id')->value('id');
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $sid, 'stock_item_id' => $beef->id, 'type' => 'receipt', 'qty' => 1, 'unit_cost_cents' => 80000, 'reason' => 'test']);
        $beef->update(['estimated_cost_cents' => 80000]);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $sid, 'stock_item_id' => $salt->id, 'type' => 'receipt', 'qty' => 50, 'unit_cost_cents' => 10000, 'reason' => 'test']);
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 14);

        $burger = collect($f['dishes'])->firstWhere('name', 'Burger');
        $this->assertNotNull($burger);
        $sat = collect($f['days'])->first(fn ($d) => CarbonImmutable::parse($d['date'])->isSaturday());
        $mon = collect($f['days'])->first(fn ($d) => CarbonImmutable::parse($d['date'])->isMonday());
        $this->assertSame(2, $burger['per_day'][$mon['date']], '56 burgers over 320 covers is 0.175 each, so 10 covers is about 2');
        $this->assertGreaterThan($burger['per_day'][$mon['date']], $burger['per_day'][$sat['date']], 'a busier day sells more');

        $b = collect($f['items'])->firstWhere('code', 'BEEF');
        $this->assertNotNull($b);
        $this->assertGreaterThan(0, $b['use']);
        $this->assertSame(1.0, $b['on_hand']);
        $this->assertSame('now', $b['status'], 'one kilo will not last the delivery time');
        $this->assertGreaterThan(0, $b['suggest']);
        $this->assertNotNull($b['cost_cents']);
        $this->assertSame($f['items'][0]['code'], 'BEEF', 'what to order now comes first');
        $this->assertNull(collect($f['items'])->firstWhere('code', 'SALT')['order_by'] ?? null, 'stock nothing uses is never ordered');
        $this->assertSame(0.0, (float) collect($f['items'])->firstWhere('code', 'SALT')['suggest']);
    }

    public function test_stock_already_on_order_counts_towards_what_to_buy(): void
    {
        $site = $this->history();
        $beef = app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => 'BEEF', 'name' => 'Beef', 'unit' => 'kg']);
        $this->entry($this->user('owner'), 'item', ['code' => 'burger', 'name' => 'Burger']);
        app(RecipeService::class)->save($this->user('manager'), 'burger', 'BEEF, 0.25');
        $before = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['items'])->firstWhere('code', 'BEEF');
        $supplier = \App\Models\Supplier::create(['name' => 'Butcher', 'is_active' => true]);
        $po = \App\Models\PurchaseOrder::create(['site_id' => $site->id, 'supplier_id' => $supplier->id, 'status' => 'approved']);
        \App\Models\PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'stock_item_id' => $beef->id, 'qty' => 100, 'received_qty' => 0, 'unit_cost_cents' => 80000]);
        $after = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['items'])->firstWhere('code', 'BEEF');
        $this->assertSame(100.0, $after['on_order']);
        $this->assertLessThan($before['suggest'], $after['suggest']);
        $this->assertSame(0.0, (float) $after['suggest'], 'a big order on the way covers the days');
    }

    public function test_pages_and_downloads_respect_who_may_see_what(): void
    {
        $site = $this->history();
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('forecast.index', ['tab' => 'days']))->assertOk()->assertSee('Coming days')->assertSee('How this forecast is worked out');
        foreach (['days', 'dishes', 'bookings', 'buy'] as $tab) {
            $this->actingAs($o)->get(route('forecast.index', ['tab' => $tab, 'site' => $site->id]))->assertOk();
        }
        $this->actingAs($o)->get(route('forecast.csv', ['part' => 'days']))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->actingAs($o)->get(route('forecast.csv', ['part' => 'buy']))->assertOk();
        $this->actingAs($o)->post(route('forecast.settings'), ['forecast_buy_days' => 10, 'forecast_lead_days' => 3, 'forecast_safety_days' => 2])->assertRedirect();
        $this->assertSame(['horizon' => 10, 'lead' => 3, 'safety' => 2], ForecastService::settings());
        $this->actingAs($o)->post(route('forecast.settings'), ['forecast_buy_days' => 99, 'forecast_lead_days' => 3, 'forecast_safety_days' => 2])->assertSessionHasErrors('forecast_buy_days');
    }

    private function factor(array $over = []): ForecastFactor
    {
        $d = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY)->toDateString();

        return ForecastFactor::create($over + ['name' => 'Labour Day', 'kind' => 'holiday', 'starts_on' => $d, 'effect_pct' => 50, 'is_active' => true]);
    }

    public function test_a_special_day_moves_that_day_only_and_makes_it_less_certain(): void
    {
        $site = $this->history();
        $mon = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY)->toDateString();
        $f = $this->factor();
        $r = app(ForecastService::class)->run($this->user('owner'), $site->id, 14);
        $day = collect($r['days'])->firstWhere('date', $mon);
        $this->assertSame(15, $day['covers'], 'ten usual covers, half as many again');
        $this->assertSame(75000, $day['sales']);
        $this->assertSame('medium', $day['confidence'], 'a day moved by a judgement is trusted one step less');
        $this->assertSame([['id' => $f->id, 'name' => 'Labour Day', 'kind' => 'holiday', 'pct' => 50, 'applied_pct' => 50.0]], $day['factors']);
        $next = collect($r['days'])->first(fn ($d) => $d['date'] > $mon && ! CarbonImmutable::parse($d['date'])->isSaturday());
        $this->assertSame(10, $next['covers'], 'other days are untouched');
        $this->assertSame('high', $next['confidence']);
        $this->assertSame([], $next['factors']);
    }

    public function test_dishes_and_raw_materials_follow_a_special_day(): void
    {
        $site = $this->history();
        $mon = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY)->toDateString();
        $before = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['dishes'])->firstWhere('name', 'Burger');
        $this->factor(['effect_pct' => 100]);
        $after = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['dishes'])->firstWhere('name', 'Burger');
        $this->assertGreaterThan($before['per_day'][$mon], $after['per_day'][$mon]);
        $other = collect(array_keys($before['per_day']))->first(fn ($d) => $d !== $mon);
        $this->assertSame($before['per_day'][$other], $after['per_day'][$other]);
    }

    public function test_closed_days_and_overlapping_events_combine_sensibly(): void
    {
        $site = $this->history();
        $mon = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY)->toDateString();
        $tue = CarbonImmutable::parse($mon)->addDay()->toDateString();
        $this->factor(['name' => 'Refurbishment', 'effect_pct' => -100, 'starts_on' => $mon]);
        $this->factor(['name' => 'Holiday', 'effect_pct' => 50, 'starts_on' => $tue]);
        $this->factor(['name' => 'Protests', 'kind' => 'disruption', 'effect_pct' => -20, 'starts_on' => $tue]);
        $r = app(ForecastService::class)->run($this->user('owner'), $site->id, 14);
        $m = collect($r['days'])->firstWhere('date', $mon);
        $this->assertSame(0, $m['covers']);
        $this->assertSame(0, $m['sales']);
        $this->assertTrue($m['closed']);
        $t = collect($r['days'])->firstWhere('date', $tue);
        $this->assertSame(12, $t['covers'], 'plus half and minus a fifth multiply to 1.2');
        $this->assertFalse($t['closed']);
        $this->assertCount(2, $t['factors']);
    }

    public function test_off_switches_yearly_repeats_and_year_end_ranges(): void
    {
        $site = $this->history();
        $mon = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY);
        $off = $this->factor(['is_active' => false]);
        $r = app(ForecastService::class)->run($this->user('owner'), $site->id, 14);
        $this->assertSame(10, collect($r['days'])->firstWhere('date', $mon->toDateString())['covers'], 'a special day that is off does nothing');
        $off->delete();
        $yearly = $this->factor(['starts_on' => $mon->subYears(3)->toDateString(), 'yearly' => true]);
        $this->assertTrue($yearly->covers($mon));
        $this->assertFalse($yearly->covers($mon->addDay()));
        $wrap = new ForecastFactor(['starts_on' => '2024-12-28', 'ends_on' => '2025-01-03', 'yearly' => true]);
        foreach (['2030-12-28', '2030-12-31', '2031-01-01', '2031-01-03'] as $d) {
            $this->assertTrue($wrap->covers(CarbonImmutable::parse($d)), $d);
        }
        foreach (['2031-01-04', '2030-12-27', '2030-06-01'] as $d) {
            $this->assertFalse($wrap->covers(CarbonImmutable::parse($d)), $d);
        }
        $range = new ForecastFactor(['starts_on' => '2027-03-01', 'ends_on' => '2027-03-03', 'yearly' => false]);
        $this->assertTrue($range->covers(CarbonImmutable::parse('2027-03-02')));
        $this->assertFalse($range->covers(CarbonImmutable::parse('2028-03-02')), 'not yearly');
    }

    public function test_one_sites_event_is_scaled_by_its_share_when_all_sites_are_shown(): void
    {
        $a = $this->history();
        [$b] = $this->site('FCB');
        $n = 5000;
        for ($i = 1; $i <= 56; $i++) {
            $d = CarbonImmutable::today()->subDays($i);
            $g = $d->isSaturday() ? 20 : 10;
            $this->sale($b, $d->toDateString(), $g, $g * 5000, $n++);
        }
        $mon = CarbonImmutable::today()->next(\Carbon\CarbonInterface::MONDAY)->toDateString();
        $this->factor(['site_id' => $a->id, 'effect_pct' => -100, 'name' => 'Site A closed']);
        $all = app(ForecastService::class)->run($this->user('owner'), null, 14);
        $day = collect($all['days'])->firstWhere('date', $mon);
        $this->assertSame(10, $day['covers'], 'two equal sites, one closed: half of 20 covers');
        $this->assertSame(-50.0, $day['factors'][0]['applied_pct']);
        $alone = app(ForecastService::class)->run($this->user('owner'), $a->id, 14);
        $this->assertSame(0, collect($alone['days'])->firstWhere('date', $mon)['covers']);
        $other = app(ForecastService::class)->run($this->user('owner'), $b->id, 14);
        $this->assertSame(10, collect($other['days'])->firstWhere('date', $mon)['covers'], 'the other site is not affected');
    }

    public function test_the_page_shows_what_a_special_day_did_last_time(): void
    {
        $site = $this->history();
        $past = CarbonImmutable::today()->subWeeks(2)->previous(\Carbon\CarbonInterface::MONDAY);   // a Monday two to three weeks back
        Sale::where('site_id', $site->id)->whereDate('business_date', $past->toDateString())->update(['total_cents' => 100000, 'guests' => 20]);
        ForecastFactor::create(['name' => 'Madaraka Day', 'kind' => 'holiday', 'starts_on' => $past->toDateString(), 'effect_pct' => 0, 'is_active' => true]);
        $obs = app(ForecastService::class)->observed($this->user('owner'));
        $this->assertCount(1, $obs);
        $this->assertSame($past->toDateString(), $obs[0]['last']);
        $this->assertEquals(100.0, $obs[0]['sales_pct'], 'twice a usual Monday');
        $this->assertEquals(100.0, $obs[0]['covers_pct']);
        $this->actingAs($this->user('owner'))->get(route('forecast.index', ['tab' => 'special']))->assertOk()->assertSee('Madaraka Day')->assertSee('+100%')->assertSee('Special days and expected events');
        ForecastFactor::create(['name' => 'Future', 'kind' => 'event', 'starts_on' => CarbonImmutable::today()->addDays(30)->toDateString(), 'effect_pct' => 10, 'is_active' => true]);
        $this->assertNull(collect(app(ForecastService::class)->observed($this->user('owner')))->first(fn ($o) => $o['factor']->name === 'Future')['last']);
    }

    public function test_special_days_can_be_added_changed_turned_off_and_deleted_and_are_checked(): void
    {
        $site = $this->history();
        $o = $this->user('owner');
        $post = fn (array $d) => $this->actingAs($o)->post(route('forecast.special.save'), $d + ['name' => 'Rain', 'kind' => 'weather', 'starts_on' => '2027-02-01', 'effect_pct' => -25]);
        $post([])->assertRedirect();
        $f = ForecastFactor::firstOrFail();
        $this->assertSame([-25, 'weather'], [$f->effect_pct, $f->kind]);
        $post(['id' => $f->id, 'effect_pct' => -10, 'ends_on' => '2027-02-03', 'yearly' => '1', 'site_id' => $site->id])->assertRedirect();
        $f->refresh();
        $this->assertSame([-10, true, $site->id], [$f->effect_pct, $f->yearly, $f->site_id]);
        $this->assertSame(1, ForecastFactor::count(), 'editing does not add another');
        $post(['effect_pct' => 500])->assertSessionHasErrors('effect_pct');
        $post(['kind' => 'magic'])->assertSessionHasErrors('kind');
        $post(['ends_on' => '2027-01-01'])->assertSessionHasErrors('ends_on');
        $post(['ends_on' => '2027-06-01'])->assertSessionHasErrors('ends_on');
        $this->assertSame(1, ForecastFactor::count());
        $this->actingAs($o)->post(route('forecast.special.toggle', $f))->assertRedirect();
        $this->assertFalse($f->refresh()->is_active);
        $this->actingAs($o)->post(route('forecast.special.delete', $f))->assertRedirect();
        $this->assertSame(0, ForecastFactor::count());
        $this->actingAs($o)->post(route('forecast.special.preset'), ['effect_pct' => 20])->assertRedirect();
        $this->assertSame(7, ForecastFactor::where('yearly', true)->count());
        $this->actingAs($o)->post(route('forecast.special.preset'), ['effect_pct' => 20])->assertRedirect();
        $this->assertSame(7, ForecastFactor::count(), 'adding them again does not double them');
        $this->assertTrue(ForecastFactor::where('name', 'Labour Day')->first()->covers(CarbonImmutable::parse('2031-05-01')));
        $viewer = $this->user('accountant');
        if (! $viewer->allows('config.edit')) {
            $this->actingAs($viewer)->post(route('forecast.special.save'), ['name' => 'X', 'kind' => 'other', 'starts_on' => '2027-02-01', 'effect_pct' => 5])->assertForbidden();
        }
    }

    public function test_the_forecast_needs_a_sign_in(): void
    {
        $this->get(route('forecast.index'))->assertRedirect();
    }
}
