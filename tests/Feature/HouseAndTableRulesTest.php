<?php

namespace Tests\Feature;

use App\Models\Venue;
use App\Models\VenueTable;
use App\Services\ConfigService;
use App\Services\ReservationDeposits;
use Tests\TestCase;

/** House accounts pick staff from a list; online tables can be blocked or carry a deposit. */
class HouseAndTableRulesTest extends TestCase
{
    public function test_employee_names_feed_the_house_account_drop_down(): void
    {
        $this->assertIsArray(ConfigService::employeeNames());
        $this->assertSame('select', config('entities.house_account.fields.employee.type'));
        $this->assertSame('employee', config('entities.house_account.fields.employee.options_from'));
    }

    public function test_tables_can_be_blocked_online_and_carry_deposits(): void
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $v = Venue::create(['site_id' => $site->id, 'name' => 'Lounge', 'kind' => 'indoor', 'seated_capacity' => 40, 'standing_capacity' => 0, 'is_active' => true, 'deposit_cents' => 100000]);
        $t1 = VenueTable::create(['venue_id' => $v->id, 'label' => 'V1', 'seats' => 4, 'is_active' => true, 'online_bookable' => true, 'deposit_cents' => 300000]);
        $t2 = VenueTable::create(['venue_id' => $v->id, 'label' => 'V2', 'seats' => 4, 'is_active' => true, 'online_bookable' => false, 'deposit_cents' => 0]);
        $this->assertFalse((bool) $t2->fresh()->online_bookable);

        $ask = app(ReservationDeposits::class)->askFor($site, now()->addDays(2)->setTime(19, 0), 4, $v->id, false, [$t1->id]);
        $this->assertSame(300000, $ask['deposit_cents']);
        $ask2 = app(ReservationDeposits::class)->askFor($site, now()->addDays(2)->setTime(19, 0), 4, $v->id, false, []);
        $this->assertSame(100000, $ask2['deposit_cents']);
    }
}
