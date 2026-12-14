<?php

namespace App\Http\Controllers;

use App\Models\ForecastFactor;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Audit;
use App\Models\ForecastSnapshot;
use App\Models\WeatherDay;
use App\Services\ForecastService;
use App\Services\ForecastTracker;
use App\Services\WeatherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The business forecast: covers, sales, dishes, raw materials to buy, and bookings, for the coming days. Read-only apart from its three planning settings. */
class ForecastController extends Controller
{
    private function data(Request $r): array
    {
        abort_unless($r->user()->allows('sales.view'), 403);
        $siteId = (int) $r->query('site') ?: null;
        $days = in_array((int) $r->query('days'), [7, 14, 28], true) ? (int) $r->query('days') : 14;
        $f = app(ForecastService::class)->run($r->user(), $siteId, $days);
        if (! $r->user()->allows('purchasing.view')) {
            $f['items'] = [];   // what to buy and what it costs is for those who may see purchasing
        }

        return [$f, $days, Site::visibleTo($r->user())->orderBy('name')->get()];
    }

    public function index(Request $r)
    {
        [$f, $days, $sites] = $this->data($r);
        $ids = $sites->pluck('id')->all();
        $cur = (string) (DB::table('sales')->whereIn('site_id', $ids)->groupBy('currency')->orderByRaw('count(*) desc')->value('currency') ?: '');

        return view('business.forecast', ['f' => $f, 'days' => $days, 'sites' => $sites, 'siteId' => $f['meta']['site'] ?? ((int) $r->query('site') ?: null), 'cur' => $cur,
            'canBuy' => $r->user()->allows('purchasing.view'), 'canSet' => $r->user()->allows('config.edit'), 'tab' => $this->tab($r),
            'special' => $r->query('tab') === 'special' ? app(ForecastService::class)->observed($r->user()) : [], 'edit' => $r->query('tab') === 'special' && $r->query('edit') ? ForecastFactor::find((int) $r->query('edit')) : null, 'kinds' => ForecastFactor::KINDS]
            + $this->accuracyData($r, $f));
    }

    /** Forecast against actual opens first. */
    private function tab(Request $r): string
    {
        return in_array($r->query('tab'), ['days', 'accuracy', 'dishes', 'buy', 'bookings', 'special'], true) ? $r->query('tab') : 'accuracy';
    }

    /** Forecast against actual, what has been learned, and the weather settings: only worked out for that tab. @return array<string, mixed> */
    private function accuracyData(Request $r, array $f): array
    {
        $window = in_array((int) $r->query('window'), [14, 28, 56], true) ? (int) $r->query('window') : 28;
        $base = ['window' => $window, 'acc' => null, 'learned' => [], 'wx' => ['hot' => WeatherService::limits()['hot'], 'cold' => WeatherService::limits()['cold'], 'on' => WeatherService::enabled(), 'learn' => ForecastService::settings()['learning']]];
        if ($this->tab($r) !== 'accuracy') {
            return $base;
        }
        $siteId = $f['meta']['site'] ?? null;
        $t = app(ForecastTracker::class);
        $ids = Site::visibleTo($r->user())->pluck('id')->all();

        return ['acc' => $t->compare($r->user(), $siteId, $window), 'learned' => $t->learned($r->user(), $siteId), 'has_snaps' => ForecastSnapshot::whereIn('site_id', $siteId ? [$siteId] : $ids)->exists(),
            'wx_last' => WeatherDay::whereIn('site_id', $siteId ? [$siteId] : $ids)->max('fetched_at')] + $base;
    }

    public function weatherRefresh(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->get();
        $ok = 0;
        $skipped = [];
        foreach ($sites as $s) {
            $res = app(WeatherService::class)->fetch($s);
            $res['ok'] ? $ok++ : $skipped[] = $s->name.' ('.$res['error'].')';
        }
        Audit::record('forecast.weather_refresh', 'setting', 'forecast', null, ['sites' => $ok]);
        $msg = 'Weather updated for '.$ok.' site'.($ok === 1 ? '' : 's').'.'.($skipped ? ' Skipped: '.implode('; ', $skipped) : '');

        return redirect()->route('forecast.index', ['tab' => 'accuracy', 'site' => $r->input('site') ?: null])->with($ok ? 'ok' : 'err', $msg);
    }

    public function backtest(Request $r)
    {
        @set_time_limit(180);
        $siteId = (int) $r->input('site') ?: null;
        $sites = Site::visibleTo($r->user())->where('is_active', true)->when($siteId, fn ($q) => $q->whereKey($siteId))->get();
        $days = 0;
        foreach ($sites as $s) {
            $days += app(ForecastTracker::class)->backtest($s, 8);
        }
        Audit::record('forecast.backtest', 'setting', 'forecast', null, ['sites' => $sites->count(), 'days' => $days]);

        return redirect()->route('forecast.index', ['tab' => 'accuracy', 'site' => $siteId])->with('ok', 'Replayed '.$days.' past days across '.$sites->count().' site'.($sites->count() === 1 ? '' : 's').'. The forecast has learned from them.');
    }

    public function learningSettings(Request $r)
    {
        $in = $r->validate(['weather_hot_c' => ['required', 'integer', 'between:15,50'], 'weather_cold_c' => ['required', 'integer', 'between:-10,30', 'lt:weather_hot_c']]);
        foreach ($in as $k => $v) {
            Setting::put($k, (string) $v);
        }
        Setting::put('forecast_weather', $r->boolean('forecast_weather') ? '1' : '0');
        Setting::put('forecast_learning', $r->boolean('forecast_learning') ? '1' : '0');
        Audit::record('forecast.learning_settings', 'setting', 'forecast', null, $in + ['weather' => $r->boolean('forecast_weather'), 'learning' => $r->boolean('forecast_learning')]);

        return redirect()->route('forecast.index', ['tab' => 'accuracy'])->with('ok', 'Saved.');
    }

    public function settings(Request $r)
    {
        $in = $r->validate(['forecast_buy_days' => ['required', 'integer', 'between:1,28'], 'forecast_lead_days' => ['required', 'integer', 'between:0,30'], 'forecast_safety_days' => ['required', 'integer', 'between:0,14']]);
        foreach ($in as $k => $v) {
            Setting::put($k, (string) $v);
        }
        Audit::record('forecast.settings', 'setting', 'forecast', null, $in);

        return redirect()->route('forecast.index', ['tab' => 'buy'])->with('ok', 'Planning settings saved.');
    }

    public function factorSave(Request $r)
    {
        $in = $r->validate(['id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:120'], 'kind' => ['required', 'in:'.implode(',', array_keys(ForecastFactor::KINDS))], 'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'], 'effect_pct' => ['required', 'integer', 'between:-100,300'], 'site_id' => ['nullable', 'integer'], 'yearly' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:300']]);
        if (! empty($in['ends_on']) && \Carbon\Carbon::parse($in['starts_on'])->diffInDays(\Carbon\Carbon::parse($in['ends_on'])) > 60) {
            return back()->withErrors(['ends_on' => 'A special period can run up to 60 days. Add another for longer.'])->withInput();
        }
        if (! empty($in['site_id'])) {
            abort_unless(Site::visibleTo($r->user())->whereKey($in['site_id'])->exists(), 403);
        }
        $data = ['name' => $in['name'], 'kind' => $in['kind'], 'starts_on' => $in['starts_on'], 'ends_on' => $in['ends_on'] ?: null, 'effect_pct' => (int) $in['effect_pct'], 'site_id' => $in['site_id'] ?: null,
            'yearly' => (bool) ($in['yearly'] ?? false), 'note' => $in['note'] ?? null, 'is_active' => true];
        if (! empty($in['id'])) {
            $f = ForecastFactor::findOrFail($in['id']);
            $f->update($data);
        } else {
            $f = ForecastFactor::create($data + ['created_by' => $r->user()->id]);
        }
        Audit::record('forecast.special_day', 'forecast_factor', (string) $f->id, null, $data, null, $f->site_id);

        return redirect()->route('forecast.index', ['tab' => 'special'])->with('ok', 'Saved. The forecast now takes it into account.');
    }

    public function factorToggle(Request $r, ForecastFactor $factor)
    {
        $factor->update(['is_active' => ! $factor->is_active]);
        Audit::record('forecast.special_day', 'forecast_factor', (string) $factor->id, null, ['is_active' => $factor->is_active], null, $factor->site_id);

        return redirect()->route('forecast.index', ['tab' => 'special']);
    }

    public function factorDelete(Request $r, ForecastFactor $factor)
    {
        Audit::record('forecast.special_day.deleted', 'forecast_factor', (string) $factor->id, ['name' => $factor->name], null, null, $factor->site_id);
        $factor->delete();

        return redirect()->route('forecast.index', ['tab' => 'special'])->with('ok', 'Deleted.');
    }

    /** The fixed-date public holidays, every year, with one effect you choose. Holidays that move (Good Friday, Easter Monday, Eid) are added by hand each year. */
    public function factorPreset(Request $r)
    {
        $in = $r->validate(['effect_pct' => ['required', 'integer', 'between:-100,300']]);
        $year = now()->year;
        $made = 0;
        foreach (['01-01' => "New Year's Day", '05-01' => 'Labour Day', '06-01' => 'Madaraka Day', '10-20' => 'Mashujaa Day', '12-12' => 'Jamhuri Day', '12-25' => 'Christmas Day', '12-26' => 'Boxing Day'] as $md => $name) {
            $has = ForecastFactor::whereNull('site_id')->where('yearly', true)->where('name', $name)->exists();
            if (! $has) {
                ForecastFactor::create(['name' => $name, 'kind' => 'holiday', 'starts_on' => $year.'-'.$md, 'effect_pct' => (int) $in['effect_pct'], 'yearly' => true, 'is_active' => true, 'created_by' => $r->user()->id]);
                $made++;
            }
        }
        Audit::record('forecast.special_day.preset', 'forecast_factor', 'preset', null, ['effect_pct' => (int) $in['effect_pct'], 'added' => $made]);

        return redirect()->route('forecast.index', ['tab' => 'special'])->with('ok', $made ? $made.' public holidays added. Check the effect on each against how your days really went.' : 'Those public holidays are already there.');
    }

    /** The coming days, or the shopping list, as a spreadsheet. */
    public function csv(Request $r)
    {
        [$f] = $this->data($r);
        $part = in_array($r->query('part'), ['buy', 'accuracy', 'dishes'], true) ? $r->query('part') : 'days';
        abort_if($part === 'buy' && ! $r->user()->allows('purchasing.view'), 403);
        $safe = fn ($v) => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) ? "'".$v : $v;
        $h = fopen('php://temp', 'r+');
        if ($part === 'accuracy') {
            $a = app(ForecastTracker::class)->compare($r->user(), $f['meta']['site'] ?? null, in_array((int) $r->query('window'), [14, 28, 56], true) ? (int) $r->query('window') : 28);
            fputcsv($h, ['Date', 'Day', 'Weather', 'Forecast sales', 'Actual sales', 'Error %', 'Low', 'High', 'In range', 'Forecast covers', 'Actual covers', 'Covers error %', 'Learned adjustment %', 'Source'], ',', '"', '');
            foreach ($a['rows'] as $x) {
                fputcsv($h, [$x['date'], $x['dow'], $x['weather'], round($x['f_sales'] / 100, 2), round($x['a_sales'] / 100, 2), $x['err'], round($x['lo'] / 100, 2), round($x['hi'] / 100, 2), $x['in_range'] === null ? '' : ($x['in_range'] ? 'yes' : 'no'),
                    $x['f_covers'], $x['a_covers'], $x['cov_err'], $x['learn'], $x['backtest'] ? 'back-test' : 'live'], ',', '"', '');
            }
        } elseif ($part === 'dishes') {
            $dates = $f['dishes'] ? array_keys($f['dishes'][0]['per_day']) : [];
            fputcsv($h, array_merge(['Dish', 'Sold, last 28 days'], $dates, ['Total expected']), ',', '"', '');
            foreach ($f['dishes'] as $x) {
                fputcsv($h, array_merge([$safe($x['name']), $x['last28']], array_values($x['per_day']), [$x['total']]), ',', '"', '');
            }
        } elseif ($part === 'days') {
            fputcsv($h, ['Date', 'Day', 'Covers', 'Sales', 'Sales low', 'Sales high', 'Orders', 'Spend per cover', 'Booked covers', 'Walk-ins expected', 'Confidence'], ',', '"', '');
            foreach ($f['days'] as $d) {
                fputcsv($h, [$d['date'], $d['dow'], $d['covers'], isset($d['sales']) ? round($d['sales'] / 100, 2) : '', isset($d['sales_lo']) ? round($d['sales_lo'] / 100, 2) : '', isset($d['sales_hi']) ? round($d['sales_hi'] / 100, 2) : '', $d['orders'],
                    $d['spend'] !== null ? round($d['spend'] / 100, 2) : '', $d['booked'], $d['walkins'], $d['confidence']], ',', '"', '');
            }
        } else {
            fputcsv($h, ['Code', 'Item', 'Unit', 'On hand', 'On order', 'Expected use', 'Days left', 'Order', 'Order by', 'Estimated cost', 'Status'], ',', '"', '');
            foreach ($f['items'] as $i) {
                fputcsv($h, [$safe($i['code']), $safe($i['name']), $i['unit'], $i['on_hand'], $i['on_order'], $i['use'], $i['days_left'], $i['suggest'], $i['order_by'], $i['cost_cents'] !== null ? round($i['cost_cents'] / 100, 2) : '', $i['status']], ',', '"', '');
            }
        }
        rewind($h);

        return response(stream_get_contents($h), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="forecast-'.$part.'-'.now()->toDateString().'.csv"']);
    }
}
