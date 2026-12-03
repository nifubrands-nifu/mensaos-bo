<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\LicenseGate;
use App\Support\LicenseVerifier;
use Tests\TestCase;

/** Modules and limits from the signed licence decide which areas of the Back Office are available. */
class LicensedModulesTest extends TestCase
{
    private string $sk;

    protected function setUp(): void
    {
        parent::setUp();
        $kp = sodium_crypto_sign_keypair();
        $this->sk = sodium_crypto_sign_secretkey($kp);
        config(['backoffice.license.required' => true, 'backoffice.license.public_key' => base64_encode(sodium_crypto_sign_publickey($kp))]);
    }

    private function store(?array $modules): void
    {
        $p = ['v' => 1, 'plan' => 'growth', 'limits' => ['sites' => 2, 'terminals' => 3], 'features' => [], 'issued_at' => now()->getTimestamp(), 'expires_at' => now()->addDays(30)->getTimestamp(), 'grace_days' => 14];
        if ($modules !== null) {
            $p['modules'] = $modules;
        }
        ksort($p);
        $j = json_encode($p);
        Setting::put('license', ['token' => LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, $this->sk)), 'remote_block' => false]);
    }

    public function test_everything_is_allowed_when_no_licence_is_required_or_yet_issued(): void
    {
        $this->assertNull(LicenseGate::modules() ?? null);
        config(['backoffice.license.required' => false]);
        $this->assertTrue(LicenseGate::has('loyalty'));
    }

    public function test_a_legacy_licence_without_modules_removes_nothing(): void
    {
        $this->store(null);
        $this->assertNull(LicenseGate::modules());
        $this->assertTrue(LicenseGate::has('finance'));
    }

    public function test_listed_modules_are_allowed_and_others_are_not(): void
    {
        $this->store(['core', 'loyalty']);
        $this->assertTrue(LicenseGate::has('loyalty'));
        $this->assertTrue(LicenseGate::has('core'));
        $this->assertFalse(LicenseGate::has('finance'));
    }

    public function test_permissions_and_routes_map_to_modules_and_core_stays_open(): void
    {
        $this->assertSame('finance', LicenseGate::moduleOfPermission('accounting.view'));
        $this->assertSame('loyalty', LicenseGate::moduleOfRoute('loyalty.reports'));
        $this->assertNull(LicenseGate::moduleOfPermission('orders.view'));
        $this->assertNull(LicenseGate::moduleOfRoute('dashboard'));
    }

    public function test_tills_receive_modules_and_terminal_limit(): void
    {
        $this->store(['core', 'kds']);
        $t = LicenseGate::forTills();
        $this->assertSame(['core', 'kds'], $t['modules']);
        $this->assertSame(3, $t['terminals']);
    }
}
