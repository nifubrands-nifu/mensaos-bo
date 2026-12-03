<?php

namespace Tests\Feature;

use App\Models\AccessReview;
use App\Models\AuditEntry;
use App\Models\Designation;
use App\Models\User;
use App\Models\UserDesignation;
use App\Models\UserPermission;
use App\Services\Access\AccessAdmin;
use App\Services\Access\AccessEngine;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** The access system: designations, personal exceptions, evaluation order, protections, copy/compare, reviews, policies, audit. */
class AccessControlTest extends TestCase
{
    private function desig(string $code, array $allow = [], array $deny = []): Designation
    {
        $d = Designation::create(['code' => $code, 'name' => ucfirst($code), 'is_active' => true, 'version' => 1]);
        foreach ($allow as $p) {
            $d->grants()->create(['permission' => $p, 'effect' => 'allow']);
        }
        foreach ($deny as $p) {
            $d->grants()->create(['permission' => $p, 'effect' => 'deny']);
        }

        return $d;
    }

    private function fails(callable $f, string $field): void
    {
        try {
            $f();
            $this->fail("Expected a validation error on {$field}");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_built_in_roles_are_seeded_and_behave_exactly_as_before(): void
    {
        foreach (array_keys(config('backoffice.roles')) as $code) {
            $this->assertNotNull(Designation::where('code', $code)->first(), "designation $code");
        }
        $m = $this->user('manager');
        $expected = config('backoffice.roles.manager');
        foreach ($expected as $p) {
            $this->assertTrue($m->allows($p), $p);
        }
        $this->assertFalse($m->allows('users.manage') && ! in_array('users.manage', $expected, true));
        $this->assertEqualsCanonicalizing($expected, $m->permissions());
        $o = $this->user('owner');
        $this->assertTrue($o->allows('anything.at.all'));
        $this->assertTrue($o->isOwner());
        $this->assertNull($o->siteIds());
        $this->assertFalse($this->user('staff')->allows('sites.view'));
    }

    public function test_a_custom_designation_can_be_a_main_role(): void
    {
        $d = $this->desig('head_chef', ['stock.requisition', 'purchasing.view']);
        $u = $this->user('head_chef');
        $this->assertTrue($u->allows('stock.requisition'));
        $this->assertFalse($u->allows('finance.view'));
        $d->update(['is_active' => false]);
        AccessEngine::flush();
        $this->assertFalse($u->fresh()->allows('stock.requisition'), 'a switched-off designation gives nothing');
    }

    public function test_deny_beats_allow_and_personal_overrides_beat_designations(): void
    {
        $this->desig('a', ['sales.view', 'sales.export']);
        $this->desig('b', [], ['sales.export']);
        $admin = $this->user('owner');
        $u = $this->user('a');
        $this->assertTrue($u->allows('sales.export'));
        UserDesignation::create(['user_id' => $u->id, 'designation_id' => Designation::where('code', 'b')->value('id')]);
        AccessEngine::flush();
        $this->assertFalse($u->allows('sales.export'), 'a Deny in any held designation wins');
        $this->assertSame('designation-deny', AccessEngine::evaluate($u, 'sales.export')['source']);
        AccessAdmin::setOverride($admin, $u, 'sales.export', 'allow', 'Needs it for audit', now()->addDays(5)->toDateString());
        $this->assertTrue($u->allows('sales.export'), 'a personal Allow beats a designation Deny');
        AccessAdmin::setOverride($admin, $u, 'sales.view', 'deny', 'Under investigation');
        $this->assertFalse($u->allows('sales.view'), 'a personal Deny beats a designation Allow');
        AccessAdmin::setOverride($admin, $u, 'sales.view', 'inherit', 'Cleared');
        $this->assertTrue($u->allows('sales.view'));
    }

    public function test_personal_allow_expires_and_has_a_ceiling(): void
    {
        $admin = $this->user('owner');
        $u = $this->user('viewer');
        $this->fails(fn () => AccessAdmin::setOverride($admin, $u, 'sales.export', 'allow', 'because'), 'expires_at');
        $this->fails(fn () => AccessAdmin::setOverride($admin, $u, 'sales.export', 'allow', 'because', now()->addDays(200)->toDateString()), 'expires_at');
        $this->fails(fn () => AccessAdmin::setOverride($admin, $u, 'sales.export', 'allow', '', now()->addDays(2)->toDateString()), 'reason');
        AccessAdmin::setOverride($admin, $u, 'sales.export', 'allow', 'Month end', now()->addDays(2)->toDateString());
        $this->assertTrue($u->allows('sales.export'));
        Carbon::setTestNow(now()->addDays(3));
        AccessEngine::flush();
        $this->assertFalse($u->allows('sales.export'), 'expired overrides stop working with no clean-up job');
        Carbon::setTestNow();
    }

    public function test_site_scope_and_time_conditions(): void
    {
        [$s1] = $this->site('AAA');
        [$s2] = $this->site('BBB');
        $d = $this->desig('scoped', []);
        $d->grants()->create(['permission' => 'sales.view', 'effect' => 'allow', 'conditions' => ['days' => [1], 'from' => '08:00', 'to' => '17:00']]);
        $u = $this->user('scoped');
        $monday = Carbon::parse('next monday 10:00');
        $this->assertTrue(AccessEngine::allows($u, 'sales.view', null, $monday));
        $this->assertFalse(AccessEngine::allows($u, 'sales.view', null, $monday->copy()->setTime(20, 0)), 'outside the hours');
        $this->assertFalse(AccessEngine::allows($u, 'sales.view', null, $monday->copy()->addDay()), 'wrong day');

        $admin = $this->user('owner');
        $v = $this->user('viewer');
        AccessAdmin::setOverride($admin, $v, 'sales.export', 'allow', 'Site audit', now()->addDays(3)->toDateString(), [$s1->id]);
        $this->assertTrue($v->allows('sales.export', $s1->id));
        $this->assertFalse($v->allows('sales.export', $s2->id), 'a site-scoped grant stops at that site');
        $this->assertTrue($v->allows('sales.export'), 'without a site it applies somewhere');
    }

    public function test_protections(): void
    {
        $owner = $this->user('owner');
        $mgr = $this->user('manager');
        $viewer = $this->user('viewer');
        // owner designation is untouchable
        $ownerD = Designation::where('code', 'owner')->first();
        $this->fails(fn () => AccessAdmin::saveDesignation($owner, $ownerD, 'Owner', null, [], 1, 'trying'), 'designation');
        $this->fails(fn () => AccessAdmin::setActive($owner, $ownerD, false, 'nope'), 'designation');
        // no self-service
        $this->fails(fn () => AccessAdmin::setOverride($owner, $owner, 'sales.view', 'deny', 'for myself'), 'permission');
        // cannot grant what you do not hold
        $acc = $this->desig('access_admin', ['access.manage', 'access.view']);
        $admin = $this->user('access_admin');
        $this->fails(fn () => AccessAdmin::setOverride($admin, $viewer, 'payroll.view', 'allow', 'help', now()->addDay()->toDateString()), 'permission');
        // cannot edit a designation you hold yourself
        $this->fails(fn () => AccessAdmin::saveDesignation($admin, $acc, 'Access admin', null, ['access.manage' => ['effect' => 'allow', 'conditions' => null], 'payroll.view' => ['effect' => 'allow', 'conditions' => null]], $acc->version, 'bump'), 'designation');
        // an owner override is pointless
        $this->fails(fn () => AccessAdmin::setOverride($owner, $this->user('owner'), 'sales.view', 'deny', 'not needed'), 'permission');
        // delete/off blocked while people use it
        $this->fails(fn () => AccessAdmin::setActive($owner, $acc, false, 'cleanup'), 'designation');
        $this->fails(fn () => AccessAdmin::delete($owner, Designation::where('code', 'manager')->first(), 'cleanup'), 'designation');
    }

    public function test_designation_edit_needs_current_version_reason_and_shows_impact(): void
    {
        $owner = $this->user('owner');
        $d = $this->desig('cashier_lead', ['sales.view']);
        $this->user('cashier_lead');
        $new = ['sales.view' => ['effect' => 'allow', 'conditions' => null], 'sales.export' => ['effect' => 'allow', 'conditions' => null]];
        $imp = AccessAdmin::impact($d, $new, $owner);
        $this->assertSame(['sales.export'], $imp['added']);
        $this->assertSame(1, $imp['people']);
        $this->fails(fn () => AccessAdmin::saveDesignation($owner, $d, 'Cashier lead', null, $new, 99, 'stale'), 'version');
        $this->fails(fn () => AccessAdmin::saveDesignation($owner, $d, 'Cashier lead', null, $new, 1, ''), 'reason');
        $saved = AccessAdmin::saveDesignation($owner, $d, 'Cashier lead', null, $new, 1, 'Needs exports');
        $this->assertSame(2, $saved->version);
        $this->assertTrue(User::where('role', 'cashier_lead')->first()->allows('sales.export'));
        $e = AuditEntry::where('action', 'perm.designation_updated')->latest('id')->first();
        $this->assertSame('Needs exports', $e->reason);
        $this->assertSame(['sales.export'], $e->after_json['added']);
    }

    public function test_reset_to_template_restores_a_built_in_designation(): void
    {
        $owner = $this->user('owner');
        $d = Designation::where('code', 'viewer')->first();
        AccessAdmin::saveDesignation($owner, $d, 'Viewer', null, ['sales.view' => ['effect' => 'allow', 'conditions' => null], 'finance.view' => ['effect' => 'allow', 'conditions' => null]], $d->version, 'widen');
        $this->assertTrue($this->user('viewer')->allows('finance.view'));
        AccessAdmin::resetToTemplate($owner, $d->fresh(), 'oops');
        $this->assertFalse($this->user('viewer')->allows('finance.view'));
        $this->assertTrue($this->user('viewer')->allows('sales.view'));
        $this->fails(fn () => AccessAdmin::resetToTemplate($owner, $this->desig('mine', []), 'not needed'), 'designation');
    }

    public function test_critical_personal_allow_needs_a_second_person(): void
    {
        $a = $this->user('accountant');   // the Owner grants and approves alone by design, so the second-person rule is exercised by a non-owner
        $b = $this->user('owner');
        $u = $this->user('viewer');
        $row = AccessAdmin::setOverride($a, $u, 'finance.approve', 'allow', 'Cover for the FD', now()->addDays(7)->toDateString());
        $this->assertSame('pending', $row->status);
        $this->assertFalse($u->allows('finance.approve'), 'pending does nothing');
        $this->fails(fn () => AccessAdmin::decide($a, $row, true, 'self approve'), 'permission');
        AccessAdmin::decide($b, $row, true, 'Agreed');
        $this->assertTrue($u->allows('finance.approve'));
        $r2 = AccessAdmin::setOverride($a, $u, 'accounting.close', 'allow', 'Cover', now()->addDays(7)->toDateString());
        AccessAdmin::decide($b, $r2, false, 'Not needed');
        $this->assertFalse($u->allows('accounting.close'));
        // The Owner needs no second person.
        $own = AccessAdmin::setOverride($b, $u, 'accounting.post', 'allow', 'Owner grant', now()->addDays(7)->toDateString());
        $this->assertSame('active', $own->status);
    }

    public function test_security_policies_override_designations(): void
    {
        $owner = $this->user('owner');
        $m = $this->user('manager');
        $this->assertTrue($m->allows('sales.export'));
        AccessAdmin::savePolicies($owner, [], ['sales.export', 'access.manage'], 30, true, 'Lock exports to owners');
        $this->assertFalse($m->allows('sales.export'));
        $this->assertSame('policy', AccessEngine::evaluate($m, 'sales.export')['source']);
        $this->assertTrue($owner->allows('sales.export'));
        $this->assertNotContains('access.manage', AccessEngine::policies()['owner_only'], 'the permission to manage access cannot be locked away');
        $this->fails(fn () => AccessAdmin::setOverride($owner, $this->user('viewer'), 'sales.view', 'allow', 'x123', now()->addDays(40)->toDateString()), 'expires_at');
    }

    public function test_extra_designations_with_dates(): void
    {
        $owner = $this->user('owner');
        $u = $this->user('viewer');
        $acc = Designation::where('code', 'accountant')->first();
        $this->assertFalse($u->allows('finance.view'));
        AccessAdmin::setUserDesignations($owner, $u, [['designation_id' => $acc->id, 'valid_from' => now()->toDateString(), 'valid_to' => now()->addDays(2)->toDateString(), 'site_ids' => null]], 'Covering');
        $this->assertTrue($u->allows('finance.view'));
        Carbon::setTestNow(now()->addDays(5));
        AccessEngine::flush();
        $this->assertFalse($u->allows('finance.view'), 'outside its dates');
        Carbon::setTestNow();
        AccessEngine::flush();
        $this->fails(fn () => AccessAdmin::setUserDesignations($owner, $u, [['designation_id' => Designation::where('code', 'owner')->value('id')]], 'owner extra'), 'designation');
        AccessAdmin::setUserDesignations($owner, $u, [], 'Done');
        $this->assertSame(0, UserDesignation::where('user_id', $u->id)->count());
    }

    public function test_compare_and_copy(): void
    {
        $owner = $this->user('owner');
        $a = Designation::where('code', 'accountant')->first();
        $b = $this->desig('trainee_acc', ['sales.view']);
        $cmp = AccessAdmin::compareDesignations($a, $b);
        $this->assertGreaterThan(0, $cmp['differences']);
        AccessAdmin::copyDesignation($owner, $a, $b, 'merge', 'Same job');
        $this->assertTrue($this->user('trainee_acc')->allows('finance.view'));
        $this->assertTrue($this->user('trainee_acc')->allows('sales.view'));
        AccessAdmin::copyDesignation($owner, $a, $b->fresh(), 'replace', 'Exactly the same');
        $this->assertSame(0, AccessAdmin::compareDesignations($a->fresh(), $b->fresh())['differences']);
        $this->fails(fn () => AccessAdmin::copyDesignation($owner, Designation::where('code', 'owner')->first(), $b->fresh(), 'replace', 'not needed'), 'designation');
    }

    public function test_copy_user_access(): void
    {
        $owner = $this->user('owner');
        $from = $this->user('viewer');
        $to = $this->user('viewer');
        AccessAdmin::setUserDesignations($owner, $from, [['designation_id' => Designation::where('code', 'storekeeper')->value('id')]], 'Setup');
        AccessAdmin::setOverride($owner, $from, 'sales.export', 'allow', 'Setup', now()->addDays(3)->toDateString());
        AccessAdmin::copyUserAccess($owner, $from, $to, 'New starter does the same');
        $this->assertTrue($to->allows('stock.receive'));
        $this->assertTrue($to->allows('sales.export'));
    }

    public function test_access_review_flow(): void
    {
        $owner = $this->user('owner');
        $u = $this->user('viewer');
        $r = AccessAdmin::startReview($owner, 'Q4');
        $this->assertSame(2, $r->items()->count());
        $this->fails(fn () => AccessAdmin::closeReview($owner, $r), 'review');
        $iu = $r->items()->where('user_id', $u->id)->first();
        $io = $r->items()->where('user_id', $owner->id)->first();
        AccessAdmin::revokeItem($owner, $iu, 'Left the company');
        $this->assertFalse($u->fresh()->bo_access ?? true);
        $this->fails(fn () => AccessAdmin::revokeItem($owner, $io, 'my own'), 'decision');
        AccessAdmin::decideItem($owner, $io, 'keep', null);
        AccessAdmin::closeReview($owner, $r->fresh());
        $this->assertSame('closed', AccessReview::find($r->id)->status);
        $this->assertTrue(AuditEntry::where('action', 'perm.review_revoked')->exists());
    }

    public function test_users_cannot_hand_out_a_role_bigger_than_their_own(): void
    {
        $owner = $this->user('owner');
        $d = $this->desig('user_admin', ['users.manage', 'access.view']);
        $ua = $this->user('user_admin');
        $this->actingAs($ua)->post('/users', ['name' => 'X', 'email' => 'x1@example.com', 'password' => 'longenoughpass1', 'role' => 'accountant', 'access' => 'bo'])->assertSessionHasErrors('role');
        $this->actingAs($ua)->post('/users', ['name' => 'X', 'email' => 'x2@example.com', 'password' => 'longenoughpass1', 'role' => 'user_admin', 'access' => 'bo'])->assertSessionDoesntHaveErrors('role');
        $this->actingAs($ua)->put("/users/{$ua->id}", ['name' => 'X', 'email' => $ua->email, 'role' => 'viewer', 'access' => 'bo', 'is_active' => 1])->assertSessionHasErrors('role');
    }

    public function test_screens_and_permissions(): void
    {
        $owner = $this->user('owner');
        $d = $this->desig('screen_test', ['sales.view']);
        $u = $this->user('screen_test');
        $this->actingAs($owner);
        foreach (['/administration/access', '/administration/access/catalogue', "/administration/access/designations/{$d->id}", '/administration/access/designations/new', "/administration/access/users/{$u->id}", '/administration/access/compare?a=d:'.$d->id.'&b=d:1', '/administration/access/simulate?user='.$u->id.'&permission=sales.view', '/administration/access/audit', '/administration/access/reviews', '/administration/access/policies'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/users')->assertOk()->assertSee('Access control');
        // the editor shows the impact first, then saves with a reason
        $post = ['name' => 'Screen test', 'version' => 1, 'perm' => ['sales.view' => 'allow', 'sales.export' => 'allow']];
        $this->put("/administration/access/designations/{$d->id}", $post)->assertOk()->assertSee('1')->assertSee('sales.export');
        $this->assertSame(1, $d->fresh()->version);
        $this->put("/administration/access/designations/{$d->id}", $post + ['confirmed' => 1, 'reason' => 'Needs it'])->assertRedirect();
        $this->assertSame(2, $d->fresh()->version);
        // someone without access.view cannot open it
        $this->actingAs($this->user('manager'))->get('/administration/access')->assertForbidden();
        $this->actingAs($this->user('viewer'))->post('/administration/access/policies', [])->assertForbidden();
    }

    public function test_the_api_login_lists_effective_permissions(): void
    {
        $this->desig('api_role', ['sales.view']);
        $u = $this->user('api_role');
        $this->assertSame(['sales.view'], $u->permissions());
    }
}
