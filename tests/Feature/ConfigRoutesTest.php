<?php

namespace Tests\Feature;

use Tests\TestCase;

class ConfigRoutesTest extends TestCase
{
    /** Every visible Sale Manager entity must open; "Floor & table numbering" once returned 404. */
    public function test_every_visible_entity_has_a_page(): void
    {
        $u = $this->user('owner');
        foreach (collect(config('entities'))->reject(fn ($d) => $d['hidden'] ?? false)->keys() as $k) {
            $this->actingAs($u)->get(route('config.index', $k))->assertOk();
        }
    }

    public function test_floor_section_can_be_created(): void
    {
        $this->actingAs($this->user('owner'))->get(route('config.create', 'floor_section'))->assertOk();
    }

    public function test_phone_apps_page_lists_the_four_apps(): void
    {
        $this->actingAs($this->user('owner'))->get(route('apps'))->assertOk()->assertSee('/app/staff/')->assertSee('/app/stock/')->assertSee('/app/owner/')->assertSee('/app/member/');
    }
}
