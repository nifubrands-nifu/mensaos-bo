<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Shift;
use App\Services\HrService;
use App\Services\ShiftDeskService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Department codes (1 to 4 digits, made for you or typed) and employee numbers built on them; the till's staff number finds the employee. */
class DepartmentCodesTest extends TestCase
{
    private function person(HrService $svc, $by, string $first, ?Department $d, $title, $site): Employee
    {
        return $svc->save($by, null, ['first_name' => $first, 'last_name' => 'Test', 'job_title_id' => $title->id, 'site_id' => $site->id, 'department_id' => $d?->id]);
    }

    public function test_codes_are_made_or_typed_and_employee_numbers_follow_the_code(): void
    {
        [$site] = $this->site('AAA');
        $hr = $this->user('hr');
        $svc = app(HrService::class);
        $title = JobTitle::create(['name' => 'Waiter']);
        $kitchen = $svc->saveDepartment($hr, null, ['name' => 'Kitchen']);
        $bar = $svc->saveDepartment($hr, null, ['name' => 'Bar']);
        $own = $svc->saveDepartment($hr, null, ['name' => 'Admin', 'code' => '42']);
        $this->assertSame(['1001', '1002', '42'], [$kitchen->code, $bar->code, $own->code]);

        $a = $this->person($svc, $hr, 'Ann', $kitchen, $title, $site);
        $b = $this->person($svc, $hr, 'Ben', $kitchen, $title, $site);
        $c = $this->person($svc, $hr, 'Cy', $own, $title, $site);
        $d = $this->person($svc, $hr, 'Di', $own, $title, $site);
        $this->assertSame(['1001-1', '1001-2', '42-1', '42-2'], [$a->number, $b->number, $c->number, $d->number]);
    }

    public function test_a_code_is_one_to_four_digits_unique_and_locked_once_numbers_use_it(): void
    {
        [$site] = $this->site('AAA');
        $hr = $this->user('hr');
        $svc = app(HrService::class);
        $title = JobTitle::create(['name' => 'Waiter']);
        $k = $svc->saveDepartment($hr, null, ['name' => 'Kitchen', 'code' => '7']);
        foreach (['12345', 'ab', '1.5'] as $bad) {
            try {
                $svc->saveDepartment($hr, null, ['name' => 'X'.$bad, 'code' => $bad]);
                $this->fail("$bad should be refused");
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        try {
            $svc->saveDepartment($hr, null, ['name' => 'Dupe', 'code' => '7']);
            $this->fail('duplicate code');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->saveDepartment($hr, $k, ['name' => 'Kitchen', 'code' => '8']);       // nobody numbered yet: allowed
        $this->person($svc, $hr, 'Ann', $k->fresh(), $title, $site);
        $this->expectException(ValidationException::class);
        $svc->saveDepartment($hr, $k->fresh(), ['name' => 'Kitchen', 'code' => '9']);
    }

    public function test_the_tills_staff_number_finds_the_employee_before_the_name(): void
    {
        [$site] = $this->site('AAA');
        $hr = $this->user('hr');
        $svc = app(HrService::class);
        $title = JobTitle::create(['name' => 'Waiter']);
        $dept = $svc->saveDepartment($hr, null, ['name' => 'Floor']);
        $kerry = $this->person($svc, $hr, 'Kerry', $dept, $title, $site);
        $other = $this->person($svc, $hr, 'Other', $dept, $title, $site);
        $mk = fn (array $o) => Shift::create($o + ['site_id' => $site->id, 'pos_shift_id' => random_int(1, 99999), 'status' => 'closed']);
        $desk = app(ShiftDeskService::class);
        $this->assertSame($other->id, $desk->cashierEmployee($mk(['cashier' => 'Kerry Test', 'cashier_code' => $other->number]))->id, 'the number wins over the name');
        $this->assertSame($kerry->id, $desk->cashierEmployee($mk(['cashier' => 'Kerry Test']))->id, 'no number: a unique name');
        $this->assertNull($desk->cashierEmployee($mk(['cashier' => 'Nobody Known'])));
    }
}
