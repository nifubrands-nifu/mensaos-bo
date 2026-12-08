<?php

namespace Tests\Feature;

use App\Models\Designation;
use App\Models\JobTitle;
use App\Services\Access\AccessAdmin;
use App\Services\BaseDesignations;
use App\Services\HrService;
use App\Services\PosPermissions;
use Tests\TestCase;

/** The Back Office rights grid (designations across, rights down), the till's advanced-menu grid, and the sensitive-operations group. */
class RightsGridTest extends TestCase
{
    private function chef(): Designation
    {
        return AccessAdmin::createDesignation($this->user('owner'), 'Head chef', 'chef', null);
    }

    public function test_the_grid_lists_designations_across_and_rights_down(): void
    {
        $d = $this->chef();
        $this->actingAs($this->user('owner'))->get(route('access.grid'))->assertOk()->assertSee('Head chef')->assertSee('config.view')->assertSee('Permitted')->assertSee('Review changes', false);
        $this->actingAs($this->user('owner'))->get(route('access.people'))->assertOk()->assertSee('Open');
        $this->assertSame('chef', $d->code);
    }

    public function test_staged_clicks_are_reviewed_then_saved_together_with_an_audit_reason(): void
    {
        $d = $this->chef();
        $u = $this->user('owner');
        $v0 = $d->version;
        $changes = ['changes' => [$d->id => ['config.view' => 'allow', 'sales.view' => 'allow', 'audit.view' => 'deny']]];
        $this->actingAs($u)->post(route('access.grid.review'), $changes)->assertOk()->assertSee('Review the changes')->assertSee('config.view')->assertSee('Nothing is saved yet');
        $this->assertSame([], AccessAdmin::grantsOf($d), 'a review saves nothing');
        $this->actingAs($u)->post(route('access.grid.save'), $changes + ['reason' => 'New kitchen lead', 'versions' => [$d->id => $d->version]])->assertRedirect(route('access.grid'));
        $g = AccessAdmin::grantsOf($d->refresh());
        $this->assertSame('allow', $g['config.view']['effect']);
        $this->assertSame('deny', $g['audit.view']['effect']);
        $this->assertSame($v0 + 1, $d->version, 'the version moves so a second editor is warned');
        // clicking a cell back to Default removes it
        $this->actingAs($u)->post(route('access.grid.save'), ['changes' => [$d->id => ['sales.view' => 'default']], 'reason' => 'Not needed', 'versions' => [$d->id => $d->version]])->assertRedirect();
        $this->assertArrayNotHasKey('sales.view', AccessAdmin::grantsOf($d->refresh()));
    }

    public function test_the_owner_designation_and_unknown_codes_are_ignored_and_a_stale_version_is_refused(): void
    {
        $d = $this->chef();
        $u = $this->user('owner');
        $owner = Designation::where('is_protected', true)->first();
        $this->actingAs($u)->post(route('access.grid.review'), ['changes' => [$owner->id => ['config.view' => 'deny'], $d->id => ['not.a.right' => 'allow']]])->assertRedirect(route('access.grid'));
        $this->actingAs($u)->post(route('access.grid.save'), ['changes' => [$d->id => ['config.view' => 'allow']], 'reason' => 'x', 'versions' => [$d->id => 99]])->assertSessionHasErrors();
        $this->assertSame([], AccessAdmin::grantsOf($d));
    }

    public function test_someone_who_cannot_manage_access_cannot_stage_or_save(): void
    {
        $d = $this->chef();
        $v = $this->user('viewer');
        $this->actingAs($v)->post(route('access.grid.save'), ['changes' => [$d->id => ['config.view' => 'allow']], 'reason' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------------ the till's sensitive operations

    public function test_void_split_move_merge_reprint_and_cancel_sit_together_at_the_top(): void
    {
        $g = PosPermissions::grouped();
        $first = array_key_first($g);
        $this->assertSame(PosPermissions::SENSITIVE_GROUP, $first);
        foreach (['ORDER_VOID', 'F_DP', 'F_CCB', 'ORDER_SPLIT', 'F_COW', 'F_CMP', 'F_OMO', 'ORDER_MERGE', 'BILL_REPRINT', 'PAYMENT_CANCEL'] as $code) {
            $this->assertContains($code, $g[$first], $code);
        }
        $this->assertArrayHasKey('ORDER_MERGE', PosPermissions::catalog());
        $this->assertArrayHasKey('BILL_REPRINT', PosPermissions::catalog());
    }

    public function test_every_right_the_base_designations_use_exists_in_the_catalogue_and_the_owner_holds_it(): void
    {
        $cat = PosPermissions::catalog();
        foreach (['TABLE_ASSIGN', 'F_CLOR', 'F_DCO', 'F_STRN', 'F_REP'] as $c) {
            $this->assertArrayHasKey($c, $cat, $c);
        }
        foreach (BaseDesignations::definitions() as $d) {
            foreach ((array) $d['rights'] as $c) {
                $this->assertArrayHasKey($c, $cat, $d['name'].' uses '.$c.' which the catalogue does not know');
            }
        }
        $owner = PosPermissions::ensureOwner();
        $this->assertContains('TABLE_ASSIGN', PosPermissions::roleGrants($owner));
    }

    public function test_base_designations_give_merge_and_reprint_only_to_those_who_should_have_them(): void
    {
        BaseDesignations::ensure();
        $has = fn (string $code, string $perm) => in_array($perm, \App\Models\PosRoleTemplate::whereRaw('lower(code) = ?', [$code])->first()->permissions, true);
        $this->assertFalse($has('waiter', 'ORDER_MERGE'));
        $this->assertFalse($has('waiter', 'BILL_REPRINT'));
        $this->assertTrue($has('cashier', 'BILL_REPRINT'));
        $this->assertTrue($has('supervisor', 'ORDER_MERGE'));
        $this->assertTrue($has('manager', 'ORDER_MERGE'));
    }

    // ------------------------------------------------------------------ the advanced menu grid

    public function test_the_menu_is_in_four_sections_and_a_designation_can_be_limited_click_by_click(): void
    {
        $this->assertSame(['Team', 'Guests', 'Service', 'Payment', 'Bottom bar'], array_keys(BaseDesignations::MENU_SECTIONS));
        foreach (BaseDesignations::MENU_SECTIONS as $ids) {
            foreach ($ids as $id => $label) {
                $this->assertArrayHasKey($id, BaseDesignations::MENU);
            }
        }
        $hr = app(HrService::class);
        $m = $this->user('hr');
        $t = JobTitle::create(['name' => 'Floor host', 'is_active' => true]);
        $this->assertNull($t->pos_menu, 'a new designation sees everything its rights allow');
        $hr->setMenu($m, $t, 'limit');
        $this->assertSame(['team.messages', 'team.personal_page'], collect($t->refresh()->pos_menu)->sort()->values()->all());
        $hr->setMenu($m, $t, 'guests.host', true);
        $this->assertContains('guests.host', $t->refresh()->pos_menu);
        $this->assertNotContains('guests.credit', $t->pos_menu, 'a host sees the host stand and not the rest of Guests');
        $hr->setMenu($m, $t, 'Payment', true);
        $this->assertContains('cash.open_till', $t->refresh()->pos_menu);
        $hr->setMenu($m, $t, 'Payment', false);
        $this->assertNotContains('cash.open_till', $t->refresh()->pos_menu);
        $hr->setMenu($m, $t, 'team.personal_page', false);
        $this->assertContains('team.personal_page', $t->refresh()->pos_menu, 'the personal page always stays');
        $hr->setMenu($m, $t, 'home:host');
        $this->assertSame('host', $t->refresh()->pos_home);
        $hr->setMenu($m, $t, 'all');
        $this->assertNull($t->refresh()->pos_menu);
        $hr->setMenu($m, $t, 'cash.no_sale', false);   // from "everything", hiding one button makes an explicit list of all the others
        $this->assertNotContains('cash.no_sale', $t->refresh()->pos_menu);
        $this->assertContains('cash.open_till', $t->pos_menu);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $hr->setMenu($m, $t, 'bogus.button', true);
    }

    public function test_the_menu_page_and_its_clicks_work_over_http(): void
    {
        $u = $this->user('owner');
        $t = JobTitle::create(['name' => 'Waiter X', 'is_active' => true]);
        $this->actingAs($u)->get(route('hr.perms.menu'))->assertOk()->assertSee('Waiter X')->assertSee('Host stand')->assertSee('Payment');
        $this->actingAs($u)->postJson(route('hr.perms.menu.set'), ['title' => $t->id, 'what' => 'limit'])->assertOk()->assertJsonPath('full', false);
        $this->actingAs($u)->postJson(route('hr.perms.menu.set'), ['title' => $t->id, 'what' => 'Guests', 'on' => 1])->assertOk();
        $this->assertContains('guests.credit', $t->refresh()->pos_menu);
        $this->actingAs($this->user('viewer'))->postJson(route('hr.perms.menu.set'), ['title' => $t->id, 'what' => 'all'])->assertForbidden();
    }

    public function test_the_menu_grid_warns_when_a_shown_button_still_needs_a_till_right(): void
    {
        foreach (array_keys(\App\Services\BaseDesignations::MENU_NEEDS) as $id) {
            $this->assertArrayHasKey($id, \App\Services\BaseDesignations::MENU, "$id has a right but is not a menu button");
        }
        \App\Services\BaseDesignations::ensure();
        $this->actingAs($this->user('owner'))->get(route('hr.perms.menu'))->assertOk()->assertSee('data-miss="1"', false)->assertSee('Shown, but the till right is missing');
    }
}
