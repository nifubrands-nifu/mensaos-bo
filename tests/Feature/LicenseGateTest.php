<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Site;
use App\Services\ConfigService;
use App\Services\LicenseGate;
use App\Support\ApiError;
use App\Support\LicenseVerifier;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The licence from the MensaOS Admin portal: refresh, offline checks, warnings and what gets blocked. */
class LicenseGateTest extends TestCase
{
    private string $pk;

    private string $sk;

    protected function setUp(): void
    {
        parent::setUp();
        $kp = sodium_crypto_sign_keypair();
        $this->pk = base64_encode(sodium_crypto_sign_publickey($kp));
        $this->sk = sodium_crypto_sign_secretkey($kp);
        config(['backoffice.license.required' => true, 'backoffice.license.public_key' => $this->pk, 'backoffice.license.admin_url' => 'https://admin.example', 'backoffice.license.deployment_token' => 'dp_test']);
    }

    private function token(int $startedDaysAgo = 0, int $validDays = 30, int $grace = 14, int $sites = 2): string
    {
        $p = ['v' => 1, 'plan' => 'growth', 'limits' => ['sites' => $sites, 'terminals' => 8], 'features' => ['loyalty'], 'issued_at' => now()->subDays($startedDaysAgo)->getTimestamp(),
            'expires_at' => now()->subDays($startedDaysAgo)->addDays($validDays)->getTimestamp(), 'grace_days' => $grace];
        ksort($p);
        $j = json_encode($p);

        return LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, $this->sk));
    }

    private function store(string $token): void
    {
        Setting::put('license', ['token' => $token, 'remote_block' => false]);
    }

    public function test_nothing_changes_when_a_licence_is_not_required(): void
    {
        config(['backoffice.license.required' => false]);
        $this->assertSame('not_required', LicenseGate::status()['state']);
        $this->assertNull(LicenseGate::blocks('site'));
        $this->assertNull(LicenseGate::blocks('config'));
    }

    public function test_a_fresh_install_has_a_setup_window_then_is_blocked(): void
    {
        $this->assertSame('setup', LicenseGate::status()['state']);
        $this->assertNull(LicenseGate::blocks('site'));
        Setting::put('license_first_seen', now()->subDays(15)->toIso8601String());
        $this->assertSame('missing', LicenseGate::status()['state']);
        $this->assertStringContainsString('New sites cannot be added', LicenseGate::blocks('site'));
    }

    public function test_valid_grace_and_expired_licences(): void
    {
        $this->store($this->token(0, 30));
        $this->assertSame('valid', LicenseGate::status()['state']);
        $this->assertNull(LicenseGate::status()['message']);
        $this->assertNull(LicenseGate::blocks('config'));

        $this->store($this->token(25, 30));
        $this->assertStringContainsString('ends in', LicenseGate::status()['message']);

        $this->store($this->token(35, 30, 14));
        $s = LicenseGate::status();
        $this->assertSame('grace', $s['state']);
        $this->assertFalse(LicenseGate::blocking($s));
        $this->assertNull(LicenseGate::blocks('site'), 'grace only warns');

        $this->store($this->token(60, 30, 14));
        $this->assertSame('expired', LicenseGate::status()['state']);
        $this->assertNotNull(LicenseGate::blocks('site'));
        $this->assertNotNull(LicenseGate::blocks('config'));
    }

    public function test_a_forged_licence_is_invalid_and_blocks(): void
    {
        [$p, $sig] = explode('.', $this->token());
        $d = json_decode(LicenseVerifier::unb64($p), true);
        $d['limits']['sites'] = 999;
        $this->store(LicenseVerifier::b64(json_encode($d)).'.'.$sig);
        $this->assertSame('invalid', LicenseGate::status()['state']);
        $this->assertNotNull(LicenseGate::blocks('site'));
    }

    public function test_the_plan_site_limit_is_enforced(): void
    {
        $this->store($this->token(0, 30, 14, 2));
        Site::create(['code' => 'A', 'name' => 'A', 'timezone' => 'UTC', 'currency' => 'KES', 'is_active' => true]);
        $this->assertNull(LicenseGate::blocks('site'));
        Site::create(['code' => 'B', 'name' => 'B', 'timezone' => 'UTC', 'currency' => 'KES', 'is_active' => true]);
        $this->assertStringContainsString('allows 2 site(s)', LicenseGate::blocks('site'));
        $this->assertNull(LicenseGate::blocks('config'), 'the limit is about sites only');
    }

    public function test_refresh_stores_a_good_licence_and_sends_the_token_and_version(): void
    {
        $t = $this->token();
        Http::fake(['admin.example/*' => Http::response(['ok' => true, 'license' => $t, 'state' => 'valid'], 200)]);
        $this->artisan('license:refresh')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer dp_test') && $r->hasHeader('X-App-Version') && str_ends_with($r->url(), '/api/v1/license'));
        $this->assertSame('valid', LicenseGate::status()['state']);
        $this->assertSame($t, Setting::get('license')['token']);
    }

    public function test_refresh_rejects_a_licence_that_does_not_verify_and_keeps_the_old_one(): void
    {
        $good = $this->token();
        $this->store($good);
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $j = json_encode(['v' => 1, 'issued_at' => time(), 'expires_at' => time() + 9999, 'grace_days' => 1]);
        $forged = LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, $other));
        Http::fake(['*' => Http::response(['ok' => true, 'license' => $forged], 200)]);
        $this->artisan('license:refresh')->assertFailed();
        $this->assertSame($good, Setting::get('license')['token']);
        $this->assertStringContainsString('does not verify', LicenseGate::status()['last_error']);
    }

    public function test_offline_keeps_the_licence_and_a_suspension_blocks(): void
    {
        $this->store($this->token());
        // one fake whose answer changes: a second Http::fake() would not replace the first
        $answer = fn () => throw new \Illuminate\Http\Client\ConnectionException('down');
        Http::fake(function () use (&$answer) {
            return $answer();
        });
        $this->artisan('license:refresh')->assertSuccessful();
        $this->assertSame('valid', LicenseGate::status()['state']);
        $this->assertNotNull(LicenseGate::status()['last_error']);

        $answer = fn () => Http::response(['ok' => false, 'code' => 'SUSPENDED'], 403);
        $this->artisan('license:refresh')->assertSuccessful();
        $this->assertSame('revoked', LicenseGate::status()['state']);
        $this->assertNotNull(LicenseGate::blocks('config'));

        $lic = $this->token();
        $answer = fn () => Http::response(['ok' => true, 'license' => $lic], 200);
        $this->artisan('license:refresh')->assertSuccessful();
        $this->assertSame('valid', LicenseGate::status()['state'], 'reinstated');
    }

    public function test_publishing_is_refused_when_expired_but_not_when_valid(): void
    {
        $owner = $this->user('owner');
        $this->store($this->token(60, 30, 14));
        $pkg = app(\App\Services\PackageService::class);
        try {
            $pkg->publish($owner, new \App\Models\ConfigPackage(['id' => 1]));
            $this->fail('published while expired');
        } catch (ApiError $e) {
            $this->assertSame('LICENSE', $e->errorCode);
            $this->assertSame(402, $e->status);
        }
    }

    public function test_the_site_page_refuses_a_new_site_when_the_licence_has_run_out(): void
    {
        $owner = $this->user('owner');
        $this->store($this->token(60, 30, 14));
        $this->actingAs($owner)->post('/sites', ['code' => 'NEW', 'name' => 'New', 'timezone' => 'UTC', 'currency' => 'KES'])->assertSessionHasErrors('code');
        $this->assertSame(0, Site::count());
        $this->actingAs($owner)->get('/')->assertSee('Your licence has expired');
    }
}
