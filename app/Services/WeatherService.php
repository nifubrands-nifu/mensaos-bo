<?php

namespace App\Services;

use App\Models\ForecastFactor;
use App\Models\Setting;
use App\Models\Site;
use App\Models\WeatherDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Weather for each site from Open-Meteo (free, no key): the coming days and the last three months. A day is grouped into fair, hot, cool, rain or heavy rain,
 * and the effect of each group on that site's sales is learned from its own history rather than guessed.
 */
class WeatherService
{
    public const URL = 'https://api.open-meteo.com/v1/forecast';

    public const CATEGORIES = ['fair' => 'Fair', 'hot' => 'Hot', 'cold' => 'Cool', 'rain' => 'Rain', 'storm' => 'Heavy rain'];

    private const HISTORY_DAYS = 91;

    public static function enabled(): bool
    {
        return Setting::get('forecast_weather') !== '0';
    }

    /** @return array{hot: int, cold: int} degrees Celsius that make a day hot, or cool */
    public static function limits(): array
    {
        $n = fn (string $k, int $def) => (int) (Setting::get($k) !== null && Setting::get($k) !== '' ? Setting::get($k) : $def);

        return ['hot' => max(15, min(50, $n('weather_hot_c', 30))), 'cold' => max(-10, min(30, $n('weather_cold_c', 17)))];
    }

    public static function category(?int $code, ?float $max, float $rain): string
    {
        $lim = self::limits();
        if (($code !== null && $code >= 95) || $rain >= 20) {
            return 'storm';
        }
        if ($rain >= 3) {
            return 'rain';
        }
        if ($max !== null && $max >= $lim['hot']) {
            return 'hot';
        }
        if ($max !== null && $max <= $lim['cold']) {
            return 'cold';
        }

        return 'fair';
    }

    /** Fetch and store the weather for one site. @return array{ok: bool, days: int, error: ?string} */
    public function fetch(Site $s): array
    {
        if ($s->latitude === null || $s->longitude === null) {
            return ['ok' => false, 'days' => 0, 'error' => 'No latitude and longitude set for this site.'];
        }
        try {
            $res = Http::timeout(15)->retry(2, 500, throw: false)->acceptJson()->get(self::URL, [
                'latitude' => round((float) $s->latitude, 4), 'longitude' => round((float) $s->longitude, 4), 'timezone' => 'auto', 'past_days' => 92, 'forecast_days' => 16,
                'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum,wind_speed_10m_max',
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'days' => 0, 'error' => 'The weather service could not be reached.'];
        }
        if (! $res->successful() || ! is_array($res->json('daily.time'))) {
            return ['ok' => false, 'days' => 0, 'error' => 'The weather service gave no usable answer (HTTP '.$res->status().').'];
        }
        $d = $res->json('daily');
        $today = CarbonImmutable::now($res->json('timezone') ?: ($s->timezone ?: config('app.timezone')))->toDateString();
        $now = now();
        $rows = [];
        foreach ($d['time'] as $i => $day) {
            $max = $d['temperature_2m_max'][$i] ?? null;
            if ($max === null) {
                continue;   // the service has no figure for this day
            }
            $rain = (float) ($d['precipitation_sum'][$i] ?? 0);
            $code = isset($d['weather_code'][$i]) ? (int) $d['weather_code'][$i] : null;
            $rows[] = ['site_id' => $s->id, 'day' => $day, 'code' => $code, 'temp_max' => $max, 'temp_min' => $d['temperature_2m_min'][$i] ?? null, 'rain_mm' => $rain,
                'wind_kph' => $d['wind_speed_10m_max'][$i] ?? null, 'category' => self::category($code, (float) $max, $rain), 'is_past' => $day < $today, 'fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        }
        if ($rows) {
            WeatherDay::upsert($rows, ['site_id', 'day'], ['code', 'temp_max', 'temp_min', 'rain_mm', 'wind_kph', 'category', 'is_past', 'fetched_at', 'updated_at']);
        }

        return ['ok' => true, 'days' => count($rows), 'error' => null];
    }

    /** @return array<int, array{ok: bool, days: int, error: ?string}> by site id */
    public function fetchAll(): array
    {
        $out = [];
        foreach (Site::where('is_active', true)->get() as $s) {
            $out[$s->id] = $this->fetch($s);
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, array<string, WeatherDay>> site id => date => weather */
    public function between(array $ids, string $from, string $to): array
    {
        $out = [];
        foreach (WeatherDay::whereIn('site_id', $ids)->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->get() as $w) {
            $out[$w->site_id][substr((string) $w->day, 0, 10)] = $w;
        }

        return $out;
    }

    /**
     * What each kind of weather has done to this site's sales on the days before $asOf: the median of (sales that day / sales on a fair day of the same weekday),
     * pulled towards zero when there are few such days. Days under a special day are left out, so a holiday is never blamed on the rain.
     *
     * @return array<string, array{pct: float, n: int}> by category (fair is the baseline and is not listed)
     */
    public function effects(int $siteId, CarbonImmutable $asOf): array
    {
        $from = $asOf->subDays(self::HISTORY_DAYS);
        $to = $asOf->subDay();
        $sales = DB::table('sales')->where('status', 'closed')->where('site_id', $siteId)->whereDate('business_date', '>=', $from->toDateString())->whereDate('business_date', '<=', $to->toDateString())
            ->groupBy('business_date')->selectRaw('business_date d, sum(total_cents) s')->pluck('s', 'd')->mapWithKeys(fn ($v, $k) => [substr((string) $k, 0, 10) => (int) $v])->all();
        $weather = $this->between([$siteId], $from->toDateString(), $to->toDateString())[$siteId] ?? [];
        if (! $sales || ! $weather) {
            return [];
        }
        $factors = ForecastFactor::where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))->get();
        $fair = [];
        $other = [];
        foreach ($sales as $date => $v) {
            $w = $weather[$date] ?? null;
            if (! $w || $v <= 0) {
                continue;
            }
            $day = CarbonImmutable::parse($date);
            if ($factors->contains(fn ($f) => $f->covers($day))) {
                continue;
            }
            if ($w->category === 'fair') {
                $fair[$day->dayOfWeekIso][] = $v;
            } else {
                $other[$w->category][] = [$day->dayOfWeekIso, $v];
            }
        }
        $out = [];
        foreach ($other as $cat => $list) {
            $ratios = [];
            foreach ($list as [$dow, $v]) {
                if (count($fair[$dow] ?? []) >= 3) {
                    $ratios[] = $v / (array_sum($fair[$dow]) / count($fair[$dow]));
                }
            }
            $n = count($ratios);
            if ($n < 3) {
                $out[$cat] = ['pct' => 0.0, 'n' => $n];

                continue;
            }
            sort($ratios);
            $median = $n % 2 ? $ratios[intdiv($n, 2)] : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2;
            $out[$cat] = ['pct' => round(max(-50.0, min(50.0, ($median - 1) * 100 * $n / ($n + 5))), 1), 'n' => $n];
        }

        return $out;
    }
}
