<?php

namespace App\Services\Reports;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a report is about: which sites the person may see, the dates (business dates, inclusive), one currency, and the options.
 * Amounts are never added across currencies, so a report always runs in one.
 */
final class ReportFilters
{
    public const MAX_DAYS = 366;

    /** @var list<int> */
    public array $siteIds = [];

    public string $from;

    public string $to;

    public string $currency = 'KES';

    public bool $compare = true;

    /** @var array<string, string> */
    public array $opt = [];

    public ?int $siteId = null;

    /** @var list<string> */
    public array $currencies = [];

    public function __construct(public readonly User $user) {}

    /** @param array<string, mixed> $q the query string */
    public static function fromRequest(User $u, array $q): self
    {
        $f = new self($u);
        $ok = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $f->from = $ok($q['from'] ?? null) ? $q['from'] : now()->subDays(6)->toDateString();
        $f->to = $ok($q['to'] ?? null) ? $q['to'] : now()->toDateString();
        if ($f->from > $f->to) {
            [$f->from, $f->to] = [$f->to, $f->from];
        }
        if (Carbon::parse($f->from)->diffInDays(Carbon::parse($f->to)) >= self::MAX_DAYS) {
            $f->from = Carbon::parse($f->to)->subDays(self::MAX_DAYS - 1)->toDateString();
        }
        $visible = Site::visibleTo($u)->where('is_active', true)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $want = (int) ($q['site_id'] ?? 0);
        $f->siteId = $want && in_array($want, $visible, true) ? $want : null;
        $f->siteIds = $f->siteId ? [$f->siteId] : $visible;
        $f->currencies = $f->siteIds ? DB::table('sales')->whereIn('site_id', $f->siteIds)->whereNotNull('currency')->distinct()->orderBy('currency')->pluck('currency')->all() : [];
        $cur = strtoupper(trim((string) ($q['currency'] ?? '')));
        $f->currency = in_array($cur, $f->currencies, true) ? $cur : ($f->currencies[0] ?? (Site::whereIn('id', $f->siteIds)->value('currency') ?: 'KES'));
        $f->compare = ! isset($q['compare']) || filter_var($q['compare'], FILTER_VALIDATE_BOOLEAN);
        foreach (['by'] as $k) {
            if (isset($q[$k]) && is_string($q[$k])) {
                $f->opt[$k] = mb_substr($q[$k], 0, 20);
            }
        }

        return $f;
    }

    public function days(): int
    {
        return Carbon::parse($this->from)->diffInDays(Carbon::parse($this->to)) + 1;
    }

    /** The same number of days straight before this period. */
    public function previous(): self
    {
        $p = clone $this;
        $p->to = Carbon::parse($this->from)->subDay()->toDateString();
        $p->from = Carbon::parse($p->to)->subDays($this->days() - 1)->toDateString();

        return $p;
    }

    /** @return array<string, string> */
    public function query(array $over = []): array
    {
        return array_filter(['from' => $this->from, 'to' => $this->to, 'site_id' => $this->siteId, 'currency' => $this->currency, 'compare' => $this->compare ? null : '0'] + $this->opt, fn ($v) => $v !== null && $v !== '') + $over;
    }

    /** @return array<string, array{0: string, 1: string}> preset label => [from, to] */
    public static function presets(): array
    {
        $t = now();

        return [
            'Today' => [$t->toDateString(), $t->toDateString()],
            'Yesterday' => [$t->copy()->subDay()->toDateString(), $t->copy()->subDay()->toDateString()],
            'Last 7 days' => [$t->copy()->subDays(6)->toDateString(), $t->toDateString()],
            'Last 30 days' => [$t->copy()->subDays(29)->toDateString(), $t->toDateString()],
            'This month' => [$t->copy()->startOfMonth()->toDateString(), $t->toDateString()],
            'Last month' => [$t->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $t->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'Last 90 days' => [$t->copy()->subDays(89)->toDateString(), $t->toDateString()],
        ];
    }
}
