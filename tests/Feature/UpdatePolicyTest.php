<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\LicenseGate;
use App\Services\UpdatePolicy;
use App\Services\VersionInfo;
use App\Support\LicenseVerifier;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The version check against the MensaOS Admin portal, and what an unsupported version blocks. */
class UpdatePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $kp = sodium_crypto_sign_keypair();
        $pk = base64_encode(sodium_crypto_sign_publickey($kp));
        $p = ['v' => 1, 'plan' => 'growth', 'limits' => ['sites' => 9, 'terminals' => 9], 'features' => [], 'issued_at' => time(), 'expires_at' => time() + 86400 * 30, 'grace_days' => 14];
        ksort($p);
        $j = json_encode($p);
        Setting::put('license', ['token' => LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, sodium_crypto_sign_secretkey($kp)))]);
        config(['backoffice.license.required' => true, 'backoffice.license.public_key' => $pk, 'backoffice.license.admin_url' => 'https://admin.example', 'backoffice.license.deployment_token' => 'dp_test']);
    }

    public function test_the_check_stores_the_state_and_sends_the_token_and_version(): void
    {
        $this->freshHttp();
        Http::fake(['admin.example/*' => Http::response(['ok' => true, 'state' => 'update_available', 'offered' => ['version' => '2027.12.0', 'notes' => 'x'], 'required_by' => null], 200)]);
        $this->artisan('update:check')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer dp_test') && $r->hasHeader('X-App-Version') && str_ends_with($r->url(), '/api/v1/update'));
        $s = UpdatePolicy::status();
        $this->assertSame('update_available', $s['state']);
        $this->assertSame('2027.12.0', $s['offered']);
        $this->assertNull($s['message']);
        $this->assertNull(LicenseGate::blocks('site'));
    }

    public function test_due_warns_and_required_blocks_new_sites_and_publishing(): void
    {
        $this->freshHttp();
        Http::fake(['*' => Http::response(['ok' => true, 'state' => 'update_due', 'offered' => null, 'required_by' => '2027-12-31'], 200)]);
        $this->artisan('update:check')->assertSuccessful();
        $this->assertStringContainsString('2027-12-31', UpdatePolicy::status()['message']);
        $this->assertNull(LicenseGate::blocks('config'), 'a reminder only');

        $this->freshHttp();

        Http::fake(['*' => Http::response(['ok' => true, 'state' => 'update_required'], 200)]);
        $this->artisan('update:check')->assertSuccessful();
        $this->assertTrue(UpdatePolicy::blocking());
        $this->assertStringContainsString('New sites cannot be added', LicenseGate::blocks('site'));
        $this->assertStringContainsString('Configuration cannot be published', LicenseGate::blocks('config'));
        $this->actingAs($this->user('owner'))->get('/')->assertSee('no longer supported');

        $this->freshHttp();

        Http::fake(['*' => Http::response(['ok' => true, 'state' => 'current'], 200)]);
        $this->artisan('update:check')->assertSuccessful();
        $this->assertNull(LicenseGate::blocks('site'));
    }

    public function test_offline_and_odd_answers_keep_what_we_knew(): void
    {
        Setting::put('update', ['state' => 'update_due', 'required_by' => '2027-12-31']);
        $this->freshHttp();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->artisan('update:check')->assertSuccessful();
        $this->assertSame('update_due', UpdatePolicy::status()['state']);
        $this->freshHttp();
        Http::fake(['*' => Http::response(['ok' => false], 500)]);
        $this->artisan('update:check')->assertFailed();
        $this->freshHttp();
        Http::fake(['*' => Http::response(['ok' => true, 'state' => 'weird'], 200)]);
        $this->artisan('update:check')->assertSuccessful();
        $this->assertSame('unknown', UpdatePolicy::status()['state']);
    }

    public function test_nothing_applies_when_the_portal_is_not_in_use(): void
    {
        config(['backoffice.license.required' => false]);
        Setting::put('update', ['state' => 'update_required']);
        $this->assertSame('not_required', UpdatePolicy::status()['state']);
        $this->assertFalse(UpdatePolicy::blocking());
        $this->assertNull(LicenseGate::blocks('site'));
    }

    public function test_the_newest_pos_and_back_office_versions_are_kept_and_compared_for_each_till(): void
    {
        $this->freshHttp();
        Http::fake([
            'admin.example/api/v1/versions' => Http::response(['ok' => true, 'versions' => [
                'backoffice' => ['latest' => '2027.12.0', 'notes' => null, 'min_supported' => null, 'required_by' => null],
                'pos' => ['latest' => '2026.12.9', 'notes' => 'Guest prompt', 'min_supported' => '2026.12.0', 'required_by' => '2099-01-01'],
            ]], 200),
            'admin.example/*' => Http::response(['ok' => true, 'state' => 'current', 'offered' => null, 'required_by' => null], 200),
        ]);
        $this->artisan('update:check')->assertSuccessful();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/v1/versions') && $r->hasHeader('Authorization', 'Bearer dp_test'));

        $this->assertSame('update_available', VersionInfo::compare('pos', '2026.12.2')['state']);
        $this->assertSame('2026.12.9', VersionInfo::compare('pos', '2026.12.2')['latest']);
        $this->assertSame('current', VersionInfo::compare('pos', '2026.12.9')['state']);
        $this->assertSame('update_due', VersionInfo::compare('pos', '2026.11.5')['state'], 'older than the oldest supported, deadline still ahead');
        $this->assertSame('unknown', VersionInfo::compare('pos', null)['state']);
        $this->assertSame('update_required', (function () {
            $v = Setting::get('versions');
            $v['pos']['required_by'] = '2020-01-01';
            Setting::put('versions', $v);

            return VersionInfo::compare('pos', '2026.11.5')['state'];
        })());
    }

    public function test_a_version_that_is_not_numbers_and_dots_is_ignored(): void
    {
        VersionInfo::store(['backoffice' => ['latest' => '2027.12.0'], 'pos' => ['latest' => '2026.12.9', 'notes' => 'Guest prompt']]);
        $this->assertNull(VersionInfo::compare('pos', 'not a version!')['current'], 'a version that is not numbers and dots is ignored');
    }

}
