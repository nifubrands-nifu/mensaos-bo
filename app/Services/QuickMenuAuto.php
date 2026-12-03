<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Builds two quick menu tabs from sales history: the 24 items sold most (by quantity) and the 24 that earned most (by value) over the last month.
 * It owns only the tabs coded QM-AUTO-*; hand-made tabs are never touched. The result is a draft like any other change: it reaches the tills when published.
 */
class QuickMenuAuto
{
    public const TOP = 24;

    public static function enabled(): bool
    {
        return (bool) Setting::get('quick_menu_auto');
    }

    public static function setEnabled(bool $on): void
    {
        Setting::put('quick_menu_auto', $on ? 1 : 0);
    }

    /** @return array{qty: list<string>, value: list<string>} item codes */
    public function rank(?int $days = 30): array
    {
        $codes = ConfigEntry::where('entity', 'item')->where('is_active', true)->pluck('code')->mapWithKeys(fn ($c) => [mb_strtolower($c) => $c])->all();
        $rows = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->where('sales.status', 'closed')->where('sales.closed_at', '>=', now()->subDays($days))->whereNotNull('sale_lines.sku')
            ->groupBy('sale_lines.sku')->selectRaw('sale_lines.sku as sku, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as v')->get()
            ->filter(fn ($r) => isset($codes[mb_strtolower($r->sku)]));
        $pick = fn (string $col) => $rows->sortByDesc(fn ($r) => (float) $r->{$col})->take(self::TOP)->map(fn ($r) => $codes[mb_strtolower($r->sku)])->values()->all();

        return ['qty' => $pick('q'), 'value' => $pick('v')];
    }

    /** @return int how many tabs were written */
    public function run(): int
    {
        $r = $this->rank();
        $n = 0;
        foreach ([['QM-AUTO-QTY', 'Best sellers', $r['qty'], 90], ['QM-AUTO-VAL', 'Top earners', $r['value'], 91]] as [$code, $name, $items, $pos]) {
            $e = ConfigEntry::where('entity', 'quick_menu')->where('code', $code)->first();
            if (! $items) {
                continue;          // no sales yet: leave whatever is there
            }
            $data = ['position' => $pos, 'items' => $items, 'weekdays' => []];
            if ($e) {
                $e->update(['data' => $data, 'name' => $name, 'is_active' => true, 'revision' => $e->revision + 1]);
            } else {
                ConfigEntry::create(['entity' => 'quick_menu', 'code' => $code, 'name' => $name, 'data' => $data, 'site_ids' => [], 'is_active' => true, 'revision' => 1]);
            }
            $n++;
        }

        return $n;
    }
}
