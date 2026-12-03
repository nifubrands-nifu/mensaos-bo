<?php

namespace App\Services;

use App\Models\ConfigEntry;

/**
 * Gives every item and modifier group a production place, for a Back Office that was set up before the place became compulsory. It only fills gaps:
 * nothing that already has a place is changed. Places get a type from their name, items go to a place by their course (drinks to a bar-type place,
 * services, gift cards and fees to a counter place, the rest to a kitchen-type place), and a modifier group that was "cooked separately" is made at the
 * place its cooking type names, otherwise with the main item. The result is a starting point: review it, because it is a guess.
 */
class PlaceBackfill
{
    /** @return array{places: int, items: int, groups: int} */
    public function run(): array
    {
        $done = ['places' => 0, 'items' => 0, 'groups' => 0];
        $places = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->get();
        if ($places->isEmpty()) {
            foreach ([['KITCHEN', 'Kitchen', 'kitchen', true], ['BAR', 'Bar', 'bar', true], ['COUNTER', 'Counter (not prepared)', 'other', false]] as [$c, $n, $t, $k]) {
                ConfigEntry::create(['entity' => 'production_place', 'code' => $c, 'name' => $n, 'data' => ['type' => $t, 'kds_station' => $k, 'capacity' => 4], 'is_active' => true]);
                $done['places']++;
            }
            $places = ConfigEntry::where('entity', 'production_place')->where('is_active', true)->get();
        }
        foreach ($places as $p) {
            if (empty($p->data['type'])) {
                $n = mb_strtolower($p->name);
                $t = str_contains($n, 'bar') && ! str_contains($n, 'barista') ? 'bar' : (str_contains($n, 'bak') ? 'bakery' : (str_contains($n, 'barista') || str_contains($n, 'coffee') ? 'barista' : (str_contains($n, 'counter') ? 'other' : 'kitchen')));
                $p->data = array_merge($p->data ?? [], ['type' => $t]);
                $p->save();
                $done['places']++;
            }
        }
        $places = $places->fresh();
        $first = fn (string $type) => $places->first(fn ($p) => ($p->data['type'] ?? '') === $type)?->code;
        $kitchen = $first('kitchen') ?? $places->first()?->code;
        $bar = $first('bar') ?? $kitchen;
        $counter = $first('other') ?? $kitchen;

        foreach (ConfigEntry::where('entity', 'item')->where('is_active', true)->get() as $i) {
            if (! empty($i->data['production_place'])) {
                continue;
            }
            $course = (string) ($i->data['course'] ?? '');
            $to = in_array($course, ['Services', 'Gift Cards', 'Fees'], true) ? $counter : ($course === 'Beverages' ? $bar : $kitchen);
            $i->data = array_merge($i->data ?? [], ['production_place' => $to]);
            $i->save();
            $done['items']++;
        }
        foreach (ConfigEntry::where('entity', 'modifier_group')->where('is_active', true)->get() as $g) {
            if (in_array($g->data['production_mode'] ?? '', ['with_item', 'own_place'], true)) {
                continue;
            }
            $data = $g->data ?? [];
            $apart = ! empty($data['cook_separately']);
            $named = $apart ? $places->first(fn ($p) => mb_strtolower($p->name) === mb_strtolower((string) ($data['cooking_type'] ?? '')) || ($p->data['type'] ?? '') === mb_strtolower((string) ($data['cooking_type'] ?? '')))?->code : null;
            unset($data['cook_separately'], $data['cooking_type']);
            $data['production_mode'] = $apart ? 'own_place' : 'with_item';
            $apart && $data['production_place'] = $named ?? $kitchen;
            $g->data = $data;
            $g->save();
            $done['groups']++;
        }

        return $done;
    }
}
