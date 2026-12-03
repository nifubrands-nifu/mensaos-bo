<?php

namespace Tests\Feature;

use App\Services\ConfigService;
use App\Services\PackageService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class KitchenConfigTest extends TestCase
{
    public function test_kitchen_rules_and_display_steps_are_validated_and_travel_in_the_package(): void
    {
        $u = $this->user('owner');
        $svc = app(ConfigService::class);
        $svc->save($u, 'kitchen_setting', null, ['name' => 'Kitchen', 'serve_mode' => 'dispatch', 'auto_serve_seconds' => 0, 'require_chef' => true, 'display_hold_seconds' => 90]);
        $svc->save($u, 'display_step', null, ['name' => 'Packaging', 'position' => 3, 'trigger' => 'manual', 'applies_to' => 'both']);
        $snap = app(PackageService::class)->snapshot();
        $this->assertSame('dispatch', $snap['kitchen_setting'][0]['data']['serve_mode']);
        $this->assertTrue($snap['kitchen_setting'][0]['data']['require_chef']);
        $this->assertSame('manual', $snap['display_step'][0]['data']['trigger']);
    }

    public function test_bad_values_and_a_second_active_rule_set_are_refused(): void
    {
        $u = $this->user('owner');
        $svc = app(ConfigService::class);
        $svc->save($u, 'kitchen_setting', null, ['name' => 'Kitchen', 'serve_mode' => 'auto', 'auto_serve_seconds' => 30]);
        try {
            $svc->save($u, 'kitchen_setting', null, ['name' => 'Kitchen two', 'serve_mode' => 'auto', 'auto_serve_seconds' => 30]);
            $this->fail('two active rule sets');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('serve_mode', $e->errors());
        }
        $this->expectException(ValidationException::class);
        $svc->save($u, 'display_step', null, ['name' => 'Bad', 'position' => 3, 'trigger' => 'whenever', 'applies_to' => 'both']);
    }

    public function test_service_rules_reach_the_pos_package_and_only_one_may_be_active_per_site(): void
    {
        $u = $this->user('owner');
        $svc = app(ConfigService::class);
        $svc->save($u, 'service_setting', null, ['name' => 'Service', 'use_courses' => true, 'ask_guests' => true]);
        $snap = app(PackageService::class)->snapshot();
        $this->assertTrue($snap['service_setting'][0]['data']['use_courses']);
        $this->assertTrue($snap['service_setting'][0]['data']['ask_guests']);

        $this->expectException(ValidationException::class);
        $svc->save($u, 'service_setting', null, ['name' => 'Service two', 'use_courses' => false, 'ask_guests' => true]);
    }

    public function test_taxes_and_levies_can_be_exempted_by_category_and_item_and_travel_in_the_package(): void
    {
        $u = $this->user('owner');
        $svc = app(ConfigService::class);
        $levy = $svc->save($u, 'tax', null, ['name' => 'Tourism levy', 'rate' => 2, 'kind' => 'levy', 'inclusive' => false, 'compound' => false]);
        $vat = $svc->save($u, 'tax', null, ['name' => 'VAT', 'rate' => 16, 'kind' => 'tax', 'inclusive' => false, 'compound' => true]);
        $pp = $svc->save($u, 'production_place', null, ['name' => 'Kitchen', 'type' => 'kitchen']);
        $cat = $svc->save($u, 'category', null, ['name' => 'Retail', 'exempt_taxes' => [$levy->code]]);
        $svc->save($u, 'item', null, ['name' => 'Bottled water', 'production_place' => $pp->code, 'categories' => [$cat->code], 'exempt_taxes' => [$vat->code], 'own_tax_only' => true]);
        $snap = app(PackageService::class)->snapshot();
        $this->assertSame('levy', $snap['tax'][0]['data']['kind']);
        $this->assertTrue($snap['tax'][1]['data']['compound']);
        $this->assertSame([$levy->code], $snap['category'][0]['data']['exempt_taxes']);
        $this->assertSame([$vat->code], $snap['item'][0]['data']['exempt_taxes']);
        $this->assertTrue($snap['item'][0]['data']['own_tax_only']);

        try {
            $svc->save($u, 'item', null, ['name' => 'Bad', 'production_place' => $pp->code, 'exempt_taxes' => ['NOPE']]);
            $this->fail('An unknown tax code should be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('exempt_taxes', $e->errors());
        }
    }
}
