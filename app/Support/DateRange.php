<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * One date filter for every transaction list: a preset (today, this month …) or a custom from/to range.
 * Reads `range`, `from` and `to` from the request; bad dates are ignored rather than failing the page.
 */
final class DateRange
{
    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', 'month' => 'This month', 'lastmonth' => 'Last month', 'd30' => 'Last 30 days', 'year' => 'This year'];

    public function __construct(public readonly ?string $from, public readonly ?string $to, public readonly string $preset = '') {}

    public static function parse(array $in, ?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now();
        $p = (string) ($in['range'] ?? '');
        $ranges = [
            'today' => [$now, $now],
            'yesterday' => [$now->subDay(), $now->subDay()],
            'week' => [$now->startOfWeek(), $now->endOfWeek()],
            'month' => [$now->startOfMonth(), $now->endOfMonth()],
            'lastmonth' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'd30' => [$now->subDays(29), $now],
            'year' => [$now->startOfYear(), $now->endOfYear()],
        ];
        if (isset($ranges[$p])) {
            return new self($ranges[$p][0]->toDateString(), $ranges[$p][1]->toDateString(), $p);
        }
        $from = self::date($in['from'] ?? null);
        $to = self::date($in['to'] ?? null);
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return new self($from, $to, '');
    }

    private static function date(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $v)->toDateString() === $v ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function active(): bool
    {
        return $this->from !== null || $this->to !== null;
    }

    public function label(): string
    {
        if ($this->preset !== '') {
            return self::PRESETS[$this->preset];
        }

        return $this->active() ? ($this->from ?? '…').' to '.($this->to ?? '…') : 'All dates';
    }

    /** @param Builder|\Illuminate\Database\Query\Builder $q */
    public function apply($q, string $column)
    {
        return $q->when($this->from, fn ($x) => $x->whereDate($column, '>=', $this->from))
            ->when($this->to, fn ($x) => $x->whereDate($column, '<=', $this->to));
    }
}
