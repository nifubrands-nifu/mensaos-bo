<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\PackageService;
use App\Services\PriceListService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 11m: bulk price changes with a preview, overlap detection, the schedule page. */
class PricingToolsTest extends TestCase
{
    private function list($o): ConfigEntry
    {
        $this->entry($o, 'item', ['code' => 'latte', 'name' => 'Latte']);
        $this->entry($o, 'item', ['code' => 'tea', 'name' => 'Tea']);
        $this->entry($o, 'item', ['code' => 'cake', 'name' => 'Cake']);
        $l = $this->entry($o, 'price_list', ['code' => 'std', 'name' => 'Standard', 'is_default' => '1', 'priority' => 0]);
        app(PriceListService::class)->save($o, $l, "latte, Large, 300\nlatte, Small, 200\ntea, , 100");

        return $l;
    }

    public function test_a_preview_changes_nothing_and_apply_changes_and_audits(): void
    {
        $o = $this->user('owner');
        $l = $this->list($o);
        $svc = app(PriceListService::class);

        $p = $svc->bulk($o, $l, ['mode' => 'percent', 'value' => '10', 'round' => '5', 'skus' => 'latte'], false);
        $this->assertFalse($p['applied']);
        $this->assertSame([['sku' => 'latte', 'size' => 'Large', 'old' => 300.0, 'new' => 330.0], ['sku' => 'latte', 'size' => 'Small', 'old' => 200.0, 'new' => 220.0]], $p['changes']);
        $this->assertSame(1, $p['unchanged']);
        $this->assertStringContainsString('latte, Large, 300', $svc->toText($l));

        $a = $svc->bulk($o, $l, ['mode' => 'percent', 'value' => '10', 'round' => '5', 'skus' => 'latte'], true);
        $this->assertTrue($a['applied']);
        $text = $svc->toText($l->refresh());
        $this->assertStringContainsString('latte, Large, 330', $text);
        $this->assertStringContainsString('tea, , 100', $text);
        $this->assertDatabaseHas('audit_log', ['action' => 'prices.bulk']);
    }

    public function test_amount_changes_size_filter_and_bad_input(): void
    {
        $o = $this->user('owner');
        $l = $this->list($o);
        $svc = app(PriceListService::class);
        $r = $svc->bulk($o, $l, ['mode' => 'amount', 'value' => '-50', 'round' => 'none', 'size' => 'small'], false);
        $this->assertSame([['sku' => 'latte', 'size' => 'Small', 'old' => 200.0, 'new' => 150.0]], $r['changes']);
        foreach ([['value' => ''], ['value' => 'abc'], ['value' => '0'], ['value' => '5000', 'mode' => 'percent'], ['value' => '5', 'round' => '7']] as $bad) {
            try {
                $svc->bulk($o, $l, $bad + ['mode' => 'percent', 'round' => 'none'], true);
                $this->fail('accepted bad input');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        try {
            $svc->bulk($o, $l, ['mode' => 'amount', 'value' => '-150', 'round' => 'none'], true);
            $this->fail('below zero');
        } catch (ValidationException) {
            $this->assertStringContainsString('latte, Large, 300', $svc->toText($l->refresh()));   // nothing was saved
        }
    }

    public function test_unpriced_items_are_listed(): void
    {
        $o = $this->user('owner');
        $l = $this->list($o);
        $this->assertSame(['Cake'], app(PriceListService::class)->unpriced($l));
    }

    public function test_overlapping_lists_at_the_same_priority_block_the_package_and_different_priorities_do_not(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'price_list', ['code' => 'std', 'name' => 'Standard', 'is_default' => '1', 'priority' => 0]);
        $this->entry($o, 'price_list', ['code' => 'happy', 'name' => 'Happy hour', 'priority' => 10, 'days' => '5', 'starts_at' => '17:00', 'ends_at' => '20:00']);
        $late = $this->entry($o, 'price_list', ['code' => 'late', 'name' => 'Late', 'priority' => 10, 'days' => '5', 'starts_at' => '19:00', 'ends_at' => '23:00']);
        try {
            app(PackageService::class)->build($o);
            $this->fail('built');
        } catch (ApiError $e) {
            $this->assertStringContainsString('Happy hour and Late overlap', implode(' ', $e->extra['problems']));
        }
        app(\App\Services\ConfigService::class)->save($o, 'price_list', $late, ['code' => 'late', 'name' => 'Late', 'priority' => 11, 'days' => '5', 'starts_at' => '19:00', 'ends_at' => '23:00']);
        $this->assertNotNull(app(PackageService::class)->build($o));
    }

    public function test_adjacent_windows_overnight_and_separate_sites_do_not_clash(): void
    {
        $row = fn ($name, $data, $sites = []) => ['name' => $name, 'is_active' => true, 'site_ids' => $sites, 'data' => $data + ['priority' => 5]];
        $c = PriceListService::conflicts([$row('A', ['days' => '1', 'starts_at' => '10:00', 'ends_at' => '12:00']), $row('B', ['days' => '1', 'starts_at' => '12:00', 'ends_at' => '14:00'])]);
        $this->assertSame([], $c);
        $c = PriceListService::conflicts([$row('N', ['days' => '1', 'starts_at' => '22:00', 'ends_at' => '02:00']), $row('M', ['days' => '2', 'starts_at' => '01:00', 'ends_at' => '03:00'])]);
        $this->assertCount(1, $c);   // Monday night runs into Tuesday 01:00
        $c = PriceListService::conflicts([$row('S1', [], [1]), $row('S2', [], [2])]);
        $this->assertSame([], $c);
    }

    public function test_web_preview_apply_and_schedule_page(): void
    {
        $o = $this->user('owner');
        $l = $this->list($o);
        $this->actingAs($o)->post(route('prices.bulk', $l), ['do' => 'preview', 'bulk' => ['mode' => 'percent', 'value' => '10', 'round' => 'none']])->assertRedirect(route('prices.show', $l));
        $this->assertStringContainsString('tea, , 100', app(PriceListService::class)->toText($l->refresh()));
        $this->actingAs($o)->get(route('prices.show', $l))->assertOk()->assertSee('Change many prices at once')->assertSee('Cake');
        $this->actingAs($o)->post(route('prices.bulk', $l), ['do' => 'apply', 'bulk' => ['mode' => 'percent', 'value' => '10', 'round' => 'none']])->assertRedirect();
        $this->assertStringContainsString('tea, , 110', app(PriceListService::class)->toText($l->refresh()));
        $this->actingAs($o)->get(route('prices.schedule'))->assertOk()->assertSee('Standard');
        $v = $this->user('viewer');
        $this->actingAs($v)->post(route('prices.bulk', $l), ['do' => 'apply', 'bulk' => ['mode' => 'percent', 'value' => '10', 'round' => 'none']])->assertForbidden();
    }
}
