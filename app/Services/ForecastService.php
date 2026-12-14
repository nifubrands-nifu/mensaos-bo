<?php

namespace App\Services;

use App\Models\Event;
use App\Models\ForecastFactor;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The business forecast: covers, sales, dishes, raw materials to use and buy, and bookings, for the coming days.
 *
 * It is deliberately plain and explainable. For each coming day it takes the same weekday over the last eight trading weeks (the newest weeks
 * count most), nudges it by the recent trend, and shows a likely range and how much history it rests on. Confirmed reservations raise the cover
 * forecast when the bookings say the day will be busier than usual. Dishes and raw materials follow covers (or sales when guest counts are not
 * entered on most orders). Nothing here writes data.
 */
class ForecastService
{
    public const WEEKS = 8;

    public const DECAY = 0.85;

    /** Settings: days to buy for, days of delivery lead, days of safety stock. Whole business, edited on the forecast page. */
    public static function settings(): array
    {
        $n = fn (string $k, int $def, int $min, int $max) => max($min, min($max, (int) (Setting::get($k) ?: $def)));

        return ['horizon' => $n('forecast_buy_days', 7, 1, 28), 'lead' => $n('forecast_lead_days', 2, 0, 30), 'safety' => $n('forecast_safety_days', 1, 0, 14),
            'weather' => WeatherService::enabled(), 'learning' => Setting::get('forecast_learning') !== '0'];
    }

    /** @return list<int> */
    private function ids(User $u, ?int $siteId): array
    {
        $vis = Site::visibleTo($u)->pluck('id')->map(fn ($i) => (int) $i)->all();

        return $siteId && in_array($siteId, $vis, true) ? [$siteId] : $vis;
    }

    /** Closed sales per business day. @return array<string, array{covers: int, sales: int, orders: int, rec_orders: int, rec_sales: int}> */
    public function daily(array $ids, string $from, string $to): array
    {
        $rows = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->groupBy('business_date')->selectRaw('business_date d, coalesce(sum(guests),0) covers, coalesce(sum(total_cents),0) sales, count(*) orders,
                sum(case when guests > 0 then 1 else 0 end) rec_orders, coalesce(sum(case when guests > 0 then total_cents else 0 end),0) rec_sales')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[substr((string) $r->d, 0, 10)] = ['covers' => (int) $r->covers, 'sales' => (int) $r->sales, 'orders' => (int) $r->orders, 'rec_orders' => (int) $r->rec_orders, 'rec_sales' => (int) $r->rec_sales];
        }

        return $out;
    }

    /** Same-weekday history to a forecast: weighted mean (newest weeks count most), spread, and how many trading days it rests on. @param list<float|int> $vals oldest first */
    private function base(array $vals): ?array
    {
        $n = count($vals);
        if ($n < 2) {
            return null;
        }
        $w = 0.0;
        $s = 0.0;
        foreach (array_reverse($vals) as $k => $v) {
            $f = self::DECAY ** $k;
            $w += $f;
            $s += $f * $v;
        }
        $mean = $s / $w;
        $avg = array_sum($vals) / $n;
        $sd = sqrt(array_sum(array_map(fn ($v) => ($v - $avg) ** 2, $vals)) / $n);

        return ['mean' => $mean, 'sd' => $sd, 'n' => $n];
    }

    /** Trust in a day's forecast. A day moved by a special day is one step less certain, because the effect is a judgement. */
    private static function confidence(array $b, bool $adjusted = false): string
    {
        $cv = $b['mean'] > 0 ? $b['sd'] / $b['mean'] : 1;
        $c = $b['n'] >= 6 && $cv < 0.2 ? 'high' : ($b['n'] >= 4 && $cv < 0.35 ? 'medium' : 'low');

        return $adjusted ? ['high' => 'medium', 'medium' => 'low', 'low' => 'low'][$c] : $c;
    }

    /** Active special days for these sites, and each site's share of recent sales (to scale a one-site effect when several sites are shown together). @return array{0: list<ForecastFactor>, 1: array<int, float>} */
    private function loadFactors(array $ids, CarbonImmutable $from): array
    {
        $f = ForecastFactor::where('is_active', true)->where(fn ($q) => $q->whereNull('site_id')->orWhereIn('site_id', $ids))->get()->all();
        $shares = [];
        if (count($ids) > 1) {
            $by = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from->toDateString())->groupBy('site_id')->selectRaw('site_id, sum(total_cents) s')->pluck('s', 'site_id');
            $all = (float) $by->sum();
            foreach ($ids as $i) {
                $shares[$i] = $all > 0 ? (float) ($by[$i] ?? 0) / $all : 1 / count($ids);
            }
        }

        return [$f, $shares];
    }

    /** What the special days on a date do to it: the combined multiplier and the list that applied. A closure of everything is a multiplier of zero. @param list<ForecastFactor> $factors @return array{0: float, 1: list<array>} */
    private function effect(CarbonImmutable $d, array $factors, array $shares, bool $single): array
    {
        $mult = 1.0;
        $applied = [];
        foreach ($factors as $f) {
            if (! $f->covers($d)) {
                continue;
            }
            $eff = (float) $f->effect_pct;
            if ($f->site_id && ! $single) {
                $eff *= (float) ($shares[$f->site_id] ?? 0);   // one site's share of the total
            }
            $mult *= max(0.0, 1 + $eff / 100);
            $applied[] = ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'pct' => (int) $f->effect_pct, 'applied_pct' => round($eff, 1)];
        }

        return [min(3.0, $mult), $applied];
    }

    /**
     * What each special day did the last time it happened: that day's sales and covers against a usual same weekday in the eight weeks before it.
     * @return list<array{factor: ForecastFactor, last: ?string, sales_pct: ?float, covers_pct: ?float, closed: bool, n: int}>
     */
    public function observed(User $u): array
    {
        $ids = $this->ids($u, null);
        $today = CarbonImmutable::today();
        $out = [];
        $list = ForecastFactor::orderBy('starts_on')->get()->filter(fn ($f) => ! $f->site_id || in_array((int) $f->site_id, $ids, true));
        foreach ($list as $f) {
            $row = ['factor' => $f, 'last' => null, 'sales_pct' => null, 'covers_pct' => null, 'closed' => false, 'n' => 0];
            $d = $f->lastOccurrence($today);
            if ($d && $ids) {
                $row['last'] = $d->toDateString();
                $scope = $f->site_id ? [(int) $f->site_id] : $ids;
                $hist = $this->daily($scope, $d->subWeeks(self::WEEKS)->toDateString(), $d->toDateString());
                $act = $hist[$d->toDateString()] ?? null;
                if (! $act || $act['orders'] < 1) {
                    $row['closed'] = true;
                } else {
                    $same = [];
                    $sameC = [];
                    foreach ($hist as $date => $x) {
                        if ($date !== $d->toDateString() && $x['orders'] > 0 && CarbonImmutable::parse($date)->dayOfWeekIso === $d->dayOfWeekIso) {
                            $same[] = $x['sales'];
                            $sameC[] = $x['covers'];
                        }
                    }
                    $row['n'] = count($same);
                    if (count($same) >= 2 && array_sum($same) > 0) {
                        $row['sales_pct'] = round(($act['sales'] / (array_sum($same) / count($same)) - 1) * 100, 1);
                        $row['covers_pct'] = array_sum($sameC) > 0 && $act['covers'] > 0 ? round(($act['covers'] / (array_sum($sameC) / count($sameC)) - 1) * 100, 1) : null;
                    }
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /** How the last four weeks compare with the whole eight-week average, held back to half strength and kept between 0.85 and 1.15. The weighted weekday average already leans on recent weeks; this corrects what is left. */
    private function trend(array $daily, string $metric, CarbonImmutable $today): float
    {
        $avg = function (CarbonImmutable $a, CarbonImmutable $b) use ($daily, $metric) {
            $v = [];
            for ($d = $a; $d <= $b; $d = $d->addDay()) {
                $x = $daily[$d->toDateString()] ?? null;
                if ($x && $x['orders'] > 0) {
                    $v[] = $x[$metric];
                }
            }

            return count($v) >= 5 ? array_sum($v) / count($v) : null;
        };
        $now = $avg($today->subDays(28), $today->subDay());
        $was = $avg($today->subWeeks(self::WEEKS), $today->subDay());
        if (! $now || ! $was) {
            return 1.0;
        }

        return 1 + (max(0.85, min(1.15, $now / $was)) - 1) * 0.5;
    }

    /**
     * @return array<string, mixed> meta, days, dishes, items (purchasing and consumption), bookings, history
     */
    /**
     * The day-by-day forecast for $days from $today, using only what was known before $today. $live is false for a back-test, which leaves out bookings.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function projection(array $ids, CarbonImmutable $today, int $days, bool $live = true): array
    {
        $histFrom = $today->subWeeks(self::WEEKS);
        $daily = $ids ? $this->daily($ids, $histFrom->toDateString(), $today->subDay()->toDateString()) : [];

        $orders = array_sum(array_column($daily, 'orders'));
        $recOrders = array_sum(array_column($daily, 'rec_orders'));
        $coverage = $orders ? round($recOrders / $orders * 100) : 0;
        $basis = $coverage >= 90 ? 'covers' : 'sales';
        $trading = count(array_filter($daily, fn ($d) => $d['orders'] > 0));
        $warn = [];
        if ($trading < 14) {
            $warn[] = 'There are only '.$trading.' trading days of history, so every number below is a rough guide. It improves as sales build up.';
        }
        if ($orders && $coverage < 90) {
            $warn[] = 'Guest counts are entered on '.$coverage.'% of orders. Covers are under-counted, so dishes and raw materials are forecast from sales value instead. Entering guests on every dine-in order makes the forecast sharper.';
        }

        $byDow = ['covers' => [], 'sales' => [], 'orders' => []];
        foreach ($daily as $date => $x) {
            if ($x['orders'] < 1) {
                continue;
            }
            $dow = CarbonImmutable::parse($date)->dayOfWeekIso;
            foreach (['covers', 'sales', 'orders'] as $m) {
                $byDow[$m][$dow][] = $x[$m];
            }
        }
        $trend = ['covers' => $this->trend($daily, 'covers', $today), 'sales' => $this->trend($daily, 'sales', $today), 'orders' => $this->trend($daily, 'orders', $today)];

        // bookings and events for the coming days, and how much of a usual day the bookings make up
        $end = $today->addDays($days - 1);
        if ($live) {
            [$booked, $requested] = $this->bookings($ids, $today, $end);
            $share = $this->bookingShare($ids, $histFrom, $today->subDay(), $daily);
            $evGuests = $this->events($ids, $today, $end);
        } else {   // a back-test has only today's version of old bookings, so it leaves them out
            [$booked, $requested, $share, $evGuests] = [[], [], null, []];
        }

        $out = [];
        $covers = [];
        $salesTotal = [];
        [$factors, $shares] = $this->loadFactors($ids, $histFrom);
        $weights = fn (int $i) => (float) ($shares[$i] ?? 1.0);
        $set = self::settings();
        $wx = [];
        $wxEff = [];
        $missing = [];
        $lastFetch = null;
        if ($set['weather']) {
            $ws = app(WeatherService::class);
            $wx = $ws->between($ids, $today->toDateString(), $today->addDays($days - 1)->toDateString());
            foreach ($ids as $sid) {
                $wxEff[$sid] = $ws->effects($sid, $today);
            }
            $missing = Site::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('latitude')->orWhereNull('longitude'))->orderBy('name')->pluck('name')->all();
            $lastFetch = $live ? \App\Models\WeatherDay::whereIn('site_id', $ids)->max('fetched_at') : null;
        }
        $corr = [];
        $acc = null;
        if ($set['learning']) {
            $learning = app(ForecastLearning::class);
            foreach ($ids as $sid) {
                $corr[$sid] = $learning->corrections($sid, $today);
            }
            $acc = count($ids) === 1 ? $learning->accuracy($ids[0], $today) : null;
            $acc = $acc && $acc['n'] >= 8 ? $acc : null;
        }
        $spendCents = array_sum(array_column($daily, 'rec_sales'));
        $spendCovers = array_sum(array_column($daily, 'covers'));
        for ($i = 0; $i < $days; $i++) {
            $d = $today->addDays($i);
            $key = $d->toDateString();
            $row = ['date' => $key, 'dow' => $d->format('D'), 'covers' => null, 'sales' => null, 'orders' => null, 'spend' => null, 'confidence' => 'none', 'booked' => (int) ($booked[$key]['covers'] ?? 0),
                'factors' => [], 'closed' => false, 'bookings' => (int) ($booked[$key]['n'] ?? 0), 'requested' => (int) ($requested[$key] ?? 0), 'walkins' => null, 'event_guests' => (int) ($evGuests[$key] ?? 0), 'adjusted' => false];
            $row['weather'] = null;
            $row['learn'] = null;
            $row['raw'] = null;
            $bc = $this->base($byDow['covers'][$d->dayOfWeekIso] ?? []);
            $bs = $this->base($byDow['sales'][$d->dayOfWeekIso] ?? []);
            $bo = $this->base($byDow['orders'][$d->dayOfWeekIso] ?? []);
            if ($bs && $bo) {
                $sales = $bs['mean'] * $trend['sales'];
                $c = $bc ? $bc['mean'] * $trend['covers'] : 0;
                if ($bc && $row['booked'] > 0 && $share) {   // bookings say the day is busier than usual: lean towards what they imply
                    $implied = $row['booked'] / $share;
                    if ($implied > $c * 1.15) {
                        $lift = (($c + $implied) / 2) / max(1, $c);
                        $c = ($c + $implied) / 2;
                        $sales *= $lift;
                        $row['adjusted'] = true;
                    }
                }
                [$mult, $applied] = $this->effect($d, $factors, $shares, count($ids) === 1);
                $ordersF = $bo['mean'] * $trend['orders'];
                if ($applied) {   // special days and expected events move the whole day
                    $c *= $mult;
                    $sales *= $mult;
                    $ordersF *= $mult;
                }
                [$wp, $wInfo] = $this->weatherPct($d, $ids, $wx, $wxEff, $weights);
                if ($wp != 0.0 && $mult > 0) {   // the weather, as learned from this site's own days
                    $c *= 1 + $wp / 100;
                    $sales *= 1 + $wp / 100;
                    $ordersF *= 1 + $wp / 100;
                }
                $floor = fn (float $v) => ($bc && $mult > 0 && $row['booked'] > $v) ? (float) $row['booked'] : $v;   // never below what is already booked
                $c = $floor($c);
                $raw = [(int) round($c), (int) round($sales), (int) round($ordersF)];   // before the learned correction
                [$lc, $ls, $lo, $lInfo] = $this->learnedMult($d, $ids, $corr, $weights);
                if ($mult > 0 && $lInfo) {
                    $c = $floor($c * $lc);
                    $sales *= $ls;
                    $ordersF *= $lo;
                }
                $spread = $bs['mean'] > 0 ? min(0.6, $bs['sd'] / $bs['mean']) : 0.3;
                if ($acc) {   // once there is a record of misses, the range follows what the forecast really got wrong
                    $spread = max(0.05, min(0.6, $acc['mape'] / 100 * 1.25));
                }
                $row = array_replace($row, ['covers' => (int) round($c), 'sales' => (int) round($sales), 'sales_lo' => (int) round($sales * (1 - $spread)), 'sales_hi' => (int) round($sales * (1 + $spread)),
                    'orders' => (int) round($ordersF), 'confidence' => $acc ? self::confidenceFromMiss($acc['mape'], (bool) $applied) : self::confidence($bs, (bool) $applied), 'history' => $bs['n'], 'factors' => $applied, 'closed' => $applied && $mult <= 0,
                    'weather' => $wInfo, 'learn' => $mult > 0 ? $lInfo : null, 'raw' => $raw]);
                $row['spend'] = $spendCovers > 0 && $row['covers'] > 0 ? (int) round($spendCents / $spendCovers) : null;
                $row['walkins'] = $bc ? max(0, $row['covers'] - $row['booked']) : null;
            }
            $out[] = $row;
            $covers[$key] = $row['covers'];
            $salesTotal[$key] = $row['sales'];
        }

        $wxMeta = ['enabled' => $set['weather'], 'missing' => $missing, 'last_fetch' => $lastFetch ? (string) $lastFetch : null];

        return ['rows' => $out, 'covers' => $covers, 'sales' => $salesTotal, 'basis' => $basis, 'coverage' => $coverage, 'trading' => $trading, 'warn' => $warn, 'trend' => $trend, 'share' => $share, 'daily' => $daily,
            'weather' => $wxMeta, 'accuracy' => $acc];
    }

    /** Learned effect of the day's weather: the percentage to apply, and what it was based on. @return array{0: float, 1: ?array<string, mixed>} */
    private function weatherPct(CarbonImmutable $d, array $ids, array $wx, array $eff, callable $w): array
    {
        $key = $d->toDateString();
        $total = 0.0;
        $info = null;
        foreach ($ids as $sid) {
            $row = $wx[$sid][$key] ?? null;
            if (! $row) {
                continue;
            }
            $e = $eff[$sid][$row->category] ?? ['pct' => 0.0, 'n' => 0];
            $total += $w($sid) * $e['pct'];
            $info ??= ['cat' => $row->category, 'label' => WeatherService::CATEGORIES[$row->category] ?? $row->category, 'temp' => $row->temp_max, 'rain' => $row->rain_mm, 'n' => $e['n']];
        }
        if ($info) {
            $info['pct'] = round($total, 1);
        }

        return [round($total, 1), $info];
    }

    /** The learned correction for the weekday, weighted across sites. @return array{0: float, 1: float, 2: float, 3: ?array<string, mixed>} covers, sales, orders, what to show */
    private function learnedMult(CarbonImmutable $d, array $ids, array $corr, callable $w): array
    {
        $m = ['covers' => 0.0, 'sales' => 0.0, 'orders' => 0.0];
        $n = 0;
        foreach ($ids as $sid) {
            $c = $corr[$sid][$d->dayOfWeekIso] ?? null;
            foreach ($m as $k => $_) {
                $m[$k] += $w($sid) * ($c[$k] ?? 1.0);
            }
            $n += $c['n'] ?? 0;
        }
        $show = abs($m['sales'] - 1) >= 0.001 || abs($m['covers'] - 1) >= 0.001 || abs($m['orders'] - 1) >= 0.001;

        return [$m['covers'], $m['sales'], $m['orders'], $show ? ['sales_pct' => round(($m['sales'] - 1) * 100, 1), 'covers_pct' => round(($m['covers'] - 1) * 100, 1), 'n' => (int) round($n / max(1, count($ids)))] : null];
    }

    /** Trust from how far the forecast has actually been out: under 10% high, under 20% medium. One step less on a day moved by a special day. */
    private static function confidenceFromMiss(float $mape, bool $adjusted): string
    {
        $c = $mape < 10 ? 'high' : ($mape < 20 ? 'medium' : 'low');

        return $adjusted ? ['high' => 'medium', 'medium' => 'low', 'low' => 'low'][$c] : $c;
    }

    /**
     * @return array<string, mixed> meta, days, dishes, items (purchasing and consumption), bookings, history
     */
    public function run(User $u, ?int $siteId, int $days = 14): array
    {
        $ids = $this->ids($u, $siteId);
        $siteId = count($ids) === 1 ? $ids[0] : null;
        $days = max(3, min(28, $days));
        $set = self::settings();
        $today = CarbonImmutable::today();
        $p = $this->projection($ids, $today, $days, true);
        [$out, $covers, $salesTotal, $basis, $coverage, $trading, $warn, $trend, $share, $daily] = [$p['rows'], $p['covers'], $p['sales'], $p['basis'], $p['coverage'], $p['trading'], $p['warn'], $p['trend'], $p['share'], $p['daily']];
        if ($set['weather'] && $p['weather']['missing']) {
            $warn[] = 'No latitude and longitude for '.implode(', ', array_slice($p['weather']['missing'], 0, 3)).(count($p['weather']['missing']) > 3 ? ' and more' : '').', so the weather is not used there. Add them under Sites.';
        }

        $basisDay = fn (string $k) => $basis === 'covers' ? ($covers[$k] ?? 0) : ($salesTotal[$k] ?? 0);
        $dishes = $this->dishes($u, $siteId, $ids, $today, $basis, array_keys($covers), $basisDay);
        $items = $this->items($u, $siteId, $ids, $today, $basis, array_keys($covers), $basisDay, $set);

        return ['meta' => ['basis' => $basis, 'coverage' => $coverage, 'trading_days' => $trading, 'weeks' => self::WEEKS, 'warnings' => $warn, 'settings' => $set, 'site' => $siteId, 'today' => $today->toDateString(),
            'trend' => ['covers' => round(($trend['covers'] - 1) * 100, 1), 'sales' => round(($trend['sales'] - 1) * 100, 1)], 'booking_share' => $share ? round($share * 100) : null, 'weather' => $p['weather'], 'accuracy' => $p['accuracy']],
            'days' => $out, 'dishes' => $dishes, 'items' => $items, 'pace' => $this->pace($ids, $today),
            'history' => collect($daily)->sortKeys()->slice(-28)->map(fn ($x, $k) => ['date' => $k, 'covers' => $x['covers'], 'sales' => $x['sales'], 'orders' => $x['orders']])->values()->all()];
    }

    /** Confirmed and seated bookings per local day (count, covers), and pending requests per day. @return array{0: array, 1: array} */
    private function bookings(array $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $booked = [];
        $req = [];
        $tz = Site::whereIn('id', $ids)->pluck('timezone', 'id');
        $rows = Reservation::whereIn('site_id', $ids)->whereIn('status', ['requested', 'confirmed', 'seated'])->where('starts_at', '>=', $from->subDay()->startOfDay())->where('starts_at', '<=', $to->addDay()->endOfDay())->get(['site_id', 'party_size', 'starts_at', 'status']);
        foreach ($rows as $r) {
            $d = $r->starts_at->copy()->setTimezone($tz[$r->site_id] ?? 'UTC')->toDateString();
            if ($d < $from->toDateString() || $d > $to->toDateString()) {
                continue;
            }
            if ($r->status === 'requested') {
                $req[$d] = ($req[$d] ?? 0) + 1;

                continue;
            }
            $booked[$d]['covers'] = ($booked[$d]['covers'] ?? 0) + (int) $r->party_size;
            $booked[$d]['n'] = ($booked[$d]['n'] ?? 0) + 1;
        }

        return [$booked, $req];
    }

    /** What share of a usual day's covers came from reservations, from days that had both. Null when there is too little to say. */
    private function bookingShare(array $ids, CarbonImmutable $from, CarbonImmutable $to, array $daily): ?float
    {
        $tz = Site::whereIn('id', $ids)->pluck('timezone', 'id');
        $by = [];
        $rows = Reservation::whereIn('site_id', $ids)->whereIn('status', ['confirmed', 'seated', 'completed'])->where('starts_at', '>=', $from->subDay()->startOfDay())->where('starts_at', '<=', $to->addDay()->endOfDay())->get(['site_id', 'party_size', 'starts_at']);
        foreach ($rows as $r) {
            $d = $r->starts_at->copy()->setTimezone($tz[$r->site_id] ?? 'UTC')->toDateString();
            $by[$d] = ($by[$d] ?? 0) + (int) $r->party_size;
        }
        $b = 0;
        $c = 0;
        $n = 0;
        foreach ($by as $d => $cov) {
            if (($daily[$d]['covers'] ?? 0) > 0) {
                $b += min($cov, $daily[$d]['covers']);
                $c += $daily[$d]['covers'];
                $n++;
            }
        }

        return $n >= 4 && $c > 0 ? min(0.95, max(0.05, $b / $c)) : null;
    }

    /** @return array<string, int> local date => guests of confirmed events */
    private function events(array $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = Site::whereIn('id', $ids)->pluck('timezone', 'id');
        $out = [];
        foreach (Event::whereIn('site_id', $ids)->where('status', 'confirmed')->where('starts_at', '>=', $from->subDay()->startOfDay())->where('starts_at', '<=', $to->addDay()->endOfDay())->get(['site_id', 'starts_at', 'guests_expected', 'guests_guaranteed']) as $e) {
            $d = $e->starts_at->copy()->setTimezone($tz[$e->site_id] ?? 'UTC')->toDateString();
            if ($d >= $from->toDateString() && $d <= $to->toDateString()) {
                $out[$d] = ($out[$d] ?? 0) + (int) ($e->guests_guaranteed ?: $e->guests_expected);
            }
        }

        return $out;
    }

    /** Bookings made in the last 28 days against the 28 before: is demand for tables rising or falling? */
    private function pace(array $ids, CarbonImmutable $today): array
    {
        $n = fn (CarbonImmutable $a, CarbonImmutable $b) => Reservation::whereIn('site_id', $ids)->whereNotIn('status', ['cancelled'])->where('created_at', '>=', $a->startOfDay())->where('created_at', '<', $b->startOfDay())->selectRaw('count(*) n, coalesce(sum(party_size),0) c')->first();
        $now = $n($today->subDays(28), $today->addDay());
        $was = $n($today->subDays(56), $today->subDays(28));

        return ['now' => (int) $now->n, 'was' => (int) $was->n, 'covers_now' => (int) $now->c, 'covers_was' => (int) $was->c, 'pct' => $was->n > 0 ? round(($now->n - $was->n) / $was->n * 100) : null];
    }

    /** Units of each dish to expect, from how much of it sold per cover (or per unit of sales) over the last 28 days. */
    private function dishes(User $u, ?int $siteId, array $ids, CarbonImmutable $today, string $basis, array $dates, callable $basisDay): array
    {
        $from = $today->subDays(28)->toDateString();
        $to = $today->subDay()->toDateString();
        $tot = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->selectRaw('coalesce(sum(guests),0) c, coalesce(sum(total_cents),0) s')->first();
        $den = $basis === 'covers' ? (float) $tot->c : (float) $tot->s;
        if ($den <= 0) {
            return [];
        }
        $rows = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereIn('sale_lines.site_id', $ids)->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->groupBy('sale_lines.sku', 'sale_lines.name')->selectRaw('sale_lines.sku sku, sale_lines.name name, sum(sale_lines.qty) q')->get()
            ->groupBy(fn ($r) => $r->sku !== null && $r->sku !== '' ? mb_strtolower($r->sku) : 'n:'.mb_strtolower($r->name))
            ->map(fn ($g) => ['sku' => (string) $g->first()->sku, 'name' => (string) $g->sortByDesc('q')->first()->name, 'q' => (float) $g->sum('q')])->sortByDesc('q')->take(15);
        $out = [];
        foreach ($rows as $r) {
            $rate = $r['q'] / $den;
            $per = [];
            foreach ($dates as $d) {
                $per[$d] = (int) round($rate * $basisDay($d));
            }
            $out[] = ['sku' => $r['sku'], 'name' => $r['name'], 'per_day' => $per, 'total' => array_sum($per), 'last28' => round($r['q'], 1)];
        }

        return $out;
    }

    /** Raw materials: what the coming days should use (from the recipes of what sells) and what to buy so that stock lasts. @return list<array<string, mixed>> */
    private function items(User $u, ?int $siteId, array $ids, CarbonImmutable $today, string $basis, array $dates, callable $basisDay, array $set): array
    {
        $from = $today->subDays(28)->toDateString();
        $to = $today->subDay()->toDateString();
        $tot = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->selectRaw('coalesce(sum(guests),0) c, coalesce(sum(total_cents),0) s')->first();
        $den = $basis === 'covers' ? (float) $tot->c : (float) $tot->s;
        $rates = [];
        if ($den > 0) {
            foreach (app(RecipeService::class)->theoreticalDaily($u, $from, $to, $siteId) as $item => $byDate) {
                $rates[(int) $item] = array_sum($byDate) / $den;
            }
        }
        $buyDates = array_slice($dates, 0, $set['horizon']);
        $onHand = StockLedger::whereIn('site_id', $ids)->groupBy('stock_item_id')->selectRaw('stock_item_id i, sum(qty) q')->pluck('q', 'i');
        $onOrder = DB::table('purchase_order_lines')->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')->whereIn('purchase_orders.site_id', $ids)
            ->whereIn('purchase_orders.status', ['submitted', 'approved', 'partially_received'])->groupBy('purchase_order_lines.stock_item_id')
            ->selectRaw('purchase_order_lines.stock_item_id i, sum(purchase_order_lines.qty - purchase_order_lines.received_qty) q')->pluck('q', 'i');
        $recipes = app(RecipeService::class);
        $out = [];
        foreach (StockItem::where('is_active', true)->get() as $i) {
            $rate = $rates[$i->id] ?? 0.0;
            $hand = round((float) ($onHand[$i->id] ?? 0), 3);
            if ($rate <= 0 && $hand <= 0 && (float) $i->reorder_level <= 0) {
                continue;
            }
            $per = [];
            foreach ($dates as $d) {
                $per[$d] = round($rate * $basisDay($d), 3);
            }
            $horizonUse = round(array_sum(array_intersect_key($per, array_flip($buyDates))), 3);
            $avg = count($buyDates) ? $horizonUse / count($buyDates) : 0.0;
            $ord = round((float) ($onOrder[$i->id] ?? 0), 3);
            $left = $avg > 0 ? ($hand + $ord) / $avg : null;                 // days the stock and what is already ordered will last
            $lastsOnHand = $avg > 0 ? $hand / $avg : null;
            $need = $avg * ($set['lead'] + count($buyDates) + $set['safety']) + (float) $i->reorder_level - $hand - $ord;
            $suggest = $need > 0 ? round($need, 3) : 0.0;
            $status = 'ok';
            if ($suggest > 0) {
                $status = ($lastsOnHand !== null && $lastsOnHand <= $set['lead']) || ($avg <= 0 && $hand < (float) $i->reorder_level) ? 'now' : 'soon';
            }
            if ($avg <= 0 && $hand >= (float) $i->reorder_level) {
                $status = 'ok';
            }
            $orderBy = $suggest > 0 && $lastsOnHand !== null ? $today->addDays(max(0, (int) floor($lastsOnHand) - $set['lead']))->toDateString() : ($status === 'now' ? $today->toDateString() : null);
            $cost = null;
            if ($suggest > 0) {
                $uc = $recipes->unitCost($i);
                $cost = $uc !== null ? (int) round($uc * $suggest) : null;
            }
            $out[] = ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'on_hand' => $hand, 'on_order' => $ord, 'reorder_level' => (float) $i->reorder_level, 'per_day' => $per, 'use' => $horizonUse,
                'days_left' => $left !== null ? round($left, 1) : null, 'suggest' => $suggest, 'status' => $status, 'order_by' => $orderBy, 'cost_cents' => $cost];
        }
        $rank = ['now' => 0, 'soon' => 1, 'ok' => 2];
        usort($out, fn ($a, $b) => [$rank[$a['status']], -$a['use']] <=> [$rank[$b['status']], -$b['use']]);

        return $out;
    }
}
