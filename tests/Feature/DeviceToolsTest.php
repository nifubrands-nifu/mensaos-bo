<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Models\Site;
use App\Models\Storage;
use App\Services\DeviceSyncIn;
use App\Services\PackageService;
use App\Services\SaleDepletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Written but never executed in the build environment. */
class DeviceToolsTest extends TestCase
{
    use RefreshDatabase;

    private function mkSite(): Site
    {
        return Site::create(['code' => 'MAIN', 'name' => 'Main site', 'timezone' => 'Africa/Nairobi', 'currency' => 'KES', 'is_active' => true]);
    }

    private function place(string $code, string $type): ConfigEntry
    {
        return ConfigEntry::create(['entity' => 'production_place', 'code' => $code, 'name' => ucfirst(strtolower($code)), 'data' => ['type' => $type], 'is_active' => true, 'revision' => 1]);
    }

    private function dev(string $code = 'DEV-AB12CD', array $over = []): array
    {
        return $over + ['code' => $code, 'name' => 'Bar printer', 'type' => 'printer', 'driver' => 'escpos-network', 'host' => '192.168.1.60', 'port' => 9100, 'enabled' => true, 'settings' => ['paper_chars' => 42], 'roles' => ['kitchen_printer'], 'terminal' => null];
    }

    public function test_a_device_made_on_a_till_becomes_site_configuration_once(): void
    {
        $site = $this->mkSite();
        $in = app(DeviceSyncIn::class);
        $in->apply($site, 'T1', 'device.upserted', $this->dev(), Carbon::now());
        $e = ConfigEntry::where('entity', 'device')->where('code', 'DEV-AB12CD')->firstOrFail();
        $this->assertSame([$site->id], $e->site_ids);
        $this->assertSame(['printer', '192.168.1.60', ['kitchen_printer']], [$e->data['type'], $e->data['host'], $e->data['roles']]);
        $rev = $e->revision;
        $in->apply($site, 'T1', 'device.upserted', $this->dev(), Carbon::now()->addSecond());
        $this->assertSame($rev, $e->fresh()->revision, 'repeating the same device makes no new version');
        $in->apply($site, 'T1', 'device.upserted', $this->dev('DEV-AB12CD', ['host' => '192.168.1.99']), Carbon::now()->addSeconds(5));
        $this->assertSame('192.168.1.99', $e->fresh()->data['host']);
        $in->apply($site, 'T1', 'device.upserted', $this->dev('DEV-AB12CD', ['host' => '10.0.0.1']), Carbon::now()->subHour());
        $this->assertSame('192.168.1.99', $e->fresh()->data['host'], 'an older change from the till does not undo a newer one here');
    }

    public function test_removing_a_device_on_the_till_retires_it_and_lifts_it_out_of_the_setups(): void
    {
        $site = $this->mkSite();
        $this->place('BAR', 'bar');
        $in = app(DeviceSyncIn::class);
        $in->apply($site, 'T1', 'device.upserted', $this->dev('DEV-AAAA11'), Carbon::now());
        $in->apply($site, 'T1', 'route.saved', ['target' => 'place', 'place' => 'BAR', 'printer' => 'DEV-AAAA11', 'duplicates' => [], 'backup' => null], Carbon::now());
        $ps = ConfigEntry::where('entity', 'place_setup')->firstOrFail();
        $this->assertSame(['place', 'BAR', 'DEV-AAAA11'], [$ps->data['target'], $ps->data['place'], $ps->data['printer']]);
        $in->apply($site, 'T1', 'device.removed', ['code' => 'DEV-AAAA11'], Carbon::now()->addSecond());
        $this->assertFalse(ConfigEntry::where('code', 'DEV-AAAA11')->first()->is_active);
        $this->assertNull($ps->fresh()->data['printer'] ?? null, 'the setup no longer points at a device that is gone');
    }

    public function test_a_status_report_is_recorded_without_touching_the_configuration(): void
    {
        $site = $this->mkSite();
        $in = app(DeviceSyncIn::class);
        $in->apply($site, 'T1', 'device.upserted', $this->dev(), Carbon::now());
        $rev = ConfigEntry::where('code', 'DEV-AB12CD')->value('revision');
        $in->apply($site, 'T1', 'device.status', ['code' => 'DEV-AB12CD', 'status' => 'offline', 'message' => 'No answer'], Carbon::now());
        $this->assertSame('offline', DB::table('device_states')->where('site_id', $site->id)->where('code', 'DEV-AB12CD')->value('status'));
        $this->assertSame($rev, ConfigEntry::where('code', 'DEV-AB12CD')->value('revision'));
    }

    public function test_a_setup_that_names_a_missing_printer_or_place_holds_the_package_back(): void
    {
        $problems = app(PackageService::class)->problems([
            'production_place' => [['code' => 'BAR', 'name' => 'Bar', 'is_active' => true, 'data' => ['type' => 'bar']]],
            'device' => [['code' => 'DEV-1', 'name' => 'Printer', 'is_active' => true, 'data' => ['type' => 'printer']]],
            'place_setup' => [
                ['code' => 'PPS-1', 'name' => 'Good', 'is_active' => true, 'data' => ['target' => 'place', 'place' => 'BAR', 'printer' => 'DEV-1']],
                ['code' => 'PPS-2', 'name' => 'Lost printer', 'is_active' => true, 'data' => ['target' => 'place', 'place' => 'BAR', 'printer' => 'DEV-9']],
                ['code' => 'PPS-3', 'name' => 'Lost place', 'is_active' => true, 'data' => ['target' => 'place', 'place' => 'GONE']],
            ],
        ]);
        $text = implode(' | ', $problems);
        $this->assertStringContainsString('Lost printer uses printer DEV-9', $text);
        $this->assertStringContainsString('Lost place is for a place that is missing', $text);
        $this->assertStringNotContainsString('Production place setup Good', $text);
    }

    public function test_the_store_in_a_place_setup_decides_where_stock_comes_out_not_the_place_type(): void
    {
        $site = $this->mkSite();
        $this->place('BAR', 'bar');
        $kit = Storage::where('site_id', $site->id)->where('code', 'KIT')->firstOrFail();
        $bar = Storage::where('site_id', $site->id)->where('code', 'BAR')->firstOrFail();
        $dep = app(SaleDepletionService::class);
        $this->assertSame('BAR', $dep->storageFor($site->id, 'BAR')->code, 'by type, a Bar place sells from the Bar store');
        ConfigEntry::create(['entity' => 'place_setup', 'code' => 'PPS-1', 'name' => 'Bar', 'data' => ['target' => 'place', 'place' => 'BAR', 'storage' => 'KIT'], 'site_ids' => [$site->id], 'is_active' => true, 'revision' => 1]);
        $this->assertSame($kit->id, app(SaleDepletionService::class)->storageFor($site->id, 'BAR')->id, 'the setup names the kitchen store, so that wins');
        $this->assertNotSame($bar->id, app(SaleDepletionService::class)->storageFor($site->id, 'BAR')->id);
    }
    public function test_the_same_printer_added_on_two_tills_is_kept_as_one_device(): void
    {
        $site = $this->mkSite();
        $in = app(DeviceSyncIn::class);
        $in->apply($site, 'T1', 'device.upserted', $this->dev('DEV-TILL1A'), Carbon::now());
        $in->apply($site, 'T2', 'device.upserted', $this->dev('DEV-TILL2B', ['name' => 'Bar printer (T2)']), Carbon::now()->addSecond());
        $this->assertSame(1, ConfigEntry::where('entity', 'device')->count(), 'same address, so one device');
        $this->assertSame('DEV-TILL1A', DB::table('device_aliases')->where('site_id', $site->id)->where('alias', 'DEV-TILL2B')->value('code'));
        // what the second till says about its own code lands on the one device
        $in->apply($site, 'T2', 'device.status', ['code' => 'DEV-TILL2B', 'status' => 'online'], Carbon::now()->addSeconds(2));
        $this->assertSame('online', DB::table('device_states')->where('code', 'DEV-TILL1A')->value('status'));
        $this->assertSame(1, \App\Models\AuditEntry::where('action', 'device.merged')->count());
    }

    public function test_an_older_till_change_is_ignored_and_said_so(): void
    {
        $site = $this->mkSite();
        $in = app(DeviceSyncIn::class);
        $in->apply($site, 'T1', 'device.upserted', $this->dev(), Carbon::now());
        $in->apply($site, 'T1', 'device.upserted', $this->dev('DEV-AB12CD', ['host' => '10.9.9.9']), Carbon::now()->subHour());
        $this->assertSame('192.168.1.60', ConfigEntry::where('code', 'DEV-AB12CD')->first()->data['host']);
        $this->assertSame(1, \App\Models\AuditEntry::where('action', 'device.till_change_ignored')->count());
    }

    public function test_a_test_print_is_queued_offered_to_the_till_and_its_result_recorded(): void
    {
        [$site, $token] = $this->site('TP');
        $other = Site::create(['code' => 'OTH', 'name' => 'Other', 'timezone' => 'UTC', 'currency' => 'KES', 'is_active' => true]);
        $mk = fn ($sid, $terminal) => DB::table('device_commands')->insertGetId(['site_id' => $sid, 'device_code' => 'DEV-AB12CD', 'terminal' => $terminal, 'command' => 'test', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $mk($site->id, null);
        $forT2 = $mk($site->id, 'T2');
        $elsewhere = $mk($other->id, null);
        $res = $this->withToken($token)->getJson('/api/v1/sync/commands?terminal=T1')->assertOk();
        $this->assertSame([$mine], collect($res->json('commands'))->pluck('id')->all(), 'only this site and this till');
        $this->withToken($token)->getJson('/api/v1/sync/commands?terminal=T1')->assertOk()->assertJsonCount(0, 'commands');   // not offered again within two minutes
        $this->withToken($token)->postJson("/api/v1/sync/commands/$mine/result", ['ok' => true, 'message' => 'A test slip was sent.'])->assertOk()->assertJsonPath('recorded', true);
        $this->assertSame('done', DB::table('device_commands')->where('id', $mine)->value('status'));
        $this->withToken($token)->postJson("/api/v1/sync/commands/$elsewhere/result", ['ok' => true])->assertOk()->assertJsonPath('recorded', false);
        $this->assertSame('pending', DB::table('device_commands')->where('id', $forT2)->value('status'));
    }

    public function test_an_option_line_naming_an_unknown_production_place_is_refused_and_a_known_one_accepted(): void
    {
        $owner = $this->user('owner');
        $this->place('BAR', 'bar');
        $in = fn ($opt) => ['name' => 'Pairing', 'production_mode' => 'with_item', 'min_select' => 0, 'options' => $opt];
        try {
            $this->entry($owner, 'modifier_group', $in("Ale | 4 | | NOWHERE"));
            $this->fail('an unknown place must be refused');
        } catch (\App\Support\ApiError|\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('NOWHERE', json_encode($e instanceof \Illuminate\Validation\ValidationException ? $e->errors() : $e->getMessage()));
        }
        $ok = $this->entry($owner, 'modifier_group', $in("Ale | 4 | | bar"));
        $this->assertSame('Ale | 4 | | bar', $ok->data['options']);
    }
}
