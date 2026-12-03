<?php

namespace App\Support;

/**
 * Flattens a group tree plus the records that sit in the groups into display rows in tree order, for the collapsible tree tables.
 * Group rows carry the number of records beneath them (the whole branch) and the sums of any numeric fields asked for.
 */
final class TreeRows
{
    public const MAX_DEPTH = 12;

    /**
     * @param  iterable<object>  $groups  each with ->id and ->parent_id (null for top level), already in the order to show
     * @param  array<int|string, list<array<string, mixed>>>  $leaves  records by group id; key 0 holds records with no (or an unknown) group
     * @param  list<string>  $sum  numeric keys of the records to add up along each branch
     * @return list<array{kind: string, key: string, parent: ?string, depth: int, group: ?object, row: ?array, count: int, sum: array<string, float>}>
     */
    public static function build(iterable $groups, array $leaves, array $sum = [], string $noGroupLabel = 'No group'): array
    {
        $byParent = [];
        $known = [];
        foreach ($groups as $g) {
            $known[$g->id] = true;
        }
        foreach ($groups as $g) {
            $p = $g->parent_id && isset($known[$g->parent_id]) && (int) $g->parent_id !== (int) $g->id ? (int) $g->parent_id : 0;
            $byParent[$p][] = $g;
        }
        // records whose group is not in the list are treated as having none
        foreach (array_keys($leaves) as $gid) {
            if ((int) $gid !== 0 && ! isset($known[$gid])) {
                $leaves[0] = array_merge($leaves[0] ?? [], $leaves[$gid]);
                unset($leaves[$gid]);
            }
        }
        $totals = [];
        $rollup = function ($g, int $depth) use (&$rollup, &$totals, $byParent, $leaves, $sum): array {
            $c = count($leaves[$g->id] ?? []);
            $s = array_fill_keys($sum, 0.0);
            foreach ($leaves[$g->id] ?? [] as $l) {
                foreach ($sum as $k) {
                    $s[$k] += (float) ($l[$k] ?? 0);
                }
            }
            if ($depth < self::MAX_DEPTH) {
                foreach ($byParent[$g->id] ?? [] as $child) {
                    [$cc, $cs] = $rollup($child, $depth + 1);
                    $c += $cc;
                    foreach ($sum as $k) {
                        $s[$k] += $cs[$k];
                    }
                }
            }
            $totals[$g->id] = [$c, $s];

            return [$c, $s];
        };
        $out = [];
        $walk = function (int|string $parent, int $depth, ?string $parentKey) use (&$walk, &$out, $byParent, $leaves, &$totals, $rollup) {
            foreach ($byParent[$parent] ?? [] as $g) {
                $totals[$g->id] ?? $rollup($g, $depth);
                [$c, $s] = $totals[$g->id];
                $key = 'g'.$g->id;
                $out[] = ['kind' => 'group', 'key' => $key, 'parent' => $parentKey, 'depth' => $depth, 'group' => $g, 'row' => null, 'count' => $c, 'sum' => $s];
                foreach ($leaves[$g->id] ?? [] as $n => $l) {
                    $out[] = ['kind' => 'leaf', 'key' => $key.'-'.$n, 'parent' => $key, 'depth' => $depth + 1, 'group' => null, 'row' => $l, 'count' => 0, 'sum' => []];
                }
                $depth < self::MAX_DEPTH && (int) $g->id !== 0 && $walk((int) $g->id, $depth + 1, $key);
            }
        };
        $walk(0, 0, null);
        if (! empty($leaves[0])) {
            $s = array_fill_keys($sum, 0.0);
            foreach ($leaves[0] as $l) {
                foreach ($sum as $k) {
                    $s[$k] += (float) ($l[$k] ?? 0);
                }
            }
            $pseudo = (object) ['id' => 0, 'parent_id' => null, 'name' => $noGroupLabel, 'code' => ''];
            $out[] = ['kind' => 'group', 'key' => 'g0', 'parent' => null, 'depth' => 0, 'group' => $pseudo, 'row' => null, 'count' => count($leaves[0]), 'sum' => $s];
            foreach ($leaves[0] as $n => $l) {
                $out[] = ['kind' => 'leaf', 'key' => 'g0-'.$n, 'parent' => 'g0', 'depth' => 1, 'group' => null, 'row' => $l, 'count' => 0, 'sum' => []];
            }
        }

        return $out;
    }
}
