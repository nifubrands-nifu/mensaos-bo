<?php

namespace Tests\Feature;

use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Delivery master data and the POS permissions defined here for the POS delivery module. */
class DeliveryConfigTest extends TestCase
{
    public function test_zones_settings_and_reasons_can_be_authored(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'delivery_zone', ['code' => 'CBD', 'name' => 'CBD', 'areas' => 'Kilimani, Westlands', 'fee' => 200, 'free_over' => 3000]);
        $this->entry($o, 'delivery_setting', ['code' => 'MAIN', 'name' => 'Main', 'payment_policy' => 'at_dispatch', 'prep_mode' => 'auto']);
        $this->entry($o, 'delivery_reason', ['code' => 'NOANSWER', 'name' => 'No answer', 'kind' => 'cancel']);
        $this->assertTrue(true);
    }

    public function test_a_zone_needs_its_districts(): void
    {
        $this->expectException(ValidationException::class);
        $this->entry($this->user('owner'), 'delivery_zone', ['code' => 'X', 'name' => 'X', 'fee' => 100]);
    }

    public function test_delivery_permissions_are_defined_for_the_pos(): void
    {
        $codes = collect(config('backoffice.pos_permissions'))->map(fn ($p, $k) => is_string($k) ? $k : ($p['code'] ?? $p))->all();
        foreach (['DELIVERY_ORDER_CREATE', 'DELIVERY_CLOSE', 'DELIVERY_EXCEPTION_APPROVE', 'DELIVERY_HIGH_RISK_MANAGE', 'PAYMENT_CLOSED_ORDER_VIEW'] as $c) {
            $this->assertContains($c, $codes);
        }
    }

    public function test_shelf_life_entities_and_the_new_pos_permissions_are_defined(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'shelf_item', ['code' => 'lemon-cake', 'name' => 'Lemon cake', 'shelf_life_minutes' => 120, 'short_name' => 'Cake']);
        $this->entry($o, 'shelf_setting', ['code' => 'MAIN', 'name' => 'Rules', 'columns' => 4, 'show_stock_to_cashier' => '1']);
        $codes = collect(config('backoffice.pos_permissions'))->map(fn ($p, $k) => is_string($k) ? $k : ($p['code'] ?? $p))->all();
        foreach (['ATTENDANCE_VIEW', 'ATTENDANCE_EDIT', 'ATTENDANCE_FORCE', 'ATTENDANCE_REPORT', 'SHELF_COOK', 'SHELF_WRITEOFF', 'SHELF_REPORT', 'CLOSED_ORDER_CUSTOMER_VIEW'] as $c) {
            $this->assertContains($c, $codes);
        }
    }

    public function test_a_shelf_dish_needs_a_storage_life(): void
    {
        $this->expectException(ValidationException::class);
        $this->entry($this->user('owner'), 'shelf_item', ['code' => 'x', 'name' => 'X']);
    }
}
