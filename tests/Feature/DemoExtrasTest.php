<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\Setting;
use Database\Seeders\DemoDataSeeder;
use Tests\TestCase;

class DemoExtrasTest extends TestCase
{
    public function test_the_extras_top_up_an_install_that_was_seeded_before_and_run_only_once(): void
    {
        $this->user('owner');
        $this->site('WL');
        $this->site('KR');
        Setting::put('demo_data_seeded', now()->toDateTimeString());
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(3, ConfigEntry::where('entity', 'delivery_zone')->count());
        $this->assertSame(7, ConfigEntry::where('entity', 'delivery_reason')->count());
        $this->assertSame(5, ConfigEntry::where('entity', 'shelf_item')->count());
        $this->assertSame(1, ConfigEntry::where('entity', 'shelf_setting')->count());
        $this->assertDatabaseHas('designations', ['code' => 'kitchen_supervisor']);
        $this->assertDatabaseHas('designations', ['code' => 'shift_manager']);
        $this->assertSame(2, \App\Models\AccessReview::count());

        $this->seed(DemoDataSeeder::class);
        $this->assertSame(3, ConfigEntry::where('entity', 'delivery_zone')->count());
        $this->assertSame(2, \App\Models\AccessReview::count());
    }
}
