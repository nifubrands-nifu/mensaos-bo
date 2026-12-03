<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Models\VenueTable;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the Back Office floor plan identical to the restaurant's POS floor plan.
 *
 * Every POS section becomes a dining area (venue) and every POS table a table of it, with the same name, seats, shape and place on the
 * plan. Until a till has sent its real layout, the areas are built from "Floor & table numbering" with the same default grid the POS
 * uses; the first layout a till sends replaces those positions. Areas mirrored this way are not edited here: the POS owns the layout.
 */
final class FloorMirror
{
    /** Where the POS puts table n when nobody has moved it (must match ConfigApplier::floor). */
    public static function grid(int $n): array
    {
        return [10 + ($n % 6) * 16, min(95, 15 + intdiv($n, 6) * 18)];
    }

    private static function shape(?string $s): string
    {
        return in_array($s, ['circle', 'round'], true) ? 'round' : 'square';
    }

    /** Builds or completes the areas of a site from the floor sections of the configuration. Never touches an area a till has laid out. */
    public static function ensure(Site $site): void
    {
        $sections = ConfigEntry::where('entity', 'floor_section')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn ($s) => empty($s->site_ids) || in_array($site->id, array_map('intval', $s->site_ids), true));
        foreach ($sections as $s) {
            $d = $s->data ?? [];
            $labels = FloorLabels::make($d);
            if (! $labels) {
                continue;
            }
            $venue = self::venue($site, (string) $s->code, (string) $s->name, 'config', count($labels) * max(1, (int) ($d['seats'] ?? 2)));
            if ($venue->layout_source === 'pos') {
                continue;
            }
            $have = VenueTable::where('venue_id', $venue->id)->pluck('label')->map(fn ($l) => mb_strtolower($l))->all();
            $n = count($have);
            foreach ($labels as $label) {
                if (in_array(mb_strtolower($label), $have, true)) {
                    continue;
                }
                [$x, $y] = self::grid($n++);
                VenueTable::create(['venue_id' => $venue->id, 'label' => $label, 'seats' => max(1, (int) ($d['seats'] ?? 2)), 'shape' => self::shape($d['shape'] ?? null), 'x' => $x, 'y' => $y]);
            }
            VenueTable::where('venue_id', $venue->id)->whereIn('label', $labels)->update(['seats' => max(1, (int) ($d['seats'] ?? 2)), 'shape' => self::shape($d['shape'] ?? null)]);
        }
    }

    /** Takes the layout a till sends: [{code, name, tables: [{label, shape, x, y, seats}]}]. @return int tables now on the plan */
    public static function fromPos(Site $site, array $sections): int
    {
        $total = 0;
        DB::transaction(function () use ($site, $sections, &$total) {
            foreach (array_slice($sections, 0, 50) as $s) {
                $name = mb_substr(trim((string) ($s['name'] ?? '')), 0, 80);
                $tables = array_slice((array) ($s['tables'] ?? []), 0, 400);
                if ($name === '' || ! $tables) {
                    continue;
                }
                $seats = array_sum(array_map(fn ($t) => max(1, (int) ($t['seats'] ?? 2)), $tables));
                $venue = self::venue($site, mb_substr((string) ($s['code'] ?? ''), 0, 40), $name, 'pos', $seats);
                $keep = [];
                foreach ($tables as $t) {
                    $label = mb_substr(trim((string) ($t['label'] ?? '')), 0, 30);
                    if ($label === '') {
                        continue;
                    }
                    $keep[] = $label;
                    $row = ['seats' => max(1, min(60, (int) ($t['seats'] ?? 2))), 'shape' => self::shape($t['shape'] ?? null),
                        'x' => max(0, min(100, round((float) ($t['x'] ?? 50), 2))), 'y' => max(0, min(100, round((float) ($t['y'] ?? 50), 2))), 'is_active' => true];
                    VenueTable::updateOrCreate(['venue_id' => $venue->id, 'label' => $label], $row);
                    $total++;
                }
                foreach (VenueTable::where('venue_id', $venue->id)->whereNotIn('label', $keep)->get() as $gone) {
                    $held = Reservation::where('table_id', $gone->id)->exists() || DB::table('reservation_tables')->where('venue_table_id', $gone->id)->exists();
                    $held ? $gone->update(['is_active' => false]) : $gone->delete();
                }
            }
        });

        return $total;
    }

    /** The area for a section: found by its code, else created. A hand-made area with the same name is left alone and the mirrored one gets a distinct name. */
    private static function venue(Site $site, string $code, string $name, string $source, int $seats): Venue
    {
        $v = $code !== '' ? Venue::where('site_id', $site->id)->where('pos_section_code', $code)->first() : null;
        $v ??= Venue::where('site_id', $site->id)->whereNull('pos_section_code')->whereNotNull('layout_source')->where('name', $name)->first();
        $upgrade = $v && $source === 'pos' && $v->layout_source !== 'pos';
        if ($v) {
            $upgrade && $v->update(['layout_source' => 'pos', 'seated_capacity' => max(1, min(5000, $seats))]);
            $v->pos_section_code === null && $code !== '' && $v->update(['pos_section_code' => $code]);

            return $v->refresh();
        }
        $take = Venue::where('site_id', $site->id)->where('name', $name)->exists() ? mb_substr($name, 0, 68).' (floor plan)' : $name;

        return Venue::create(['site_id' => $site->id, 'name' => $take, 'kind' => 'dining', 'seated_capacity' => max(1, min(5000, $seats)), 'is_active' => true,
            'online_bookable' => true, 'layout_source' => $source, 'pos_section_code' => $code !== '' ? $code : null]);
    }

    public static function locked(?Venue $v): bool
    {
        return (bool) ($v && $v->layout_source);
    }
}
