<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\QuickMenuAuto;
use Tests\TestCase;

class QuickMenuAutoTest extends TestCase
{
    public function test_switch_is_off_until_enabled(): void
    {
        $this->assertFalse(QuickMenuAuto::enabled());
        QuickMenuAuto::setEnabled(true);
        $this->assertTrue(QuickMenuAuto::enabled());
    }

    public function test_without_sales_nothing_is_written(): void
    {
        $this->assertSame(0, app(QuickMenuAuto::class)->run());
        $this->assertSame(0, ConfigEntry::where('entity', 'quick_menu')->count());
    }

    public function test_quick_payment_and_weekday_fields_exist_in_the_catalogue_of_entities(): void
    {
        $this->assertArrayHasKey('quick_payment', config('entities'));
        $this->assertArrayHasKey('weekdays', config('entities.quick_menu.fields'));
    }
}
