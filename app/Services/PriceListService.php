<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The prices on one price list, edited as a grid ("sku, size, price" per line). Each priced item is a `list_price` config row, so prices
 * travel in packages, are versioned, audited and can be rolled back like everything else. Removing a line retires its row.
 */
class PriceListService
{
    public static function rowCode(string $list, string $sku, string $size): string
    {
        return 'P-'.strtoupper(substr(sha1(mb_strtolower($list.'|'.$sku.'|'.$size)), 0, 20));
    }

    /** @return list<ConfigEntry> active price rows of a list, sorted by SKU */
    public function rows(ConfigEntry $list): array
    {
        return ConfigEntry::where('entity', 'list_price')->where('is_active', true)->get()
            ->filter(fn ($r) => ($r->data['price_list'] ?? null) === $list->code)
            ->sortBy(fn ($r) => mb_strtolower(($r->data['sku'] ?? '').'|'.($r->data['size'] ?? '')))->values()->all();
    }

    public function toText(ConfigEntry $list): string
    {
        return collect($this->rows($list))->map(fn ($r) => $r->data['sku'].', '.($r->data['size'] ?? '').', '.rtrim(rtrim(number_format((float) $r->data['price'], 2, '.', ''), '0'), '.'))->join("\n");
    }

    /**
     * Parses lines like "lemon-cake, , 450" or "latte, Large, 320.50" (SKU, size (blank for none), price). Tabs and semicolons also separate,
     * so a paste from a spreadsheet works. @return array{0: array<string, array{sku: string, size: string, price: float}>, 1: array<int, string>}
     */
    public function parse(string $text): array
    {
        $rows = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || preg_match('/^sku\b/i', $line)) {
                continue;
            }
            $cols = array_map('trim', preg_split('/[,;\t]/', $line));
            if (count($cols) === 2) {
                $cols = [$cols[0], '', $cols[1]];
            }
            if (count($cols) !== 3 || $cols[0] === '') {
                $errors[$i + 1] = 'Line '.($i + 1).': use "sku, size, price" (leave size blank for none).';
                continue;
            }
            [$sku, $size, $price] = $cols;
            if (! is_numeric($price) || (float) $price < 0) {
                $errors[$i + 1] = 'Line '.($i + 1).": \"$price\" is not a valid price.";
                continue;
            }
            $k = mb_strtolower($sku.'|'.$size);
            if (isset($rows[$k])) {
                $errors[$i + 1] = 'Line '.($i + 1).": $sku".($size !== '' ? " ($size)" : '').' is listed twice.';
                continue;
            }
            $rows[$k] = ['sku' => mb_substr($sku, 0, 60), 'size' => mb_substr($size, 0, 40), 'price' => round((float) $price, 2)];
        }

        return [$rows, $errors];
    }

    /** @return array{added: int, changed: int, removed: int} */
    public function save(User $by, ConfigEntry $list, string $text): array
    {
        if (! $by->allows('config.edit') || ! app(ConfigService::class)->canTouch($by, $list)) {
            throw new ApiError('You may not change this price list.', 'FORBIDDEN', 403);
        }
        [$rows, $errors] = $this->parse($text);
        if ($errors) {
            throw ValidationException::withMessages(['prices' => array_values($errors)]);
        }

        return DB::transaction(function () use ($by, $list, $rows) {
            $existing = ConfigEntry::where('entity', 'list_price')->get()->filter(fn ($r) => ($r->data['price_list'] ?? null) === $list->code)->keyBy('code');
            $out = ['added' => 0, 'changed' => 0, 'removed' => 0];
            $seen = [];
            foreach ($rows as $r) {
                $code = self::rowCode($list->code, $r['sku'], $r['size']);
                $seen[$code] = true;
                $data = ['price_list' => $list->code, 'sku' => $r['sku'], 'size' => $r['size'] ?: null, 'price' => $r['price']];
                $name = $r['sku'].($r['size'] ? " ({$r['size']})" : '').' @ '.$list->code;
                $row = $existing[$code] ?? null;
                if (! $row) {
                    $row = ConfigEntry::create(['entity' => 'list_price', 'code' => $code, 'name' => mb_substr($name, 0, 120), 'data' => $data, 'site_ids' => $list->site_ids,
                        'is_active' => true, 'revision' => 1, 'created_by' => $by->id, 'updated_by' => $by->id]);
                    $out['added']++;
                    continue;
                }
                $moved = ! $row->is_active || (float) ($row->data['price'] ?? -1) !== (float) $r['price'] || $row->site_ids !== $list->site_ids;
                if ($moved) {
                    $before = $row->snapshot();
                    $row->update(['name' => mb_substr($name, 0, 120), 'data' => $data, 'site_ids' => $list->site_ids, 'is_active' => true, 'revision' => $row->revision + 1, 'updated_by' => $by->id]);
                    $out['changed']++;
                }
            }
            foreach ($existing as $code => $row) {
                if (! isset($seen[$code]) && $row->is_active) {
                    $row->update(['is_active' => false, 'revision' => $row->revision + 1, 'updated_by' => $by->id]);
                    $out['removed']++;
                }
            }
            Audit::record('prices.saved', 'price_list', $list->code, null, $out);

            return $out;
        });
    }

    public const ROUNDING = ['none' => 'No rounding (to 0.01)', '0.05' => 'Nearest 0.05', '0.1' => 'Nearest 0.10', '0.5' => 'Nearest 0.50', '1' => 'Nearest 1', '5' => 'Nearest 5', '10' => 'Nearest 10'];

    /**
     * Raise or lower prices on a list by a percentage or an amount, for all lines or those whose SKU contains one of the given texts (and
     * optionally one size). Without $apply it only reports old → new, so the person sees every change before it is made.
     *
     * @return array{changes: list<array{sku: string, size: string, old: float, new: float}>, unchanged: int, applied: bool}
     */
    public function bulk(User $by, ConfigEntry $list, array $in, bool $apply): array
    {
        $mode = ($in['mode'] ?? '') === 'amount' ? 'amount' : 'percent';
        $value = $in['value'] ?? null;
        $errors = [];
        if (! is_numeric($value) || (float) $value == 0.0) {
            $errors['value'] = 'Enter the change as a number (negative lowers prices).';
        } elseif ($mode === 'percent' && ((float) $value < -100 || (float) $value > 1000)) {
            $errors['value'] = 'A percentage must be between -100 and 1000.';
        } elseif ($mode === 'amount' && abs((float) $value) > 1000000) {
            $errors['value'] = 'That amount is too large.';
        }
        $round = (string) ($in['round'] ?? 'none');
        if (! isset(self::ROUNDING[$round])) {
            $errors['round'] = 'Choose a rounding.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $needles = array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', (string) ($in['skus'] ?? '')))));
        $size = mb_strtolower(trim((string) ($in['size'] ?? '')));
        $exact = array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim((string) $x)), (array) ($in['exact'] ?? []))));   // chosen rows: "sku|size"
        $step = $round === 'none' ? 0.0 : (float) $round;
        $changes = [];
        $unchanged = 0;
        $new = [];
        foreach ($this->rows($list) as $r) {
            $sku = (string) $r->data['sku'];
            $sz = (string) ($r->data['size'] ?? '');
            $old = (float) $r->data['price'];
            $hit = $exact ? in_array(mb_strtolower($sku).'|'.mb_strtolower($sz), $exact, true)
                : (! $needles || collect($needles)->contains(fn ($n) => str_contains(mb_strtolower($sku), $n))) && ($size === '' || mb_strtolower($sz) === $size);
            $price = $old;
            if ($hit) {
                $price = $mode === 'percent' ? $old * (1 + (float) $value / 100) : $old + (float) $value;
                $price = $step > 0 ? round($price / $step) * $step : $price;
                $price = round($price, 2);
                if ($price < 0) {
                    throw ValidationException::withMessages(['value' => "$sku".($sz !== '' ? " ($sz)" : '').' would go below zero.']);
                }
            }
            if ($hit && abs($price - $old) >= 0.005) {
                $changes[] = ['sku' => $sku, 'size' => $sz, 'old' => $old, 'new' => $price];
            } else {
                $unchanged++;
            }
            $new[] = $sku.', '.$sz.', '.number_format($price, 2, '.', '');
        }
        if ($apply && $changes) {
            $this->save($by, $list, implode("\n", $new));
            Audit::record('prices.bulk', 'price_list', $list->code, null, ['mode' => $mode, 'value' => (float) $value, 'round' => $round, 'skus' => $needles, 'size' => $size ?: null, 'changed' => count($changes)]);
        }

        return ['changes' => $changes, 'unchanged' => $unchanged, 'applied' => $apply && (bool) $changes];
    }

    /** Active items with no price at all on this list: the POS has no price to use for them (it never guesses one). @return list<string> item names */
    public function unpriced(ConfigEntry $list): array
    {
        $priced = collect($this->rows($list))->map(fn ($r) => mb_strtolower((string) $r->data['sku']))->unique()->flip();

        return ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get()->reject(fn ($i) => isset($priced[mb_strtolower($i->code)]))->pluck('name')->all();
    }

    /** Minute-of-week intervals a list is on for, so two lists can be tested for overlap. @return list<array{0: int, 1: int}> */
    private static function intervals(array $d): array
    {
        $days = array_values(array_filter(array_map('intval', array_filter(array_map('trim', explode(',', (string) ($d['days'] ?? ''))), 'strlen')), fn ($n) => $n >= 1 && $n <= 7)) ?: [1, 2, 3, 4, 5, 6, 7];
        $mins = fn ($t) => ((int) substr((string) $t, 0, strpos((string) $t, ':'))) * 60 + (int) substr((string) $t, strpos((string) $t, ':') + 1);
        $out = [];
        foreach ($days as $day) {
            $base = ($day - 1) * 1440;
            if (empty($d['starts_at']) || empty($d['ends_at'])) {
                $out[] = [$base, $base + 1440];
                continue;
            }
            [$a, $b] = [$mins($d['starts_at']), $mins($d['ends_at'])];
            if ($b > $a) {
                $out[] = [$base + $a, $base + $b];
            } else {   // overnight: until the end of the day, and from midnight of the next
                $out[] = [$base + $a, $base + 1440];
                $out[] = [($base + 1440) % 10080, ($base + 1440) % 10080 + $b];
            }
        }

        return $out;
    }

    /**
     * Pairs of active, non-default price lists that could both claim the same moment at the same site with the same priority, so the POS would have
     * no way to choose between them. Different priorities are fine (the higher wins). @param list<array<string, mixed>> $lists package rows
     *
     * @return list<string>
     */
    public static function conflicts(array $lists): array
    {
        $active = array_values(array_filter($lists, fn ($l) => ($l['is_active'] ?? false) && ! ($l['data']['is_default'] ?? false)));
        $out = [];
        for ($i = 0; $i < count($active); $i++) {
            for ($j = $i + 1; $j < count($active); $j++) {
                [$a, $b] = [$active[$i], $active[$j]];
                if ((int) ($a['data']['priority'] ?? 0) !== (int) ($b['data']['priority'] ?? 0)) {
                    continue;
                }
                $sa = $a['site_ids'] ?? [];
                $sb = $b['site_ids'] ?? [];
                if ($sa && $sb && ! array_intersect($sa, $sb)) {
                    continue;
                }
                $fa = $a['effective_from'] ?? null;
                $ta = $a['effective_to'] ?? null;
                $fb = $b['effective_from'] ?? null;
                $tb = $b['effective_to'] ?? null;
                if (($ta && $fb && $ta <= $fb) || ($tb && $fa && $tb <= $fa)) {
                    continue;
                }
                $hit = false;
                foreach (self::intervals($a['data'] ?? []) as [$s1, $e1]) {
                    foreach (self::intervals($b['data'] ?? []) as [$s2, $e2]) {
                        $hit = $hit || ($s1 < $e2 && $s2 < $e1);
                    }
                }
                if ($hit) {
                    $out[] = "Price lists {$a['name']} and {$b['name']} overlap at the same priority. Change one priority or its days/times so the POS knows which wins.";
                }
            }
        }

        return $out;
    }
}
