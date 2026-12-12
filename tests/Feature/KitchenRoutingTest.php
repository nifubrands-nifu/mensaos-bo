<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use Tests\TestCase;

/** One page to move items between production places. */
class KitchenRoutingTest extends TestCase
{
    private function entry(string $entity, string $code, array $data = []): ConfigEntry
    {
        return ConfigEntry::create(['entity' => $entity, 'code' => $code, 'name' => ucfirst(strtolower($code)), 'data' => $data, 'is_active' => true, 'revision' => 1]);
    }

    public function test_items_move_in_bulk_and_an_unknown_place_is_refused(): void
    {
        $o = $this->user('owner');
        $this->entry('production_place', 'KITCHEN');
        $this->entry('production_place', 'BAR');
        $a = $this->entry('item', 'ITM-A', ['production_place' => 'KITCHEN']);
        $b = $this->entry('item', 'ITM-B', ['production_place' => 'KITCHEN']);
        $this->actingAs($o)->get(route('kitchen.routing'))->assertOk()->assertSee('Kitchen routing');
        $this->actingAs($o)->post(route('kitchen.routing.save'), ['bulk_place' => 'BAR', 'pick' => ['ITM-A']])->assertRedirect();
        $this->assertSame('BAR', $a->fresh()->data['production_place']);
        $this->assertSame(2, $a->fresh()->revision);
        $this->assertSame('KITCHEN', $b->fresh()->data['production_place']);
        $this->actingAs($o)->post(route('kitchen.routing.save'), ['bulk_place' => 'NOWHERE', 'pick' => ['ITM-B']])->assertSessionHasErrors('form');
        $this->assertSame('KITCHEN', $b->fresh()->data['production_place']);
    }
}
