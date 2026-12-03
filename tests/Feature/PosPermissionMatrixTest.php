<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PosRoleTemplate;
use App\Models\User;
use App\Services\DefaultAdmin;
use App\Services\PosPermissions;
use Tests\TestCase;

/** Till permissions: Owner holds everything, roles can forbid, people carry their own settings, inserting one role onto another is previewed. */
class PosPermissionMatrixTest extends TestCase
{
    private function role(string $code, array $allow, array $deny = []): PosRoleTemplate
    {
        return PosRoleTemplate::create(['code' => $code, 'name' => ucfirst($code), 'pos_role' => 'server', 'permissions' => $allow, 'denied' => $deny, 'is_active' => true]);
    }

    public function test_the_catalogue_covers_every_till_permission_and_the_owner_role_holds_all_of_it(): void
    {
        $this->assertContains('FLOOR_LAYOUT', PosPermissions::allCodes());
        $this->assertContains('ORDER_SPLIT', PosPermissions::allCodes());
        $t = PosPermissions::ensureOwner();
        $this->assertTrue($t->is_system);
        $this->assertSame(count(PosPermissions::allCodes()), count(PosPermissions::roleGrants($t)));
        $t->forceFill(['permissions' => ['F_CHO']])->save();      // tampered
        $this->assertSame(count(PosPermissions::allCodes()), count(PosPermissions::roleGrants(PosPermissions::ensureOwner()->fresh())));
    }

    public function test_the_owner_role_cannot_be_edited(): void
    {
        $u = $this->user();
        $o = PosPermissions::ensureOwner();
        $this->actingAs($u)->postJson('/administration/access/till/cell', ['role' => $o->id, 'code' => 'F_CHO', 'status' => 'deny'])->assertStatus(422);
        $this->assertContains('F_CHO', PosPermissions::roleGrants($o->fresh()));
    }

    public function test_a_role_cell_cycles_and_forbidden_is_kept_apart_from_default(): void
    {
        $u = $this->user();
        $r = $this->role('waiter', ['F_CHO']);
        $this->actingAs($u)->postJson('/administration/access/till/cell', ['role' => $r->id, 'code' => 'F_ID', 'status' => 'allow'])->assertOk()->assertJson(['status' => 'allow']);
        $this->actingAs($u)->postJson('/administration/access/till/cell', ['role' => $r->id, 'code' => 'F_CHO', 'status' => 'deny'])->assertOk();
        $r->refresh();
        $this->assertSame(['F_ID'], $r->permissions);
        $this->assertSame(['F_CHO'], $r->denied);
        $this->actingAs($u)->postJson('/administration/access/till/cell', ['role' => $r->id, 'code' => 'F_CHO', 'status' => 'default'])->assertOk();
        $this->assertSame([], $r->fresh()->denied);
        $this->actingAs($u)->postJson('/administration/access/till/cell', ['role' => $r->id, 'code' => 'NOPE', 'status' => 'allow'])->assertStatus(422);
    }

    public function test_only_approvers_change_permissions(): void
    {
        $viewer = $this->user('viewer');
        $r = $this->role('waiter', []);
        $this->actingAs($viewer)->postJson('/administration/access/till/cell', ['role' => $r->id, 'code' => 'F_ID', 'status' => 'allow'])->assertStatus(403);
    }

    public function test_insert_previews_conflicts_and_applies_the_choice(): void
    {
        $u = $this->user();
        $from = $this->role('src', ['F_CHO', 'F_ID', 'REFUND']);
        $to = $this->role('dst', ['F_CGC'], ['F_CHO']);
        $p = PosPermissions::previewInsert($from, $to);
        $conf = collect($p['changes'])->where('conflict', true)->pluck('code')->all();
        $this->assertSame(['F_CHO'], $conf);
        $this->actingAs($u)->get("/administration/access/till/insert?from={$from->id}&to={$to->id}")->assertOk()->assertSee('F_CHO');
        $this->actingAs($u)->post('/administration/access/till/insert', ['from' => $from->id, 'to' => $to->id, 'resolve' => ['F_CHO' => 'keep']])->assertRedirect(route('hr.perms'));
        $to->refresh();
        $this->assertEqualsCanonicalizing(['F_CGC', 'F_ID', 'REFUND'], $to->permissions);
        $this->assertSame(['F_CHO'], $to->denied);                 // kept
        $this->actingAs($u)->post('/administration/access/till/insert', ['from' => $from->id, 'to' => $to->id, 'resolve' => ['F_CHO' => 'take']]);
        $to->refresh();
        $this->assertContains('F_CHO', $to->permissions);
        $this->assertSame([], $to->denied);
    }

    public function test_personal_settings_win_over_the_role_and_reach_the_till(): void
    {
        [$site, $token] = $this->site();
        $u = $this->user();
        $r = $this->role('waiter', ['F_CHO', 'F_ID']);
        $cook = User::create(['name' => 'Cook', 'email' => 'cook@x.test', 'password' => 'correct-horse-battery', 'role' => 'viewer', 'all_sites' => true, 'is_active' => true, 'bo_access' => false, 'pos_access' => true,
            'pos_pin_hash' => bcrypt('1234'), 'pos_pin_lookup' => 'x1', 'pos_role_template_id' => $r->id]);
        $this->actingAs($u)->postJson("/administration/access/till/person/user/{$cook->id}", ['code' => 'F_ID', 'status' => 'deny'])->assertOk();
        $this->actingAs($u)->postJson("/administration/access/till/person/user/{$cook->id}", ['code' => 'REFUND', 'status' => 'allow'])->assertOk();
        $feed = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('staff'))->firstWhere('code', 'USR-'.$cook->id);
        $this->assertEqualsCanonicalizing(['F_CHO', 'REFUND'], $feed['permissions']);
        $this->actingAs($u)->postJson("/administration/access/till/person/user/{$cook->id}", ['code' => 'F_ID', 'status' => 'default'])->assertOk();
        $this->actingAs($u)->get("/administration/access/till/person/user/{$cook->id}")->assertOk();
        $this->actingAs($u)->post("/administration/access/till/person/user/{$cook->id}/clear")->assertSessionHas('ok');
        $feed = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->json('staff'))->firstWhere('code', 'USR-'.$cook->id);
        $this->assertEqualsCanonicalizing(['F_CHO', 'F_ID'], $feed['permissions']);
    }

    public function test_an_owner_and_the_system_admin_hold_every_permission_whatever_their_template(): void
    {
        [$site, $token] = $this->site();
        $r = $this->role('narrow', ['F_CHO']);
        $owner = User::create(['name' => 'Boss', 'email' => 'boss@x.test', 'password' => 'correct-horse-battery', 'role' => 'owner', 'all_sites' => true, 'is_active' => true, 'bo_access' => true, 'pos_access' => true,
            'pos_pin_hash' => bcrypt('4321'), 'pos_pin_lookup' => 'x2', 'pos_role_template_id' => $r->id]);
        $feed = collect($this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('staff'));
        $all = count(PosPermissions::allCodes());
        $this->assertCount($all, $feed->firstWhere('code', 'USR-'.$owner->id)['permissions']);
        $this->assertCount($all, $feed->firstWhere('username', 'Admin')['permissions']);
        $this->actingAs($this->user())->postJson("/administration/access/till/person/user/{$owner->id}", ['code' => 'F_CHO', 'status' => 'deny'])->assertStatus(422);
        $this->assertTrue(DefaultAdmin::isSystem(User::where('username', 'Admin')->first()));
    }

    public function test_the_staff_download_carries_the_catalogue_for_the_tills(): void
    {
        [$site, $token] = $this->site();
        $cat = $this->withToken($token)->getJson('/api/v1/sync/staff')->assertOk()->json('permission_catalog');
        $this->assertArrayHasKey('FLOOR_LAYOUT', $cat);
    }

    public function test_the_permission_screens_open_and_the_sidebar_overview_is_a_section(): void
    {
        $u = $this->user();
        $this->actingAs($u)->get('/administration/access/till')->assertOk()->assertSee('Owner')->assertSee('Till permissions');
        $this->actingAs($u)->get('/administration/access/till/people')->assertOk();
        $html = $this->actingAs($u)->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<details class="sec"[^>]*><summary><span class="ic">◧<\/span>Overview<\/summary>/u', $html);
    }
}
