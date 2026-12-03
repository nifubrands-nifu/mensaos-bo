<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\ConfigService;
use App\Services\PackageService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 11i: size scales and modifier groups are made in the Back Office and chosen from dropdowns on items. */
class ScalesGroupsTest extends TestCase
{
    public function test_scales_and_groups_get_auto_codes_and_items_pick_them(): void
    {
        $o = $this->user('owner');
        $s = $this->entry($o, 'size_scale', ['name' => 'Pizza sizes', 'sizes' => "Small\nMedium*\nLarge"]);
        $g = $this->entry($o, 'modifier_group', ['name' => 'Extras', 'production_mode' => 'with_item', 'max_select' => 2, 'options' => "Cheese | 1.5\nBacon | 2 | default"]);
        $this->assertSame('SCL-0001', $s->code);
        $this->assertSame('MOD-0001', $g->code);
        $i = $this->entry($o, 'item', ['name' => 'Margherita', 'size_scale' => 'scl-0001', 'modifier_groups' => ['mod-0001']]);
        $this->assertSame('SCL-0001', $i->data['size_scale']);
        $this->assertSame(['MOD-0001'], $i->data['modifier_groups']);
    }

    public function test_bad_input_is_rejected(): void
    {
        $o = $this->user('owner');
        $bad = [
            ['size_scale', ['name' => 'X', 'sizes' => "A*\nB*"]],
            ['size_scale', ['name' => 'X', 'sizes' => '']],
            ['modifier_group', ['name' => 'X', 'options' => 'Cheese | lots']],
            ['modifier_group', ['name' => 'X', 'min_select' => 3, 'options' => 'A']],
            ['item', ['name' => 'Y', 'size_scale' => 'NOPE']],
        ];
        foreach ($bad as [$entity, $in]) {
            try {
                $this->entry($o, $entity, $in);
                $this->fail("$entity should have been refused");
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_a_scale_in_use_cannot_be_retired_and_a_stale_reference_blocks_packaging(): void
    {
        $o = $this->user('owner');
        $s = $this->entry($o, 'size_scale', ['name' => 'Sizes', 'sizes' => "S\nL"]);
        $this->entry($o, 'item', ['name' => 'Tea', 'size_scale' => $s->code]);
        try {
            app(ConfigService::class)->toggle($o, $s);
            $this->fail('in use');
        } catch (ApiError $e) {
            $this->assertSame('IN_USE', $e->errorCode);
        }
        ConfigEntry::where('id', $s->id)->update(['is_active' => false]);   // behind the editor's back
        $this->expectException(ApiError::class);
        app(PackageService::class)->build($o);
    }

    public function test_the_published_package_carries_scales_and_groups(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'size_scale', ['name' => 'Sizes', 'sizes' => "S\nL*"]);
        $this->entry($o, 'modifier_group', ['name' => 'Sauce', 'production_mode' => 'with_item', 'options' => 'Mayo']);
        $pkg = $this->publish();
        $this->assertCount(1, $pkg->payload['entities']['size_scale']);
        $this->assertCount(1, $pkg->payload['entities']['modifier_group']);
    }
}
