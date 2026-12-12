<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class BusinessMenuTest extends TestCase
{
    public function test_the_business_pages_open_for_an_owner(): void
    {
        $u = $this->user('owner');
        foreach (['business.indicators', 'business.labour', 'business.purchase'] as $r) {
            $this->actingAs($u)->get(route($r))->assertOk();
        }
        $this->actingAs($u)->get(route('business.indicators', ['period' => 'week']))->assertOk()->assertSee('Business indicators');
        $this->actingAs($u)->get(route('business.purchase'))->assertSee('Receiving')->assertSee('All orders');
    }

    public function test_the_menu_links_to_them_and_guests_are_sent_to_sign_in(): void
    {
        $u = $this->user('owner');
        $this->actingAs($u)->get(route('dashboard'))->assertSee(route('business.indicators'), false)->assertSee(route('business.purchase'), false);
        auth()->logout();
        $this->get(route('business.indicators'))->assertRedirect();
    }

    public function test_the_operations_demo_section_loads_teams_shift_types_and_purchase_documents_once(): void
    {
        $this->user('owner');
        $this->site();
        $c = new \Database\Seeders\Deep\Ctx;
        \Database\Seeders\Deep\OperationsSection::run($c);
        $this->assertSame(4, \App\Models\ShiftType::count());
        $again = $c->rows;
        \Database\Seeders\Deep\OperationsSection::run($c);
        $this->assertSame(4, \App\Models\ShiftType::count(), 'running it twice adds nothing');
        $this->assertSame($again, $c->rows);
    }
}
