<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\ConfigPackage;
use App\Models\Setting;
use App\Models\User;
use App\Services\AutoPublisher;
use Database\Seeders\StarterSetupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Written but never executed in the build environment. */
class AutoPublishOwnerTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_change_goes_live_without_publishing_and_an_unchanged_one_does_not_repeat(): void
    {
        Setting::put('auto_publish', true);
        User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'a-long-password-1', 'role' => 'owner', 'all_sites' => true, 'is_active' => true]);
        ConfigEntry::create(['entity' => 'currency', 'code' => 'KES', 'name' => 'Kenyan shilling', 'data' => ['symbol' => 'KSh', 'minor_units' => 2, 'is_base' => true], 'is_active' => true]);
        $first = app(AutoPublisher::class)->run();
        $this->assertNotNull($first);
        $this->assertSame('published', $first->status);
        $this->assertSame($first->version, ConfigPackage::latestPublished()->version);
        $this->assertNull(app(AutoPublisher::class)->run(), 'nothing changed, so no new version');
        ConfigEntry::create(['entity' => 'void_reason', 'code' => 'MISTAKE', 'name' => 'Mistake', 'data' => ['allow_house' => true], 'is_active' => true]);
        $second = app(AutoPublisher::class)->run();
        $this->assertSame($first->version + 1, $second->version);
        $this->assertSame('superseded', ConfigPackage::find($first->id)->status);
    }

    public function test_switching_it_off_stops_automatic_versions(): void
    {
        Setting::put('auto_publish', false);
        ConfigEntry::create(['entity' => 'currency', 'code' => 'KES', 'name' => 'Kenyan shilling', 'data' => ['symbol' => 'KSh', 'minor_units' => 2, 'is_base' => true], 'is_active' => true]);
        $this->assertNull(app(AutoPublisher::class)->run());
        $this->assertSame(0, ConfigPackage::count());
    }

    public function test_the_owner_is_never_asked_for_a_second_approver(): void
    {
        Setting::put('require_second_approver', true);
        $owner = User::create(['name' => 'Owner', 'email' => 'o2@x.test', 'password' => 'a-long-password-1', 'role' => 'owner', 'all_sites' => true, 'is_active' => true]);
        $manager = User::create(['name' => 'Mgr', 'email' => 'm@x.test', 'password' => 'a-long-password-1', 'role' => 'manager', 'all_sites' => true, 'is_active' => true]);
        $this->assertFalse(Setting::needsSecond($owner));
        $this->assertTrue(Setting::needsSecond($manager));
    }

    public function test_the_starter_setup_creates_floor_menu_places_and_till_users(): void
    {
        $this->seed(StarterSetupSeeder::class);
        $this->assertSame(3, ConfigEntry::where('entity', 'floor_section')->count());
        $this->assertGreaterThan(30, ConfigEntry::where('entity', 'item')->count());
        $this->assertSame(3, ConfigEntry::where('entity', 'production_place')->count());
        $this->assertSame(4, User::where('pos_access', true)->count());
        $this->seed(StarterSetupSeeder::class);   // second run changes nothing
        $this->assertSame(4, User::where('pos_access', true)->count());
    }
}
