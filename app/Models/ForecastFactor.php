<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/** A special day or expected event and how much it should move the forecast. */
class ForecastFactor extends Model
{
    public const KINDS = ['holiday' => 'Public holiday', 'event' => 'Event nearby', 'weather' => 'Weather', 'disruption' => 'Disruption (protest, strike, outage)', 'promotion' => 'Promotion', 'closure' => 'Closed', 'other' => 'Other'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'yearly' => 'boolean', 'is_active' => 'boolean', 'effect_pct' => 'integer'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    /** Does this factor cover the given day? A yearly one repeats on the same month and day, and may wrap the new year. */
    public function covers(CarbonImmutable $d): bool
    {
        $a = CarbonImmutable::parse($this->starts_on->toDateString());
        $b = CarbonImmutable::parse(($this->ends_on ?? $this->starts_on)->toDateString());
        if (! $this->yearly) {
            return $d >= $a && $d <= $b;
        }
        $md = fn (CarbonImmutable $x) => $x->month * 100 + $x->day;
        $s = $md($a);
        $e = $md($b);
        $x = $md($d);

        return $s <= $e ? ($x >= $s && $x <= $e) : ($x >= $s || $x <= $e);
    }

    /** The most recent day of this factor that has already passed (before today), or null. */
    public function lastOccurrence(CarbonImmutable $today): ?CarbonImmutable
    {
        for ($i = 1; $i <= ($this->yearly ? 400 : 3650); $i++) {
            $d = $today->subDays($i);
            if ($this->covers($d)) {
                return $d;
            }
        }

        return null;
    }
}
