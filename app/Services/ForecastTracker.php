<?php

namespace App\Services;

use App\Models\ForecastSnapshot;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Saves what the forecast said each day, replays the past to give the learning a head start, and compares forecast with actual. */
class ForecastTracker
{
    public function __construct(private ForecastService $svc, private ForecastLearning $learning) {}

    /** Save the forecast for the next $days days for a site, as made on $today. @return int days saved */
    public function snapshot(Site $s, int $days = 14, ?CarbonImmutable $today = null, string $source = 'live'): int
    {
        $today ??= CarbonImmutable::today();
        $p = $this->svc->projection([$s->id], $today, max(1, $days), $source === 'live');
        $n = 0;
        foreach ($p['rows'] as $r) {
            if ($r['sales'] === null || ! $r['raw']) {
                continue;   // not enough history for that day
            }
            ForecastSnapshot::updateOrCreate(['site_id' => $s->id, 'day' => $r['date'], 'made_on' => $today->toDateString()], [
                'source' => $source, 'covers' => $r['covers'], 'sales_cents' => $r['sales'], 'orders' => $r['orders'], 'sales_lo_cents' => $r['sales_lo'] ?? 0, 'sales_hi_cents' => $r['sales_hi'] ?? 0,
                'raw_covers' => $r['raw'][0], 'raw_sales_cents' => $r['raw'][1], 'raw_orders' => $r['raw'][2], 'confidence' => $r['confidence'], 'weather' => $r['weather']['cat'] ?? null,
                'weather_pct' => $r['weather']['pct'] ?? 0, 'learn_sales_pct' => $r['learn']['sales_pct'] ?? 0, 'learn_covers_pct' => $r['learn']['covers_pct'] ?? 0,
            ]);
            $n++;
        }

        return $n;
    }

    /**
     * Replay the last $weeks weeks one day at a time: for each day that traded, forecast it from only what was known before it, as the engine would have, and learn
     * from the misses as it goes. Days that already have a live forecast are left alone.
     *
     * @return int days replayed
     */
    public function backtest(Site $s, int $weeks = 8): int
    {
        $today = CarbonImmutable::today();
        $from = $today->subWeeks($weeks);
        ForecastSnapshot::where('site_id', $s->id)->where('source', 'backtest')->whereDate('day', '>=', $from->toDateString())->delete();
        $traded = DB::table('sales')->where('status', 'closed')->where('site_id', $s->id)->whereDate('business_date', '>=', $from->toDateString())->whereDate('business_date', '<', $today->toDateString())
            ->groupBy('business_date')->pluck('business_date')->map(fn ($d) => substr((string) $d, 0, 10))->sort()->values()->all();
        $live = ForecastSnapshot::where('site_id', $s->id)->where('source', 'live')->whereDate('day', '>=', $from->toDateString())->get()->mapWithKeys(fn ($x) => [substr((string) $x->day, 0, 10).'|'.substr((string) $x->made_on, 0, 10) => 1])->all();
        $n = 0;
        foreach ($traded as $day) {
            if (isset($live[$day.'|'.$day])) {
                continue;
            }
            $n += $this->snapshot($s, 1, CarbonImmutable::parse($day), 'backtest');
        }

        return $n;
    }

    /** Back-test every site that has no saved forecasts yet. @return array<int, int> site id => days */
    public function backfillNew(int $weeks = 8): array
    {
        $out = [];
        foreach (Site::where('is_active', true)->get() as $s) {
            if (! ForecastSnapshot::where('site_id', $s->id)->exists()) {
                $out[$s->id] = $this->backtest($s, $weeks);
            }
        }

        return $out;
    }

    /**
     * Forecast against actual for finished days. A day counts only when every site shown has a saved forecast for it.
     *
     * @return array{rows: list<array<string, mixed>>, summary: ?array<string, mixed>, weekdays: list<array<string, mixed>>, sites: int}
     */
    public function compare(User $u, ?int $siteId, int $days = 28): array
    {
        $vis = Site::visibleTo($u)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $ids = $siteId && in_array($siteId, $vis, true) ? [$siteId] : $vis;
        $today = CarbonImmutable::today();
        $by = [];
        $used = [];
        foreach ($ids as $sid) {
            foreach ($this->learning->pairs($sid, $today->subDays($days), $today->subDay()) as $p) {
                $by[$p['day']][$sid] = $p;
                $used[$sid] = true;
            }
        }
        $n = count($used);
        $rows = [];
        ksort($by);
        foreach ($by as $day => $list) {
            if (count($list) < $n) {
                continue;
            }
            $f = ['sales' => 0, 'covers' => 0, 'lo' => 0, 'hi' => 0];
            $a = ['sales' => 0, 'covers' => 0];
            $learn = [];
            $wx = null;
            $backtest = false;
            foreach ($list as $p) {
                $s = $p['snap'];
                $f['sales'] += (int) $s->sales_cents;
                $f['covers'] += (int) $s->covers;
                $f['lo'] += (int) $s->sales_lo_cents;
                $f['hi'] += (int) $s->sales_hi_cents;
                $a['sales'] += $p['actual']['sales'];
                $a['covers'] += $p['actual']['covers'];
                $learn[] = (float) $s->learn_sales_pct;
                $wx ??= $s->weather;
                $backtest = $backtest || $s->source === 'backtest';
            }
            $d = CarbonImmutable::parse($day);
            $rows[] = ['date' => $day, 'dow' => $d->format('D'), 'dow_n' => $d->dayOfWeekIso, 'weather' => $wx, 'f_sales' => $f['sales'], 'a_sales' => $a['sales'], 'lo' => $f['lo'], 'hi' => $f['hi'],
                'err' => $f['sales'] > 0 ? round(($a['sales'] - $f['sales']) / $f['sales'] * 100, 1) : null, 'in_range' => $f['hi'] > 0 ? ($a['sales'] >= $f['lo'] && $a['sales'] <= $f['hi']) : null,
                'f_covers' => $f['covers'], 'a_covers' => $a['covers'], 'cov_err' => $f['covers'] > 0 ? round(($a['covers'] - $f['covers']) / $f['covers'] * 100, 1) : null,
                'learn' => round(array_sum($learn) / max(1, count($learn)), 1), 'backtest' => $backtest];
        }
        if (! $rows) {
            return ['rows' => [], 'summary' => null, 'weekdays' => [], 'sites' => $n];
        }
        $abs = fn (array $v) => $v ? round(array_sum(array_map('abs', $v)) / count($v), 1) : 0.0;
        $avg = fn (array $v) => $v ? round(array_sum($v) / count($v), 1) : 0.0;
        $se = array_values(array_filter(array_column($rows, 'err'), fn ($x) => $x !== null));
        $ce = array_values(array_filter(array_column($rows, 'cov_err'), fn ($x) => $x !== null));
        $rng = array_values(array_filter(array_column($rows, 'in_range'), fn ($x) => $x !== null));
        $summary = ['n' => count($rows), 'mape' => $abs($se), 'bias' => $avg($se), 'cov_mape' => $abs($ce), 'in_range' => $rng ? round(100 * count(array_filter($rng)) / count($rng)) : null,
            'f_sales' => array_sum(array_column($rows, 'f_sales')), 'a_sales' => array_sum(array_column($rows, 'a_sales')), 'backtest' => count(array_filter(array_column($rows, 'backtest')))];
        $wd = [];
        foreach ($rows as $r) {
            if ($r['err'] !== null) {
                $wd[$r['dow_n']]['dow'] = $r['dow'];
                $wd[$r['dow_n']]['e'][] = $r['err'];
            }
        }
        ksort($wd);
        $weekdays = array_values(array_map(fn ($x) => ['dow' => $x['dow'], 'n' => count($x['e']), 'mape' => $abs($x['e']), 'bias' => $avg($x['e'])], $wd));

        return ['rows' => $rows, 'summary' => $summary, 'weekdays' => $weekdays, 'sites' => $n];
    }

    /** What the engine has learned for each site now: weekday corrections and the effect of each kind of weather. @return list<array<string, mixed>> */
    public function learned(User $u, ?int $siteId): array
    {
        $vis = Site::visibleTo($u)->orderBy('name')->get();
        $sites = $siteId ? $vis->where('id', $siteId) : $vis;
        $today = CarbonImmutable::today();
        $ws = app(WeatherService::class);
        $out = [];
        foreach ($sites->take(8) as $s) {
            $corr = $this->learning->corrections($s->id, $today);
            $days = [];
            foreach ($corr as $dow => $c) {
                $days[] = ['dow' => CarbonImmutable::parse('monday this week')->addDays($dow - 1)->format('D'), 'sales' => round(($c['sales'] - 1) * 100, 1), 'covers' => round(($c['covers'] - 1) * 100, 1), 'n' => $c['n']];
            }
            $out[] = ['site' => $s->name, 'has_coords' => $s->latitude !== null && $s->longitude !== null, 'weekdays' => $days, 'weather' => $ws->effects($s->id, $today)];
        }

        return $out;
    }
}
