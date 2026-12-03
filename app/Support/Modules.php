<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/** The module tree from config/modules.php, filtered for a user, with the active item marked. */
class Modules
{
    /** The menu catalog entities (menu items, categories...) belong under Stocklist; they come from the entity definitions. */
    private static function catalogItems(): array
    {
        $out = [];
        foreach (collect(config('entities'))->filter(fn ($d) => ($d['group'] ?? 'sale') === 'catalog') as $k => $d) {
            $out[] = ['label' => $d['label'], 'route' => 'config.index', 'params' => ['entity' => $k], 'perm' => 'config.view'];
        }
        foreach ([['Site menu', 'sitemenu.show'], ['Import from POS', 'catalog.import']] as [$l, $rt]) {
            $out[] = ['label' => $l, 'route' => $rt, 'perm' => 'config.view'];
        }

        return $out;
    }

    private static function active(array $item): bool
    {
        if (! $item['route'] || ! request()->route()) {
            return false;
        }
        $patterns = array_merge([$item['route']], $item['also'] ?? []);
        if (! request()->routeIs(...$patterns)) {
            return false;
        }
        foreach ($item['params'] ?? [] as $k => $v) {
            if ((string) request()->route($k) !== (string) $v) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{key: string, label: string, icon: string, summary: string, open: bool, groups: list<array{label: string, items: list<array<string, mixed>>}>}>
     *
     * @param  bool  $forMap  keep planned items (and items the user lacks permission for are still dropped)
     */
    public static function tree(?User $u, bool $forMap = false): array
    {
        $out = [];
        foreach (config('modules.modules') as $m) {
            $open = false;
            $groups = [];
            $seen = [];
            foreach ($m['groups'] as $g) {
                $items = $g['items'];
                if ($g['label'] === 'Menu catalog') {
                    $items = self::catalogItems();
                }
                $keep = [];
                foreach ($items as $it) {
                    $built = $it['route'] && Route::has($it['route']);
                    if ($u && ! $u->allows($it['perm'] ?? $m['perm'])) {
                        continue;   // the screen's own permission, else the module's
                    }
                    if (! $forMap && (! $built || ($it['nav'] ?? true) === false)) {
                        continue;
                    }
                    if (! $forMap && in_array($it['url'] ?? ($built ? route($it['route'], $it['params'] ?? []) : null), $seen, true)) {
                        continue;   // the menu lists a screen once per module; the map lists every item
                    }
                    $it['built'] = $built;
                    $it['url'] = $built ? route($it['route'], $it['params'] ?? []) : null;
                    $it['on'] = $built && self::active($it);
                    $it['url'] && $seen[] = $it['url'];
                    $open = $open || $it['on'];
                    $keep[] = $it;
                }
                if ($keep) {
                    $groups[] = ['label' => $g['label'], 'items' => $keep, 'open' => (bool) array_filter($keep, fn ($k) => $k['on'])];
                }
            }
            if (! $groups) {
                continue;
            }
            $out[] = ['key' => $m['key'], 'label' => $m['label'], 'icon' => $m['icon'], 'summary' => $m['summary'], 'open' => $open, 'groups' => $groups];
        }

        return $out;
    }
}
