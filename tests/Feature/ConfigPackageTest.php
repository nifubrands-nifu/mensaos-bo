<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\ConfigPackage;
use App\Services\ConfigService;
use App\Services\PackageService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ConfigPackageTest extends TestCase
{
    public function test_entries_are_validated_and_codes_are_unique(): void
    {
        $o = $this->user('owner');
        try {
            $this->entry($o, 'tax', ['code' => 'VAT', 'name' => 'VAT', 'rate' => 120]);
            $this->fail('expected validation errors');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rate', $e->errors());
        }
        $this->entry($o, 'tax', ['code' => 'vat', 'name' => 'VAT', 'rate' => 16, 'inclusive' => '1']);
        $this->expectException(ValidationException::class);
        $this->entry($o, 'tax', ['code' => 'VAT', 'name' => 'Again', 'rate' => 5]);
    }

    public function test_only_one_base_currency_and_exchange_rates_get_their_own_code(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'currency', ['code' => 'KES', 'name' => 'Shilling', 'symbol' => 'KSh', 'minor_units' => 2, 'is_base' => '1']);
        try {
            $this->entry($o, 'currency', ['code' => 'USD', 'name' => 'Dollar', 'symbol' => '$', 'minor_units' => 2, 'is_base' => '1']);
            $this->fail('second base accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_base', $e->errors());
        }
        $r = $this->entry($o, 'exchange_rate', ['name' => 'USD to KES', 'base' => 'usd', 'quote' => 'kes', 'rate' => '129.5', 'kind' => 'reference', 'source' => 'manual', 'effective_from' => '2026-11-01T08:00']);
        $this->assertSame('USD-KES-20261101080000', $r->code);
        $this->assertSame('USD', $r->data['base']);
    }

    public function test_editing_detects_a_concurrent_change_and_retiring_keeps_the_row(): void
    {
        $o = $this->user('owner');
        $e = $this->entry($o, 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $svc = app(ConfigService::class);
        $svc->save($o, 'void_reason', $e, ['name' => 'Entered by mistake'], 1);
        try {
            $svc->save($o, 'void_reason', $e->refresh(), ['name' => 'Stale edit'], 1);
            $this->fail('stale edit accepted');
        } catch (ApiError $x) {
            $this->assertSame('CONFLICT', $x->errorCode);
        }
        $svc->toggle($o, $e->refresh());
        $this->assertFalse($e->refresh()->is_active);
        $this->assertDatabaseHas('config_entries', ['code' => 'MISTAKE']);
        $this->assertDatabaseHas('audit_log', ['action' => 'config.retired', 'entity_id' => 'MISTAKE']);
    }

    public function test_a_viewer_cannot_edit_and_the_audit_log_cannot_be_changed(): void
    {
        $v = $this->user('viewer');
        $this->expectException(ApiError::class);
        try {
            $this->entry($v, 'tax', ['code' => 'X', 'name' => 'X', 'rate' => 1]);
        } finally {
            $e = \App\Services\Audit::record('test');
            $this->assertThrows(fn () => $e->update(['action' => 'changed']), \LogicException::class);
            $this->assertThrows(fn () => $e->delete(), \LogicException::class);
            $this->assertSame(1, AuditEntry::count());
        }
    }

    public function test_package_workflow_needs_a_second_approver_and_an_approval_before_publishing(): void
    {
        \App\Models\Setting::put('require_second_approver', true);
        $maker = $this->user('manager');
        $this->entry($maker, 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $svc = app(PackageService::class);
        $p = $svc->build($maker, 'first');
        try {
            $svc->approve($maker, $p);
            $this->fail('self approval allowed');
        } catch (ApiError $e) {
            $this->assertSame('SECOND_APPROVER_REQUIRED', $e->errorCode);
        }
        try {
            $svc->publish($maker, $p);
            $this->fail('published without approval');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $other = $this->user('manager');
        $svc->approve($other, $p);
        $svc->publish($other, $p->refresh());
        $this->assertSame('published', $p->refresh()->status);

        try {
            $svc->build($maker);
            $this->fail('empty package built');
        } catch (ApiError $e) {
            $this->assertSame('NO_CHANGES', $e->errorCode);
        }
    }

    public function test_a_new_publication_supersedes_the_old_and_rollback_restores_it_as_a_new_version(): void
    {
        $a = $this->user('manager');
        $b = $this->user('manager');
        $this->entry($a, 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $v1 = $this->publish($a, $b);
        $this->entry($a, 'void_reason', ['code' => 'WASTE', 'name' => 'Waste']);
        $v2 = $this->publish($a, $b);
        $this->assertSame('superseded', $v1->refresh()->status);
        $this->assertCount(2, $v2->payload['entities']['void_reason']);

        $svc = app(PackageService::class);
        try {
            $svc->rollback($a, $v1, '');
            $this->fail('rollback without a reason');
        } catch (ApiError $e) {
            $this->assertSame('REASON_REQUIRED', $e->errorCode);
        }
        $v3 = $svc->rollback($a, $v1->refresh(), 'Waste code was a mistake');
        $this->assertSame(3, $v3->version);
        $this->assertSame('published', $v3->status);
        $this->assertSame($v1->payload, $v3->payload);
        $this->assertSame($v3->id, ConfigPackage::latestPublished()->id);
        $this->assertSame('superseded', $v2->refresh()->status);   // history only moves forward
        $this->assertDatabaseHas('audit_log', ['action' => 'package.rollback']);
    }

    public function test_an_unusable_configuration_is_refused_with_the_reasons(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'currency', ['code' => 'KES', 'name' => 'Shilling', 'symbol' => 'KSh', 'minor_units' => 2, 'is_base' => '1']);
        $this->entry($o, 'exchange_rate', ['name' => 'EUR to KES', 'base' => 'EUR', 'quote' => 'KES', 'rate' => '140', 'kind' => 'reference', 'source' => 'manual']);   // EUR is not a currency here
        try {
            app(PackageService::class)->build($o);
            $this->fail('built');
        } catch (ApiError $e) {
            $this->assertSame('CONFIG_INVALID', $e->errorCode);
            $this->assertStringContainsString('EUR', $e->extra['problems'][0]);
        }
    }

    public function test_a_payment_type_without_a_plugin_is_a_hand_recorded_tender_and_is_allowed(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'payment_type', ['code' => 'CARD', 'name' => 'Card (slip)', 'family' => 'card', 'requires_reference' => '1']);
        $p = app(PackageService::class)->build($o);
        $this->assertSame('CARD', $p->payload['entities']['payment_type'][0]['code']);
    }

    public function test_the_diff_lists_added_changed_and_removed_codes(): void
    {
        $a = $this->user('manager');
        $b = $this->user('manager');
        $m = $this->entry($a, 'void_reason', ['code' => 'MISTAKE', 'name' => 'Mistake']);
        $this->entry($a, 'void_reason', ['code' => 'OLD', 'name' => 'Old']);
        $v1 = $this->publish($a, $b);
        app(ConfigService::class)->save($a, 'void_reason', $m, ['name' => 'Entered by mistake']);
        $this->entry($a, 'void_reason', ['code' => 'NEW', 'name' => 'New']);
        $svc = app(PackageService::class);
        $p = $svc->build($a);
        $d = $svc->diff($p, $v1)['void_reason'];
        $this->assertSame(['NEW'], $d['added']);
        $this->assertSame(['MISTAKE'], $d['changed']);
        $this->assertSame([], $d['removed']);
    }

    public function test_price_grid_creates_changes_and_retires_prices_and_travels_in_packages(): void
    {
        $o = $this->user('owner');
        [$site] = $this->site('MAIN');
        $list = $this->entry($o, 'price_list', ['code' => 'happy', 'name' => 'Happy hour', 'priority' => 10, 'days' => '5,6', 'starts_at' => '17:00', 'ends_at' => '20:00']);
        $svc = app(\App\Services\PriceListService::class);

        $n = $svc->save($o, $list, "lemon-cake, , 450\nlatte; Large; 320.50\n# comment\nsoda\t99");
        $this->assertSame(['added' => 3, 'changed' => 0, 'removed' => 0], $n);
        $n = $svc->save($o, $list, "lemon-cake, , 400\nlatte, Large, 320.5");
        $this->assertSame(['added' => 0, 'changed' => 1, 'removed' => 1], $n);
        $this->assertStringContainsString('lemon-cake, , 400', $svc->toText($list));
        $this->assertStringNotContainsString('soda', $svc->toText($list));

        foreach (["lemon-cake, , abc", "a, , 1\na, , 2", "onlysku"] as $bad) {
            try {
                $svc->save($o, $list, $bad);
                $this->fail("accepted: $bad");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('prices', $e->errors());
            }
        }

        $pkg = $this->publish();
        $rows = collect($pkg->payload['entities']['list_price'])->where('is_active', true);
        $this->assertCount(2, $rows);
        $this->assertSame(400.0, (float) $rows->first(fn ($r) => $r['data']['sku'] === 'lemon-cake')['data']['price']);
        $this->assertSame('happy', strtolower($pkg->payload['entities']['price_list'][0]['code']) );
    }

    public function test_price_list_rules_reject_bad_times_days_and_a_second_default(): void
    {
        $o = $this->user('owner');
        foreach ([['days' => '8'], ['starts_at' => '25:00', 'ends_at' => '10:00'], ['starts_at' => '10:00']] as $i => $bad) {
            try {
                $this->entry($o, 'price_list', ['code' => "L$i", 'name' => 'Bad'] + $bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $this->entry($o, 'price_list', ['code' => 'STD', 'name' => 'Standard', 'is_default' => '1']);
        $this->expectException(ValidationException::class);
        $this->entry($o, 'price_list', ['code' => 'STD2', 'name' => 'Second', 'is_default' => '1']);
    }

    public function test_price_categories_and_order_types_must_point_at_something_that_exists(): void
    {
        $o = $this->user('owner');
        $this->entry($o, 'price_list', ['code' => 'STAFF', 'name' => 'Staff']);
        try {
            $this->entry($o, 'price_category', ['code' => 'BAD', 'name' => 'Bad', 'price_list' => 'NOPE']);
            $this->fail('unknown list accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('price_list', $e->errors());
        }
        $this->entry($o, 'price_category', ['code' => 'STAFFMEAL', 'name' => 'Staff meal', 'price_list' => 'staff']);
        try {
            $this->entry($o, 'order_type', ['code' => 'BAR', 'name' => 'Bar', 'pos_type' => 'tab', 'price_category' => 'NOPE']);
            $this->fail('unknown category accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('price_category', $e->errors());
        }
        $this->entry($o, 'order_type', ['code' => 'BAR', 'name' => 'Bar', 'pos_type' => 'tab', 'price_category' => 'staffmeal']);

        // retiring the list the category stands on stops the package
        $svc = app(ConfigService::class);
        $svc->toggle($o, \App\Models\ConfigEntry::where('entity', 'price_list')->firstOrFail());
        $this->expectException(ApiError::class);
        app(PackageService::class)->build($o);
    }
}
