<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use App\Services\DefaultAdmin;
use App\Services\PosPin;
use Tests\TestCase;

class SetupAdminSyncTest extends TestCase
{
    public function test_default_admin_is_created_once_and_never_reset(): void
    {
        DefaultAdmin::ensure();
        $a = User::where('username', 'Admin')->firstOrFail();
        $this->assertTrue($a->bo_access && $a->pos_access && $a->pos_login);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Mentoruser@47', $a->password));
        $a->forceFill(['password' => 'changed-Password-1', 'pos_access' => false])->save();
        DefaultAdmin::ensure();
        $a->refresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('changed-Password-1', $a->password));
        $this->assertTrue($a->pos_access);
        $this->assertSame(1, User::where('username', 'Admin')->count());
    }

    public function test_admin_signs_in_to_back_office_with_username(): void
    {
        DefaultAdmin::ensure();
        $this->post('/login', ['email' => 'Admin', 'password' => 'Mentoruser@47'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_pos_only_user_cannot_use_back_office(): void
    {
        $u = $this->user('owner', ['bo_access' => false, 'pos_access' => true]);
        $this->post('/login', ['email' => $u->email, 'password' => 'correct-horse-battery']);
        $this->assertGuest();
    }

    public function test_connect_with_admin_creates_main_site_and_returns_token(): void
    {
        DefaultAdmin::ensure();
        $res = $this->postJson('/api/v1/connect', ['username' => 'Admin', 'password' => 'Mentoruser@47', 'terminal' => 'POS-1'])->assertOk()->assertJsonPath('site.code', 'MAIN');
        $this->assertStringStartsWith('bo_', $res->json('token'));
        $this->assertDatabaseHas('terminals', ['code' => 'POS-1']);
        $this->withToken($res->json('token'))->getJson('/api/v1/sync/config?have=0')->assertOk();
        $this->postJson('/api/v1/connect', ['username' => 'Admin', 'password' => 'nope'])->assertStatus(401)->assertJsonPath('code', 'BAD_LOGIN');
    }

    public function test_feed_carries_admin_credentials_and_pin_users(): void
    {
        DefaultAdmin::ensure();
        [$site, $token] = $this->site();
        $pin = PosPin::make('4829');
        $this->user('owner', ['name' => 'Till Only', 'bo_access' => false, 'pos_access' => true] + $pin);
        $staff = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('staff'));
        $admin = $staff->firstWhere('username', 'Admin');
        $this->assertNotNull($admin);
        $this->assertNotEmpty($admin['password_hash']);
        $this->assertTrue($admin['attendance_exempt']);
        $till = $staff->firstWhere('name', 'Till Only');
        $this->assertSame($pin['pos_pin_hash'], $till['pin_hash']);
        $this->assertNull($till['username']);
    }

    public function test_force_sync_flag_rides_the_heartbeat_once(): void
    {
        [$site, $token] = $this->site();
        $owner = $this->user();
        $this->actingAs($owner)->post(route('sync.force', $site))->assertRedirect();
        $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'POS-1', 'last_pull_at' => now()->toIso8601String(), 'last_error' => 'timeout'])->assertOk()->assertJsonPath('force_sync', true);
        $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'POS-1'])->assertJsonPath('force_sync', false);
        $this->assertDatabaseHas('terminals', ['code' => 'POS-1', 'last_error' => 'timeout']);
    }

    public function test_sync_status_page_lists_terminals(): void
    {
        [$site, $token] = $this->site();
        $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'FRONT-9'])->assertOk();
        $this->actingAs($this->user())->get(route('sync.index'))->assertOk()->assertSee('FRONT-9')->assertSee('Force sync');
    }

    public function test_heartbeat_tells_the_till_the_licence_state_without_the_token(): void
    {
        [$site, $token] = $this->site();
        $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'POS-1'])->assertOk()->assertJsonPath('license.state', 'not_required')->assertJsonMissingPath('license.token');
        config(['backoffice.license.required' => true]);
        \App\Models\Setting::put('license_first_seen', now()->subDays(20)->toIso8601String());
        $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'POS-1'])->assertOk()->assertJsonPath('license.state', 'missing');
    }
}
