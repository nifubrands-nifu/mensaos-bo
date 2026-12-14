<?php

namespace App\Services;

use App\Models\ForecastSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Learning from forecast against actual. Each saved forecast keeps its figures from before any correction, so learning compares what the model said
 * with what happened and never feeds on its own corrections. Per site and weekday, the typical miss over recent weeks becomes a small correction
 * (pulled towards zero while there are few days, and never more than 20% either way).
 */
class ForecastLearning
{
    public const WINDOW_DAYS = 70;

    public const MAX = 0.2;

    /** Forecast against what happened, for days before $asOf. Actuals are closed sales; days with no trade are left out. @return list<array<string, mixed>> oldest first */
    public function pairs(int $siteId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $snaps = [];
        foreach (ForecastSnapshot::where('site_id', $siteId)->whereDate('day', '>=', $from->toDateString())->whereDate('day', '<=', $to->toDateString())->whereColumn('made_on', '<=', 'day')->orderBy('made_on')->get() as $s) {
            $snaps[substr((string) $s->day, 0, 10)] = $s;   // the latest forecast made on or before the day wins
        }
        if (! $snaps) {
            return [];
        }
        $act = DB::table('sales')->where('status', 'closed')->where('site_id', $siteId)->whereDate('business_date', '>=', $from->toDateString())->whereDate('business_date', '<=', $to->toDateString())
            ->groupBy('business_date')->selectRaw('business_date d, coalesce(sum(guests),0) covers, coalesce(sum(total_cents),0) sales, count(*) orders')->get()
            ->mapWithKeys(fn ($r) => [substr((string) $r->d, 0, 10) => ['covers' => (int) $r->covers, 'sales' => (int) $r->sales, 'orders' => (int) $r->orders]])->all();
        $out = [];
        ksort($snaps);
        foreach ($snaps as $day => $s) {
            $a = $act[$day] ?? null;
            if (! $a || $a['orders'] < 1 || $s->raw_sales_cents <= 0) {
                continue;
            }
            $out[] = ['day' => $day, 'snap' => $s, 'actual' => $a];
        }

        return $out;
    }

    /** @return array<int, array{covers: float, sales: float, orders: float, n: int}> multipliers by ISO weekday (1 = Monday) */
    public function corrections(int $siteId, CarbonImmutable $asOf): array
    {
        $by = [];
        foreach ($this->pairs($siteId, $asOf->subDays(self::WINDOW_DAYS), $asOf->subDay()) as $p) {
            $by[CarbonImmutable::parse($p['day'])->dayOfWeekIso][] = $p;
        }
        $out = [];
        foreach ($by as $dow => $list) {
            $list = array_slice($list, -8);
            $n = count($list);
            if ($n < 3) {
                continue;
            }
            $m = [];
            foreach (['covers' => 'raw_covers', 'sales' => 'raw_sales_cents', 'orders' => 'raw_orders'] as $k => $col) {
                $r = [];
                foreach ($list as $p) {
                    $raw = (float) $p['snap']->{$col};
                    if ($raw > 0 && $p['actual'][$k] > 0) {
                        $r[] = $p['actual'][$k] / $raw;
                    }
                }
                $m[$k] = $this->damp($r);
            }
            $out[$dow] = $m + ['n' => $n];
        }

        return $out;
    }

    /** @param list<float> $ratios */
    private function damp(array $ratios): float
    {
        $n = count($ratios);
        if ($n < 3) {
            return 1.0;
        }
        sort($ratios);
        $median = $n % 2 ? $ratios[intdiv($n, 2)] : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2;

        return max(1 - self::MAX, min(1 + self::MAX, 1 + ($median - 1) * $n / ($n + 4)));
    }

    /** How the forecast has done over the last four weeks, against the figures it finally gave. @return array{n: int, mape: float, bias: float} percent */
    public function accuracy(int $siteId, CarbonImmutable $asOf, int $days = 28): array
    {
        $errs = [];
        $bias = [];
        foreach ($this->pairs($siteId, $asOf->subDays($days), $asOf->subDay()) as $p) {
            $f = (float) $p['snap']->sales_cents;
            if ($f > 0) {
                $e = ($p['actual']['sales'] - $f) / $f * 100;
                $errs[] = abs($e);
                $bias[] = $e;
            }
        }
        $n = count($errs);

        return ['n' => $n, 'mape' => $n ? round(array_sum($errs) / $n, 1) : 0.0, 'bias' => $n ? round(array_sum($bias) / $n, 1) : 0.0];
    }
}
