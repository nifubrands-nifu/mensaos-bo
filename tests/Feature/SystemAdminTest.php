<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DefaultAdmin;
use Tests\TestCase;

/** The Back Office always has a System Admin, it reaches every till through the staff download, and it cannot be switched off. */
class SystemAdminTest extends TestCase
{
    public function test_a_staff_download_always_carries_the_system_admin_even_if_it_was_removed(): void
    {
        [$site, $token] = $this->site();
        $this->assertNull(User::whereRaw("lower(username) = 'admin'")->first());
        $feed = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('staff'));
        $a = $feed->firstWhere('username', 'Admin');
        $this->assertSame('System Admin', $a['name']);
        $this->assertTrue($a['is_active']);
        $this->assertNotEmpty($a['password_hash']);

        User::whereRaw("lower(username) = 'admin'")->update(['is_active' => false, 'pos_access' => false, 'role' => 'viewer', 'all_sites' => false]);
        $feed = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('staff'));
        $this->assertTrue($feed->firstWhere('username', 'Admin')['is_active']);      // repaired, not left switched off
    }

    public function test_the_system_admin_cannot_be_deactivated_or_demoted_from_the_users_screen(): void
    {
        $o = $this->user();
        $a = DefaultAdmin::ensure();
        $this->actingAs($o)->put("/users/{$a->id}", ['name' => 'Admin', 'email' => $a->email, 'role' => 'viewer', 'is_active' => 1, 'all_sites' => 1])->assertSessionHasErrors('role');
        $this->actingAs($o)->put("/users/{$a->id}", ['name' => 'Admin', 'email' => $a->email, 'role' => 'owner'])->assertSessionHasErrors('role');   // is_active and all_sites unticked
        $this->assertTrue($a->fresh()->is_active);
        $this->assertSame('owner', $a->fresh()->role);
    }
}
