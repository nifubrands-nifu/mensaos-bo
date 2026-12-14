<?php

namespace Tests\Feature;

use App\Models\ForecastFactor;
use App\Models\ForecastSnapshot;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Setting;
use App\Models\WeatherDay;
use App\Services\ForecastLearning;
use App\Services\ForecastService;
use App\Services\ForecastTracker;
use App\Services\WeatherService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Weather from Open-Meteo, learning its effect, saved forecasts, replaying the past, and forecast against actual. */
class WeatherForecastTest extends TestCase
{
    private function sale($site, string $date, int $guests, int $cents, int $n): Sale
    {
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => 'Wanjiru', 'guests' => $guests, 'closed_at' => $date.' 19:00:00', 'business_date' => $date, 'total_cents' => $cents, 'currency' => 'KES']);
        SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => 'Burger', 'sku' => 'burger', 'qty' => 2, 'unit_cents' => intdiv($cents, 2), 'total_cents' => $cents]);

        return $s;
    }

    /** Every day for $weeks weeks: 10 guests at 5000 each, a Saturday 20 guests. $tweak(date, guests) may change a day's guests. */
    private function history(int $weeks = 8, ?callable $tweak = null)
    {
        [$site] = $this->site('WX');
        $site->update(['latitude' => -1.2921, 'longitude' => 36.8219]);
        $n = 1;
        for ($i = 1; $i <= $weeks * 7; $i++) {
            $d = CarbonImmutable::today()->subDays($i);
            $g = $d->isSaturday() ? 20 : 10;
            $g = $tweak ? $tweak($d, $g) : $g;
            $this->sale($site, $d->toDateString(), $g, $g * 5000, $n++);
        }

        return $site;
    }

    private function weather($site, string $date, string $cat, float $rain = 0, float $max = 24): void
    {
        WeatherDay::create(['site_id' => $site->id, 'day' => $date, 'code' => 1, 'temp_max' => $max, 'temp_min' => 14, 'rain_mm' => $rain, 'category' => $cat, 'is_past' => $date < CarbonImmutable::today()->toDateString()]);
    }

    private function rainyWednesdays($site, int $weeks = 13): void
    {
        $k = 0;
        for ($i = 1; $i <= $weeks * 7; $i++) {
            $d = CarbonImmutable::today()->subDays($i);
            $rain = $d->isWednesday() && ($k++ % 2 === 0);
            $this->weather($site, $d->toDateString(), $rain ? 'rain' : 'fair', $rain ? 9 : 0);
        }
    }

    public function test_the_weather_is_fetched_stored_and_grouped(): void
    {
        [$site] = $this->site('WXF');
        $site->update(['latitude' => -1.2921, 'longitude' => 36.8219]);
        $y = CarbonImmutable::today()->subDay()->toDateString();
        $t = CarbonImmutable::today()->toDateString();
        $n = CarbonImmutable::today()->addDay()->toDateString();
        $x = CarbonImmutable::today()->addDays(2)->toDateString();
        $z = CarbonImmutable::today()->addDays(3)->toDateString();
        Http::fake(['api.open-meteo.com/*' => Http::response(['timezone' => 'UTC', 'daily' => ['time' => [$y, $t, $n, $x, $z], 'weather_code' => [0, 63, 95, 1, 2], 'temperature_2m_max' => [24, 22, 25, 33, 15],
            'temperature_2m_min' => [14, 13, 14, 20, 8], 'precipitation_sum' => [0, 8.2, 30, 0, 0], 'wind_speed_10m_max' => [10, 12, 30, 8, 9]]])]);
        $r = app(WeatherService::class)->fetch($site);
        $this->assertTrue($r['ok']);
        $this->assertSame(5, $r['days']);
        $by = WeatherDay::where('site_id', $site->id)->get()->mapWithKeys(fn ($w) => [substr((string) $w->day, 0, 10) => $w]);
        $this->assertSame(['fair', 'rain', 'storm', 'hot', 'cold'], [$by[$y]->category, $by[$t]->category, $by[$n]->category, $by[$x]->category, $by[$z]->category]);
        $this->assertTrue((bool) $by[$y]->is_past);
        $this->assertFalse((bool) $by[$n]->is_past);
        $this->assertEquals(8.2, $by[$t]->rain_mm);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'latitude=-1.2921') && str_contains($req->url(), 'longitude=36.8219') && str_contains($req->url(), 'past_days=92'));
        app(WeatherService::class)->fetch($site);
        $this->assertSame(5, WeatherDay::where('site_id', $site->id)->count(), 'fetching again updates the days, it does not add them again');
    }

    public function test_a_site_without_a_place_or_a_failing_service_is_skipped_without_harm(): void
    {
        \Illuminate\Support\Sleep::fake();
        [$bare] = $this->site('WXB');
        Http::fake();
        $r = app(WeatherService::class)->fetch($bare);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('latitude', $r['error']);
        Http::assertNothingSent();
        $bare->update(['latitude' => 1, 'longitude' => 36]);
        Http::fake(['api.open-meteo.com/*' => Http::response('down', 503)]);
        $r = app(WeatherService::class)->fetch($bare);
        $this->assertFalse($r['ok']);
        $this->assertSame(0, WeatherDay::count());
        Http::fake(['api.open-meteo.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('no route')]);
        $this->assertFalse(app(WeatherService::class)->fetch($bare)['ok']);
    }

    public function test_the_limits_for_hot_and_cool_days_can_be_set(): void
    {
        $this->assertSame('fair', WeatherService::category(1, 29.0, 0));
        $this->assertSame('hot', WeatherService::category(1, 30.0, 0));
        $this->assertSame('cold', WeatherService::category(1, 17.0, 0));
        $this->assertSame('rain', WeatherService::category(61, 35.0, 3.0));
        $this->assertSame('storm', WeatherService::category(96, 22.0, 1));
        $this->assertSame('storm', WeatherService::category(3, 22.0, 20.0));
        Setting::put('weather_hot_c', '27');
        Setting::put('weather_cold_c', '20');
        $this->assertSame('hot', WeatherService::category(1, 28.0, 0));
        $this->assertSame('cold', WeatherService::category(1, 19.0, 0));
    }

    public function test_the_effect_of_rain_is_learned_from_the_sites_own_days(): void
    {
        $k = 0;
        $site = $this->history(13, function ($d, $g) use (&$k) {   // every other Wednesday is a wet one, and sells 6 guests instead of 10
            return $d->isWednesday() && ($k++ % 2 === 0) ? 6 : $g;
        });
        $this->rainyWednesdays($site);
        $eff = app(WeatherService::class)->effects($site->id, CarbonImmutable::today());
        $this->assertArrayHasKey('rain', $eff);
        $this->assertGreaterThanOrEqual(5, $eff['rain']['n']);
        $this->assertEqualsWithDelta(-40 * $eff['rain']['n'] / ($eff['rain']['n'] + 5), $eff['rain']['pct'], 0.11, 'sixty percent of a fair Wednesday, pulled towards zero by the number of days');
        $this->assertArrayNotHasKey('fair', $eff);

        // and the forecast uses it
        $wed = CarbonImmutable::today()->next(CarbonInterface::WEDNESDAY)->toDateString();
        $this->weather($site, $wed, 'rain', 12);
        Setting::put('forecast_weather', '0');
        $off = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $wed);
        Setting::put('forecast_weather', '1');
        $on = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $wed);
        $this->assertNull($off['weather']);
        $this->assertSame('rain', $on['weather']['cat']);
        $this->assertEquals($eff['rain']['pct'], $on['weather']['pct']);
        $this->assertEqualsWithDelta($off['sales'] * (1 + $eff['rain']['pct'] / 100), $on['sales'], 1);
        $this->assertLessThan($off['covers'], $on['covers']);
        $other = CarbonImmutable::today()->next(CarbonInterface::THURSDAY)->toDateString();
        $this->assertNull(collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $other)['weather'], 'a day with no weather figures is left alone');
    }

    public function test_days_under_a_special_day_are_not_blamed_on_the_weather(): void
    {
        $site = $this->history(13);
        $this->rainyWednesdays($site);
        ForecastFactor::create(['name' => 'Long closure', 'kind' => 'closure', 'starts_on' => CarbonImmutable::today()->subDays(100)->toDateString(), 'ends_on' => CarbonImmutable::today()->toDateString(), 'effect_pct' => 0, 'is_active' => true]);
        $this->assertSame([], app(WeatherService::class)->effects($site->id, CarbonImmutable::today()));
    }

    public function test_too_few_wet_days_learn_nothing(): void
    {
        $site = $this->history(13);
        $this->weather($site, CarbonImmutable::today()->subDays(3)->toDateString(), 'rain', 10);
        $this->weather($site, CarbonImmutable::today()->subDays(4)->toDateString(), 'fair');
        $eff = app(WeatherService::class)->effects($site->id, CarbonImmutable::today());
        $this->assertSame(0.0, (float) ($eff['rain']['pct'] ?? 0.0));
    }

    private function missedMondays($site): void
    {
        // the model said 400.00 and 8 covers on each of the last eight Mondays; 500.00 and 10 were sold
        $d = CarbonImmutable::today()->previous(CarbonInterface::MONDAY);
        for ($i = 0; $i < 8; $i++, $d = $d->subWeek()) {
            ForecastSnapshot::create(['site_id' => $site->id, 'day' => $d->toDateString(), 'made_on' => $d->toDateString(), 'source' => 'live', 'covers' => 8, 'sales_cents' => 40000, 'orders' => 1, 'sales_lo_cents' => 35000, 'sales_hi_cents' => 45000,
                'raw_covers' => 8, 'raw_sales_cents' => 40000, 'raw_orders' => 1]);
        }
    }

    public function test_the_forecast_learns_from_its_misses_and_says_so(): void
    {
        $site = $this->history(10);
        $this->missedMondays($site);
        $c = app(ForecastLearning::class)->corrections($site->id, CarbonImmutable::today());
        $this->assertSame([1], array_keys($c), 'only Monday has a record');
        $this->assertEqualsWithDelta(1 + 0.25 * 8 / 12, $c[1]['sales'], 0.001, 'a quarter short, trusted by 8 of 12 for 8 days');
        $this->assertSame(8, $c[1]['n']);

        $mon = CarbonImmutable::today()->next(CarbonInterface::MONDAY)->toDateString();
        Setting::put('forecast_learning', '0');
        $off = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $mon);
        Setting::put('forecast_learning', '1');
        $on = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $mon);
        $this->assertNull($off['learn']);
        $this->assertEquals(16.7, $on['learn']['sales_pct']);
        $this->assertEqualsWithDelta($off['sales'] * (1 + 0.25 * 8 / 12), $on['sales'], 1);
        $this->assertSame($off['sales'], $on['raw'][1], 'the saved raw figure is before the correction');
        $tue = CarbonImmutable::today()->next(CarbonInterface::TUESDAY)->toDateString();
        $this->assertNull(collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $tue)['learn'], 'other weekdays have no record, so no correction');

        $this->actingAs($this->user('owner'))->get(route('forecast.index', ['tab' => 'days']))->assertOk()->assertSee('learned +16.7%');
    }

    public function test_the_correction_is_capped_and_needs_three_days(): void
    {
        $site = $this->history(10);
        $d = CarbonImmutable::today()->previous(CarbonInterface::MONDAY);
        for ($i = 0; $i < 2; $i++, $d = $d->subWeek()) {
            ForecastSnapshot::create(['site_id' => $site->id, 'day' => $d->toDateString(), 'made_on' => $d->toDateString(), 'source' => 'live', 'covers' => 1, 'sales_cents' => 1000, 'orders' => 1, 'raw_covers' => 1, 'raw_sales_cents' => 1000, 'raw_orders' => 1]);
        }
        $this->assertSame([], app(ForecastLearning::class)->corrections($site->id, CarbonImmutable::today()), 'two days are not enough');
        for ($i = 0; $i < 6; $i++, $d = $d->subWeek()) {
            ForecastSnapshot::create(['site_id' => $site->id, 'day' => $d->toDateString(), 'made_on' => $d->toDateString(), 'source' => 'live', 'covers' => 1, 'sales_cents' => 1000, 'orders' => 1, 'raw_covers' => 1, 'raw_sales_cents' => 1000, 'raw_orders' => 1]);
        }
        $this->assertEqualsWithDelta(1.2, app(ForecastLearning::class)->corrections($site->id, CarbonImmutable::today())[1]['sales'], 0.0001, '50 times too low still moves the next forecast by no more than a fifth');
    }

    public function test_forecast_against_actual_is_worked_out_and_downloadable(): void
    {
        $site = $this->history(10);
        $this->missedMondays($site);
        $u = $this->user('owner');
        $a = app(ForecastTracker::class)->compare($u, $site->id, 56);
        $this->assertSame(8, $a['summary']['n']);
        $this->assertEquals(25.0, $a['summary']['mape']);
        $this->assertEquals(25.0, $a['summary']['bias']);
        $this->assertEquals(0, $a['summary']['in_range'], '500.00 is outside 350.00 to 450.00');
        $this->assertSame(['Mon'], array_column($a['weekdays'], 'dow'));
        $this->assertSame(40000, $a['rows'][0]['f_sales']);
        $this->assertSame(50000, $a['rows'][0]['a_sales']);
        $this->assertEquals(25.0, $a['rows'][0]['err']);

        $page = $this->actingAs($u)->get(route('forecast.index', ['tab' => 'accuracy', 'site' => $site->id, 'window' => 56]));
        $page->assertOk()->assertSee('Forecast against actual')->assertSee('Average miss (sales)')->assertSee('+25%')->assertSee('What it has learned')->assertSee('Too low');
        $csv = $this->actingAs($u)->get(route('forecast.csv', ['part' => 'accuracy', 'site' => $site->id, 'window' => 56]));
        $csv->assertOk();
        $this->assertStringContainsString('Forecast sales,Actual sales', $csv->getContent());
        $this->assertStringContainsString('400,500,25,350,450,no', str_replace(['"', ' '], '', $csv->getContent()));
    }

    public function test_today_and_unfinished_days_are_not_compared_and_other_sites_do_not_count(): void
    {
        $site = $this->history(6);
        [$other] = $this->site('WXO');
        $t = CarbonImmutable::today();
        ForecastSnapshot::create(['site_id' => $site->id, 'day' => $t->toDateString(), 'made_on' => $t->toDateString(), 'source' => 'live', 'covers' => 10, 'sales_cents' => 50000, 'orders' => 1, 'raw_covers' => 10, 'raw_sales_cents' => 50000, 'raw_orders' => 1]);
        ForecastSnapshot::create(['site_id' => $other->id, 'day' => $t->subDay()->toDateString(), 'made_on' => $t->subDay()->toDateString(), 'source' => 'live', 'covers' => 10, 'sales_cents' => 50000, 'orders' => 1, 'raw_covers' => 10, 'raw_sales_cents' => 50000, 'raw_orders' => 1]);
        $a = app(ForecastTracker::class)->compare($this->user('owner'), $site->id, 28);
        $this->assertSame([], $a['rows'], "today has not finished, and the other site's forecast is not this site's");
        $this->assertNull($a['summary']);
    }

    public function test_each_morning_the_forecast_is_saved_once_per_day_and_site(): void
    {
        $site = $this->history(8);
        $t = app(ForecastTracker::class);
        $this->assertSame(5, $t->snapshot($site, 5));
        $this->assertSame(5, ForecastSnapshot::where('site_id', $site->id)->count());
        $this->assertSame(5, $t->snapshot($site, 5));
        $this->assertSame(5, ForecastSnapshot::where('site_id', $site->id)->count(), 'saving again the same morning replaces it');
        $first = ForecastSnapshot::where('site_id', $site->id)->orderBy('day')->first();
        $this->assertSame(CarbonImmutable::today()->toDateString(), substr((string) $first->day, 0, 10));
        $this->assertSame('live', $first->source);
        $this->assertGreaterThan(0, $first->raw_covers);
        $this->assertGreaterThan(0, $first->raw_sales_cents);
        $this->artisan('forecast:snapshot', ['--days' => 3, '--no-backfill' => true])->assertSuccessful();
        $this->assertSame(5, ForecastSnapshot::where('site_id', $site->id)->count(), 'the command saves the same days again');
    }

    public function test_replaying_the_past_gives_a_record_and_a_steady_week_is_forecast_exactly(): void
    {
        $site = $this->history(12);   // twelve weeks, so every replayed day has a full eight weeks behind it
        $n = app(ForecastTracker::class)->backtest($site, 4);
        $this->assertGreaterThanOrEqual(24, $n);
        $this->assertSame($n, ForecastSnapshot::where('site_id', $site->id)->where('source', 'backtest')->count());
        $this->assertSame(0, ForecastSnapshot::where('site_id', $site->id)->where('raw_sales_cents', '<=', 0)->count());
        $a = app(ForecastTracker::class)->compare($this->user('owner'), $site->id, 28);
        $this->assertSame($n, $a['summary']['n']);
        $this->assertEquals(0.0, $a['summary']['mape'], 'the same figures every week are forecast exactly');
        $this->assertSame($a['summary']['n'], $a['summary']['backtest']);
        $again = app(ForecastTracker::class)->backtest($site, 4);
        $this->assertSame($n, $again);
        $this->assertSame($n, ForecastSnapshot::where('site_id', $site->id)->count(), 'replaying again rebuilds, it does not add');
        $this->assertSame([], app(ForecastTracker::class)->backfillNew(), 'a site with a record is not replayed on its own');
    }

    public function test_a_replay_leaves_live_forecasts_alone_and_learns_as_it_goes(): void
    {
        $site = $this->history(8);
        $yesterday = CarbonImmutable::today()->subDay();
        ForecastSnapshot::create(['site_id' => $site->id, 'day' => $yesterday->toDateString(), 'made_on' => $yesterday->toDateString(), 'source' => 'live', 'covers' => 1, 'sales_cents' => 1, 'orders' => 1, 'raw_covers' => 1, 'raw_sales_cents' => 1, 'raw_orders' => 1]);
        app(ForecastTracker::class)->backtest($site, 4);
        $kept = ForecastSnapshot::where('site_id', $site->id)->whereDate('day', $yesterday->toDateString())->get();
        $this->assertCount(1, $kept);
        $this->assertSame('live', $kept[0]->source, 'a live forecast is never replaced by a replay');
    }

    public function test_the_page_actions_need_the_right_to_change_configuration_and_work(): void
    {
        $site = $this->history(8);
        $owner = $this->user('owner');
        Http::fake(['api.open-meteo.com/*' => Http::response(['timezone' => 'UTC', 'daily' => ['time' => [CarbonImmutable::today()->toDateString()], 'weather_code' => [3], 'temperature_2m_max' => [23], 'temperature_2m_min' => [13], 'precipitation_sum' => [0], 'wind_speed_10m_max' => [9]]])]);
        $this->actingAs($owner)->post(route('forecast.weather'), ['site' => $site->id])->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(1, WeatherDay::where('site_id', $site->id)->count());
        $this->actingAs($owner)->post(route('forecast.backtest'), ['site' => $site->id])->assertRedirect()->assertSessionHas('ok');
        $this->assertGreaterThan(20, ForecastSnapshot::where('site_id', $site->id)->count());
        $this->actingAs($owner)->get(route('forecast.index', ['tab' => 'accuracy', 'site' => $site->id]))->assertOk()->assertSee('Average miss (sales)')->assertSee('Sales: forecast and actual')->assertSee('Weather and learning');

        $this->actingAs($owner)->post(route('forecast.learning'), ['weather_hot_c' => 31, 'weather_cold_c' => 18])->assertRedirect();
        $this->assertSame('0', Setting::get('forecast_weather'), 'an unticked box turns it off');
        $this->assertSame('0', Setting::get('forecast_learning'));
        $this->assertSame(31, WeatherService::limits()['hot']);
        $this->actingAs($owner)->post(route('forecast.learning'), ['weather_hot_c' => 20, 'weather_cold_c' => 25, 'forecast_weather' => 1])->assertSessionHasErrors('weather_cold_c');
        $this->actingAs($owner)->post(route('forecast.learning'), ['weather_hot_c' => 31, 'weather_cold_c' => 18, 'forecast_weather' => 1, 'forecast_learning' => 1])->assertRedirect();
        $this->assertTrue(WeatherService::enabled());

        $viewer = $this->user('accountant');
        if (! $viewer->allows('config.edit')) {
            $this->actingAs($viewer)->post(route('forecast.backtest'))->assertForbidden();
            $this->actingAs($viewer)->post(route('forecast.weather'))->assertForbidden();
            $this->actingAs($viewer)->post(route('forecast.learning'), ['weather_hot_c' => 30, 'weather_cold_c' => 17])->assertForbidden();
        }
    }

    public function test_the_days_table_shows_the_weather_and_a_site_without_a_place_is_flagged(): void
    {
        $site = $this->history(8);
        $site->update(['latitude' => null, 'longitude' => null]);
        $f = app(ForecastService::class)->run($this->user('owner'), $site->id, 7);
        $this->assertStringContainsString('No latitude and longitude', implode(' ', $f['meta']['warnings']));
        $site->update(['latitude' => -1.29, 'longitude' => 36.82]);
        $d = CarbonImmutable::today()->addDays(2)->toDateString();
        $this->weather($site, $d, 'storm', 31, 21);
        $page = $this->actingAs($this->user('owner'))->get(route('forecast.index', ['site' => $site->id, 'tab' => 'days']));
        $page->assertOk()->assertSee('Heavy rain, 21°')->assertSee('31 mm rain');
        $this->assertStringNotContainsString('No latitude and longitude', $page->getContent());
    }

    public function test_the_range_follows_the_record_of_misses_once_there_is_one(): void
    {
        $site = $this->history(14);
        app(ForecastTracker::class)->backtest($site, 6);   // steady figures with a full eight weeks behind every day: no misses at all
        $mon = CarbonImmutable::today()->next(CarbonInterface::MONDAY)->toDateString();
        $row = collect(app(ForecastService::class)->run($this->user('owner'), $site->id, 14)['days'])->firstWhere('date', $mon);
        $this->assertSame(47500, $row['sales_lo'], 'never narrower than five percent either side');
        $this->assertSame(52500, $row['sales_hi']);
        $this->assertSame('high', $row['confidence']);
    }

    public function test_forecast_against_actual_opens_first_and_every_tab_has_graphs_and_a_download(): void
    {
        $site = $this->history(8);
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('forecast.index'))->assertOk()->assertSee('Forecast against actual')->assertSee('Download CSV')->assertSee('Print or save as PDF');
        $titles = ['days' => ['Sales forecast and likely range', 'Covers: expected and booked'], 'dishes' => ['Expected units over the period, top dishes', 'Expected units each day, top 5'],
            'bookings' => ['Booked covers against forecast covers', 'Bookings, and those waiting for an answer']];
        foreach ($titles as $tab => $list) {
            $page = $this->actingAs($o)->get(route('forecast.index', ['tab' => $tab, 'site' => $site->id]));
            $page->assertOk()->assertSee('data-spec', false);
            foreach ($list as $t) {
                $page->assertSee($t, false);
            }
        }
        $csv = $this->actingAs($o)->get(route('forecast.csv', ['part' => 'dishes', 'site' => $site->id]));
        $csv->assertOk();
        $this->assertStringContainsString('Dish,"Sold, last 28 days"', $csv->getContent());
        $this->assertStringContainsString('Burger', $csv->getContent());
        $this->actingAs($o)->get(route('forecast.csv', ['part' => 'days', 'site' => $site->id]))->assertOk();
    }
}
