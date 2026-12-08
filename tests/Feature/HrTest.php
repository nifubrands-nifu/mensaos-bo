<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeDocument;
use App\Services\HrService;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 13a: employee directory, lifecycle, documents, POS access and the staff feed. */
class HrTest extends TestCase
{
    private function world(): array
    {
        $hr = $this->user('hr');
        $mgr = $this->user('manager');
        [$site, $token] = $this->site('AAA');
        $svc = app(HrService::class);
        $title = $svc->saveTitle($mgr, null, ['name' => 'Waiter']);
        $tpl = $svc->saveTemplate($hr, null, ['code' => 'waiter', 'name' => 'Waiter', 'pos_role' => 'server', 'permissions' => ['F_CHO', 'PAYMENT_TAKE']]);

        return [$svc, $hr, $mgr, $site, $token, $title, $tpl];
    }

    private function hire(HrService $svc, $by, $site, $title, string $first = 'Amina', string $last = 'Otieno'): Employee
    {
        return $svc->save($by, null, ['first_name' => $first, 'last_name' => $last, 'job_title_id' => $title->id, 'site_id' => $site->id]);
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    public function test_employees_are_validated_numbered_and_unique_by_display_name(): void
    {
        [$svc, , $mgr, $site, , $title] = $this->world();
        $a = $this->hire($svc, $mgr, $site, $title);
        $this->assertSame('EMP-'.str_pad((string) $a->id, 5, '0', STR_PAD_LEFT), $a->number);
        $this->assertSame('pending', $a->status);
        $this->assertSame(1, EmployeeAssignment::where('employee_id', $a->id)->count());
        foreach ([['first_name' => '', 'last_name' => 'X', 'site_id' => $site->id], ['first_name' => 'A', 'last_name' => 'B', 'site_id' => 999], ['first_name' => 'Amina', 'last_name' => 'Otieno', 'site_id' => $site->id],
            ['first_name' => 'Z', 'last_name' => 'Y', 'site_id' => $site->id, 'email' => 'nope'], ['first_name' => 'Z', 'last_name' => 'Y', 'site_id' => $site->id, 'start_date' => '2026-05-01', 'end_date' => '2026-04-01']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $svc->save($mgr, null, $bad)));
        }
        $b = $this->hire($svc, $mgr, $site, $title, 'Brian', 'Kamau');
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($mgr, $a, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'manager_id' => $a->id])));
        $svc->save($mgr, $b, ['first_name' => 'Brian', 'last_name' => 'Kamau', 'manager_id' => $a->id]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($mgr, $a, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'manager_id' => $b->id])));   // a cycle
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('viewer'), null, ['first_name' => 'Q', 'last_name' => 'Q', 'site_id' => $site->id])));
    }

    public function test_site_scope_hides_other_sites_people(): void
    {
        [$svc, $hr, $mgr, $site, , $title] = $this->world();
        [$other] = $this->site('BBB');
        $scoped = $this->user('manager', ['all_sites' => false]);
        $scoped->sites()->attach($site->id);
        $mine = $this->hire($svc, $hr, $site, $title);
        $theirs = $this->hire($svc, $hr, $other, $title, 'Chao', 'Mwangi');
        $this->assertTrue($svc->canSee($scoped, $mine));
        $this->assertFalse($svc->canSee($scoped, $theirs));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($scoped, $theirs, 'activate')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($scoped, null, ['first_name' => 'N', 'last_name' => 'N', 'site_id' => $other->id])));
        $this->assertSame(1, $svc->scope($scoped)->count());
    }

    public function test_lifecycle_follows_explicit_states(): void
    {
        [$svc, $hr, $mgr, $site, , $title, $tpl] = $this->world();
        $e = $svc->save($mgr, null, ['first_name' => 'No', 'last_name' => 'Title', 'site_id' => $site->id]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($mgr, $e, 'activate')));   // no job title yet
        $e = $this->hire($svc, $mgr, $site, $title);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($mgr, $e, 'suspend', 'x')));
        $svc->act($mgr, $e, 'activate');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($mgr, $e, 'activate')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($mgr, $e, 'suspend', ' ')));
        $svc->act($mgr, $e, 'suspend', 'Investigation');
        $svc->act($mgr, $e, 'reinstate');
        $svc->setTemplate($mgr, $e, $tpl->id);
        $pin = $svc->issuePin($mgr, $e);
        $this->assertTrue(Hash::check($pin, $e->refresh()->pin_hash));
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($mgr, $e, 'terminate', '')));
        $svc->act($mgr, $e, 'terminate', 'Resigned', '2026-12-01');
        $e->refresh();
        $this->assertSame('left', $e->status);
        $this->assertNull($e->pin_hash);
        $this->assertSame('2026-12-01', $e->end_date->format('Y-m-d'));
        $this->assertSame(0, EmployeeAssignment::where('employee_id', $e->id)->whereNull('ends_on')->count());
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($mgr, $e, 'rehire', 'Came back')));   // a manager cannot approve
        $svc->act($hr, $e, 'rehire', 'Came back');
        $this->assertSame('pending', $e->refresh()->status);
        $this->assertNull($e->end_date);
        $this->assertDatabaseHas('audit_log', ['action' => 'employee.terminate']);
    }

    public function test_nobody_changes_their_own_access(): void
    {
        [$svc, $hr, , $site, , $title, $tpl] = $this->world();
        $e = $this->hire($svc, $hr, $site, $title);
        $e->update(['user_id' => $hr->id]);
        foreach ([fn () => $svc->act($hr, $e, 'activate'), fn () => $svc->setTemplate($hr, $e, $tpl->id), fn () => $svc->issuePin($hr, $e), fn () => $svc->revokePin($hr, $e, 'x')] as $try) {
            $this->assertSame('SELF_APPROVAL', $this->code($try));
        }
    }

    public function test_templates_pins_and_pos_access_rules(): void
    {
        [$svc, $hr, $mgr, $site, , $title, $tpl] = $this->world();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveTemplate($mgr, null, ['code' => 'x1', 'name' => 'X', 'pos_role' => 'server', 'permissions' => []])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveTemplate($hr, null, ['code' => 'bad1', 'name' => 'X', 'pos_role' => 'server', 'permissions' => ['NOT_A_CODE']])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveTemplate($hr, null, ['code' => 'waiter', 'name' => 'Dup', 'pos_role' => 'server', 'permissions' => []])));
        $boss = $svc->saveTemplate($hr, null, ['code' => 'boss', 'name' => 'Manager', 'pos_role' => 'manager', 'permissions' => ['REFUND']]);
        $e = $this->hire($svc, $mgr, $site, $title);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->setTemplate($mgr, $e, $boss->id)));
        $svc->setTemplate($hr, $e, $boss->id);
        $svc->setTemplate($mgr, $e, $tpl->id);
        $pins = [];
        foreach (range(1, 6) as $i) {
            $x = $this->hire($svc, $mgr, $site, $title, 'P'.$i, 'Test');
            $pins[] = $svc->issuePin($mgr, $x);
        }
        $this->assertSame($pins, array_unique($pins));
        foreach ($pins as $p) {
            $this->assertMatchesRegularExpression('/^\d{4}$/', $p);
            $this->assertDoesNotMatchRegularExpression('/^(\d)\1{3}$/', $p);
        }
        $this->assertContains('No PIN', $svc->accessBlockers($e->refresh()));
        $this->assertContains('Status is pending', $svc->accessBlockers($e));
        $svc->act($mgr, $e, 'activate');
        $svc->issuePin($mgr, $e);
        $this->assertSame([], $svc->accessBlockers($e->refresh()));
        $svc->revokePin($mgr, $e, 'Lost');
        $this->assertContains('No PIN', $svc->accessBlockers($e->refresh()));
        $e->update(['end_date' => now()->subDay()->toDateString()]);
        $this->assertContains('End date has passed', $svc->accessBlockers($e));
    }

    public function test_assignments_do_not_overlap_and_end_with_a_reason(): void
    {
        [$svc, $hr, $mgr, $site, , $title] = $this->world();
        [$b] = $this->site('BBB');
        $e = $this->hire($svc, $mgr, $site, $title);
        $this->assertSame('INVALID', $this->code(fn () => $svc->assign($mgr, $e, $site->id, now()->toDateString(), null, null, false)));   // already there
        $a = $svc->assign($mgr, $e, $b->id, now()->addDay()->toDateString(), null, $title->id, true);
        $this->assertSame(1, EmployeeAssignment::where('employee_id', $e->id)->where('is_primary', true)->count());
        $this->assertSame('INVALID', $this->code(fn () => $svc->endAssignment($mgr, $a, now()->addDay()->toDateString(), '')));
        $svc->endAssignment($mgr, $a, now()->addDays(10)->toDateString(), 'Seconded for 10 days');
        $this->assertSame(now()->addDays(10)->toDateString(), $a->refresh()->ends_on->format('Y-m-d'));
        $this->assertSame('INVALID', $this->code(fn () => $svc->assign($mgr, $e, $b->id, now()->addDays(5)->toDateString(), null, null, false)));   // overlaps
    }

    public function test_the_pos_staff_feed_grants_and_revokes(): void
    {
        [$svc, $hr, $mgr, $site, $token, $title, $tpl] = $this->world();
        $e = $this->hire($svc, $mgr, $site, $title);
        $svc->setTemplate($mgr, $e, $tpl->id);
        $pin = $svc->issuePin($mgr, $e);
        $svc->act($mgr, $e, 'activate');
        $r = $this->getJson('/api/v1/sync/staff', $this->bearer($token))->assertOk();
        $s = $r->json('staff.0');
        $this->assertSame($e->number, $s['code']);
        $this->assertTrue($s['is_active']);
        $this->assertSame(['F_CHO', 'PAYMENT_TAKE'], $s['permissions']);
        $this->assertTrue(Hash::check($pin, $s['pin_hash']));
        $sum = $r->json('checksum');
        $this->getJson('/api/v1/sync/staff?have='.$sum, $this->bearer($token))->assertOk()->assertJson(['up_to_date' => true]);
        $this->getJson('/api/v1/sync/staff')->assertStatus(401);
        $svc->act($mgr, $e, 'suspend', 'Cash shortage');
        $r2 = $this->getJson('/api/v1/sync/staff?have='.$sum, $this->bearer($token))->assertOk();
        $this->assertFalse($r2->json('up_to_date'));
        $this->assertFalse($r2->json('staff.0.is_active'));
        $this->assertNull($r2->json('staff.0.pin_hash'));
        $this->assertSame([], $r2->json('staff.0.permissions'));
        [$other, $otherToken] = $this->site('BBB');
        $this->assertSame(['USR-'], collect($this->getJson('/api/v1/sync/staff', $this->bearer($otherToken))->json('staff'))->pluck('code')->map(fn ($c) => preg_replace('/\d+$/', '', $c))->unique()->values()->all());   // only the System Admin, who works at every site   // another site never sees this person
    }

    public function test_the_staff_feed_carries_the_hr_department_and_a_user_can_be_given_one(): void
    {
        [$svc, $hr, $mgr, $site, $token, $title, $tpl] = $this->world();
        $kitchen = \App\Models\Department::create(['code' => '7', 'name' => 'Kitchen', 'is_active' => true]);
        $e = $this->hire($svc, $mgr, $site, $title);
        $e->update(['department_id' => $kitchen->id]);
        $svc->setTemplate($mgr, $e, $tpl->id);
        $svc->issuePin($mgr, $e);
        $svc->act($mgr, $e, 'activate');
        $s = $this->getJson('/api/v1/sync/staff', $this->bearer($token))->assertOk()->json('staff.0');
        $this->assertSame(['code' => '7', 'name' => 'Kitchen'], $s['department']);
        $mgr->update(['department_id' => $kitchen->id]);
        $this->assertSame($kitchen->id, $mgr->fresh()->department_id);
    }

    public function test_documents_are_restricted_retained_and_flagged(): void
    {
        Storage::fake('local');
        [$svc, $hr, $mgr, $site, , $title] = $this->world();
        $e = $this->hire($svc, $mgr, $site, $title);
        $in = ['type' => 'permit', 'title' => 'Work permit', 'expires_on' => now()->addDays(10)->toDateString(), 'retain_until' => now()->addYear()->toDateString()];
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->addDocument($mgr, $e, $in, null)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->addDocument($hr, $e, ['type' => 'zip', 'title' => 'x'], null)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->addDocument($hr, $e, $in, UploadedFile::fake()->create('virus.exe', 10))));
        $d = $svc->addDocument($hr, $e, $in, UploadedFile::fake()->create('permit.pdf', 50, 'application/pdf'));
        Storage::disk('local')->assertExists($d->file_path);
        $this->assertTrue(is_file($svc->openDocument($hr, $d)));
        $this->assertDatabaseHas('audit_log', ['action' => 'employee.document_view']);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->openDocument($mgr, $d)));
        $this->assertCount(1, $svc->expiring($hr));
        $this->assertSame('RETAINED', $this->code(fn () => $svc->removeDocument($hr, $d, 'tidy')));
        EmployeeDocument::whereKey($d->id)->update(['retain_until' => now()->subDay()->toDateString()]);
        $this->assertSame('INVALID', $this->code(fn () => $svc->removeDocument($hr, $d->refresh(), '')));
        $path = $d->file_path;
        $svc->removeDocument($hr, $d->refresh(), 'Superseded');
        Storage::disk('local')->assertMissing($path);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->removeDocument($hr, $d->refresh(), 'again')));
        $this->assertCount(0, $svc->expiring($hr));
    }

    public function test_the_screens_work(): void
    {
        [$svc, $hr, $mgr, $site, , $title, $tpl] = $this->world();
        $this->actingAs($hr);
        $this->get(route('hr.index'))->assertOk()->assertSee('People');
        $this->get(route('hr.setup'))->assertOk()->assertSee('Waiter');
        $this->get(route('hr.new'))->assertOk();
        $this->post(route('hr.create'), ['first_name' => '', 'last_name' => 'X', 'site_id' => $site->id])->assertSessionHasErrors('form');
        $this->post(route('hr.create'), ['first_name' => 'Tom', 'last_name' => 'Ouma', 'job_title_id' => $title->id, 'site_id' => $site->id])->assertRedirect();
        $e = Employee::firstOrFail();
        $this->get(route('hr.employees', ['q' => 'Tom']))->assertOk()->assertSee('Tom Ouma');
        $this->get(route('hr.show', $e))->assertOk()->assertSee($e->number);
        $this->post(route('hr.template', $e), ['template' => $tpl->id])->assertRedirect();
        $this->post(route('hr.pin', $e))->assertRedirect()->assertSessionHas('pin');
        $this->post(route('hr.act', [$e, 'activate']))->assertRedirect();
        $this->post(route('hr.act', [$e, 'suspend']), ['reason' => ''])->assertSessionHasErrors('form');
        $this->get(route('hr.show', $e))->assertOk()->assertSee('Can sign in');
        $this->actingAs($this->user('viewer'))->get(route('hr.index'))->assertForbidden();
        $this->actingAs($mgr)->get(route('hr.show', $e))->assertOk()->assertDontSee('Documents');
    }

    public function test_house_accounts_follow_the_employee(): void
    {
        [$svc, $hr, $mgr, $site, , $title] = $this->world();
        $cfg = app(\App\Services\ConfigService::class);
        $e = $this->hire($svc, $mgr, $site, $title);
        $svc->act($mgr, $e, 'activate');
        $acc = $cfg->save($mgr, 'house_account', null, ['code' => 'STAFF1', 'name' => 'Amina staff', 'kind' => 'staff', 'employee' => strtoupper($e->number)]);
        $this->assertTrue($acc->is_active);

        $svc->act($mgr, $e->refresh(), 'suspend', 'Investigation');
        $this->assertFalse($acc->refresh()->is_active);
        $svc->act($mgr, $e->refresh(), 'reinstate');
        $this->assertTrue($acc->refresh()->is_active, 'switched off automatically, so it comes back on');

        $svc->act($mgr, $e->refresh(), 'terminate', 'Resigned');
        $this->assertFalse($acc->refresh()->is_active);
        $svc->act($hr, $e->refresh(), 'rehire', 'Returned');
        $svc->act($mgr, $e->refresh(), 'activate');
        $this->assertFalse($acc->refresh()->is_active, 'after a termination it stays off until someone switches it on');

        $new = $cfg->save($mgr, 'house_account', null, ['code' => 'STAFF2', 'name' => 'Late staff', 'kind' => 'staff', 'employee' => strtoupper($e->number)]);
        $svc->act($mgr, $e->refresh(), 'suspend', 'Again');
        $again = $cfg->save($mgr, 'house_account', null, ['code' => 'STAFF3', 'name' => 'Born suspended', 'kind' => 'staff', 'employee' => strtoupper($e->number)]);
        $this->assertFalse($again->refresh()->is_active, 'a new account for a suspended employee starts off');
    }

    public function test_house_page_shows_edit_and_disable(): void
    {
        [$svc, $hr, $mgr, $site, , $title] = $this->world();
        $cfg = app(\App\Services\ConfigService::class);
        $acc = $cfg->save($mgr, 'house_account', null, ['code' => 'CLUB1', 'name' => 'Club account', 'kind' => 'other']);
        $this->actingAs($mgr)->get(route('house.index'))->assertOk()->assertSee('Edit')->assertSee('Disable');
        $this->actingAs($mgr)->post(route('house.toggle', 'CLUB1'))->assertRedirect();
        $this->assertFalse($acc->refresh()->is_active);
    }
}
