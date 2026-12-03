<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use Tests\TestCase;

/** A dish created on the till shows up in the Back Office within the till's 2-second menu check. */
class MenuSyncTest extends TestCase
{
    private function catalog(array $items): array
    {
        return ['format' => 'mentor-pos-catalog-1', 'exported_at' => now()->toIso8601String(), 'price_lists' => [], 'categories' => [['code' => 'mains', 'name' => 'Mains', 'parent' => null, 'position' => 0]], 'size_scales' => [], 'modifier_groups' => [], 'items' => $items];
    }

    private function item(string $sku, string $name): array
    {
        return ['sku' => $sku, 'name' => $name, 'categories' => ['mains'], 'position' => 0, 'course' => 'Main', 'description' => null, 'icon' => null, 'barcode' => null, 'allergens' => [], 'size_scale' => null, 'modifier_groups' => [], 'weighed' => false, 'splittable' => false, 'prices' => []];
    }

    public function test_the_tills_menu_is_added_in_the_back_office_and_never_overwrites_it(): void
    {
        $o = $this->user();
        [$site, $token] = $this->site('WL');
        $this->postJson('/api/v1/sync/menu', ['terminal' => 'T1', 'fingerprint' => 'a1', 'catalog' => $this->catalog([$this->item('pilau', 'Pilau')])], $this->bearer($token))->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('Pilau', ConfigEntry::where('entity', 'item')->where('code', 'PILAU')->value('name'));
        $this->assertTrue(ConfigEntry::where('entity', 'category')->where('code', 'MAINS')->exists());

        // the Back Office renames it; a later push from the till does not undo that
        $e = ConfigEntry::where('entity', 'item')->where('code', 'PILAU')->first();
        app(\App\Services\ConfigService::class)->save($o, 'item', $e, ['code' => 'PILAU', 'name' => 'Pilau Special'] + (array) $e->data);
        $this->postJson('/api/v1/sync/menu', ['terminal' => 'T1', 'fingerprint' => 'a2', 'catalog' => $this->catalog([$this->item('pilau', 'Pilau'), $this->item('chapati', 'Chapati')])], $this->bearer($token))->assertOk();
        $this->assertSame('Pilau Special', ConfigEntry::where('entity', 'item')->where('code', 'PILAU')->value('name'));
        $this->assertTrue(ConfigEntry::where('entity', 'item')->where('code', 'CHAPATI')->exists());

        // the same fingerprint again is answered without work
        $this->postJson('/api/v1/sync/menu', ['terminal' => 'T1', 'fingerprint' => 'a2', 'catalog' => $this->catalog([])], $this->bearer($token))->assertOk()->assertJsonPath('unchanged', true);
        $this->postJson('/api/v1/sync/menu', ['terminal' => 'T1'], $this->bearer($token))->assertStatus(422);
        $this->postJson('/api/v1/sync/menu', ['catalog' => []])->assertStatus(401);
    }
}
