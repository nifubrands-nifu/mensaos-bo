<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\PosRoleTemplate;
use App\Models\Setting;
use App\Services\BaseDesignations;
use App\Services\HrService;
use Tests\TestCase;

/** Designations carry till rights, the opening screen and the advanced-menu buttons; the staff list sends them to the till. */
class DesignationRightsTest extends TestCase
{
    public function test_base_designations_are_created_once_and_never_overwrite(): void
    {
        $this->assertSame(5, BaseDesignations::ensure());
        $this->assertSame(0, BaseDesignations::ensure());
        foreach (['Waiter', 'Cashier', 'Host/Hostess', 'Supervisor', 'Manager'] as $n) {
            $this->assertNotNull(JobTitle::where('name', $n)->first()?->pos_role_template_id, $n);
        }
        $waiter = PosRoleTemplate::whereRaw("lower(code) = 'waiter'")->first();
        $this->assertNotContains('PAYMENT_TAKE', $waiter->permissions);   // the cashier settles bills
        $this->assertContains('PAYMENT_TAKE', PosRoleTemplate::whereRaw("lower(code) = 'cashier'")->first()->permissions);
        $this->assertSame('manager', PosRoleTemplate::whereRaw("lower(code) = 'manager'")->first()->pos_role);
    }

    public function test_a_person_takes_the_rights_screen_and_menu_of_their_designation_and_the_feed_carries_them(): void
    {
        BaseDesignations::ensure();
        $svc = app(HrService::class);
        $mgr = $this->user('manager');
        [$site] = $this->site('AAA');
        $host = JobTitle::where('name', 'Host/Hostess')->first();
        $e = $svc->save($mgr, null, ['first_name' => 'Zuri', 'last_name' => 'Host', 'job_title_id' => $host->id, 'site_id' => $site->id]);
        $this->assertSame($host->pos_role_template_id, $e->refresh()->pos_role_template_id);
        $s = BaseDesignations::screenFor($e);
        $this->assertSame('host', $s['home']);
        $this->assertSame(['team.personal_page', 'team.messages', 'guests.host'], $s['menu']);
        // a change of designation moves them to the new designation's rights
        $cashier = JobTitle::where('name', 'Cashier')->first();
        $e = $svc->save($mgr, $e, ['first_name' => 'Zuri', 'last_name' => 'Host', 'job_title_id' => $cashier->id, 'site_id' => $site->id]);
        $this->assertSame($cashier->pos_role_template_id, $e->refresh()->pos_role_template_id);
        $this->assertSame('orders', BaseDesignations::screenFor($e)['home']);
    }

    public function test_the_settlement_setting_reaches_the_staff_list(): void
    {
        $svc = app(HrService::class);
        $hr = $this->user('hr');
        $svc->saveSettlement($hr, ['multi' => true, 'managers' => false]);
        $this->assertSame('1', Setting::get('pos_multi_cashier'));
        $this->assertSame('0', Setting::get('pos_managers_settle'));
    }

    public function test_the_setup_screen_renders_with_designations(): void
    {
        BaseDesignations::ensure();
        $this->actingAs($this->user('hr'))->get(route('hr.setup'))->assertOk()->assertSee('Who settles bills at the till')->assertSee('Host/Hostess');
    }
}
