<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Written but never executed in the build environment. */
class ProductionPlaceEntityTest extends TestCase
{
    public function test_production_places_exist_and_items_can_point_at_one(): void
    {
        $this->assertArrayHasKey('production_place', config('entities'));
        $this->assertSame('production_place', config('entities.item.fields.production_place.options_from'));
        $this->assertArrayHasKey('kds_station', config('entities.production_place.fields'));
    }

    public function test_an_item_cannot_be_packaged_with_a_missing_production_place(): void
    {
        $problems = app(\App\Services\PackageService::class)->problems([
            'production_place' => [['code' => 'PP-0001', 'name' => 'Bar', 'is_active' => true, 'data' => []]],
            'item' => [['code' => 'ITM-1', 'name' => 'Latte', 'is_active' => true, 'data' => ['production_place' => 'PP-0099']]],
        ]);
        $this->assertTrue(collect($problems)->contains(fn ($p) => str_contains($p, 'PP-0099')));
    }

    public function test_every_item_and_modifier_group_must_name_a_place(): void
    {
        $problems = app(\App\Services\PackageService::class)->problems([
            'production_place' => [['code' => 'BAR', 'name' => 'Bar', 'is_active' => true, 'data' => ['type' => 'bar']]],
            'modifier_group' => [
                ['code' => 'G1', 'name' => 'Extras', 'is_active' => true, 'data' => ['options' => 'Cheese']],
                ['code' => 'G2', 'name' => 'Sauce', 'is_active' => true, 'data' => ['options' => 'Mayo', 'production_mode' => 'own_place']],
                ['code' => 'G3', 'name' => 'Shot', 'is_active' => true, 'data' => ['options' => 'Single', 'production_mode' => 'own_place', 'production_place' => 'BAR']],
                ['code' => 'G4', 'name' => 'Plain', 'is_active' => true, 'data' => ['options' => 'A', 'production_mode' => 'with_item']],
            ],
            'item' => [['code' => 'ITM-1', 'name' => 'Latte', 'is_active' => true, 'data' => []]],
        ]);
        $text = implode(' | ', $problems);
        $this->assertStringContainsString('Item Latte has no production place', $text);
        $this->assertStringContainsString('Modifier group Extras does not say', $text);
        $this->assertStringContainsString('Modifier group Sauce is made at a production place that is missing', $text);
        $this->assertStringNotContainsString('Shot', $text);
        $this->assertStringNotContainsString('Plain', $text);
    }

    public function test_backfill_fills_only_the_gaps(): void
    {
        \App\Models\ConfigEntry::create(['entity' => 'item', 'code' => 'ITM-1', 'name' => 'Beer', 'data' => ['course' => 'Beverages'], 'is_active' => true]);
        \App\Models\ConfigEntry::create(['entity' => 'item', 'code' => 'ITM-2', 'name' => 'Stew', 'data' => ['course' => 'Main'], 'is_active' => true]);
        \App\Models\ConfigEntry::create(['entity' => 'item', 'code' => 'ITM-3', 'name' => 'Kept', 'data' => ['production_place' => 'KITCHEN'], 'is_active' => true]);
        \App\Models\ConfigEntry::create(['entity' => 'modifier_group', 'code' => 'G1', 'name' => 'Extras', 'data' => ['options' => 'Cheese', 'cook_separately' => true, 'cooking_type' => 'Bar'], 'is_active' => true]);
        $r = app(\App\Services\PlaceBackfill::class)->run();
        $this->assertSame(2, $r['items']);
        $this->assertSame('BAR', \App\Models\ConfigEntry::where('code', 'ITM-1')->first()->data['production_place']);
        $this->assertSame('KITCHEN', \App\Models\ConfigEntry::where('code', 'ITM-2')->first()->data['production_place']);
        $g = \App\Models\ConfigEntry::where('code', 'G1')->first()->data;
        $this->assertSame(['own_place', 'BAR'], [$g['production_mode'], $g['production_place']]);
        $this->assertArrayNotHasKey('cook_separately', $g);
    }
}
