<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\AppDevices;
use App\Services\LicenseVerifier;
use Tests\TestCase;

/** The phone apps only work on devices that were set up first; the licence limits how many per app; removing a device signs it out. */
class AppDevicesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['backoffice.app_devices_required' => true]);
    }

    private function login(string $app, ?string $device, string $email = 'boss@example.com'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/app/auth/login', ['email' => $email, 'password' => 'correct-horse-battery', 'app' => $app], $device ? ['X-App-Device' => $device] : []);
    }

    private function register(string $app, string $name = 'Phone'): string
    {
        $code = AppDevices::add($app, $name, null)['code'];

        return $this->postJson('/api/v1/app/device/register', ['app' => $app, 'code' => $code, 'name' => $name])->assertOk()->json('device_token');
    }

    private function limit(array $limits): void
    {
        $kp = sodium_crypto_sign_keypair();
        config(['backoffice.license.required' => true, 'backoffice.license.public_key' => base64_encode(sodium_crypto_sign_publickey($kp))]);
        $p = ['v' => 1, 'plan' => 'growth', 'limits' => $limits, 'features' => [], 'issued_at' => now()->getTimestamp(), 'expires_at' => now()->addDays(30)->getTimestamp(), 'grace_days' => 14];
        ksort($p);
        $j = json_encode($p);
        Setting::put('license', ['token' => LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, sodium_crypto_sign_secretkey($kp))), 'remote_block' => false]);
    }

    public function test_login_is_refused_until_the_device_is_set_up_with_a_code(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        $this->login('owner', null)->assertStatus(403)->assertJsonPath('code', 'DEVICE_NOT_REGISTERED');
        $this->login('owner', 'dv_made-up')->assertStatus(403);
        $token = $this->register('owner');
        $this->login('owner', $token)->assertOk();
    }

    public function test_a_code_works_once_and_only_for_its_own_app(): void
    {
        $code = AppDevices::add('stock', 'Store phone', null)['code'];
        $this->postJson('/api/v1/app/device/register', ['app' => 'owner', 'code' => $code])->assertStatus(422);
        $this->postJson('/api/v1/app/device/register', ['app' => 'stock', 'code' => $code])->assertOk();
        $this->postJson('/api/v1/app/device/register', ['app' => 'stock', 'code' => $code])->assertStatus(422);
    }

    public function test_a_device_for_one_app_does_not_open_another(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        $stock = $this->register('stock');
        $this->login('owner', $stock)->assertStatus(403);
    }

    public function test_the_licence_limits_devices_per_app_and_a_removed_device_gives_its_place_back(): void
    {
        $this->limit(['owner_devices' => 1, 'stock_devices' => 2]);
        $first = AppDevices::add('owner', 'Boss phone', null);
        try {
            AppDevices::add('owner', 'Second phone', null);
            $this->fail('The second owner device should be refused.');
        } catch (\App\Support\ApiError $e) {
            $this->assertSame('LICENSE_LIMIT', $e->errorCode);
        }
        AppDevices::add('stock', 'A', null);
        AppDevices::add('stock', 'B', null);   // another app has its own count
        AppDevices::revoke($first['device']);
        AppDevices::add('owner', 'Second phone', null);   // the place came back
        $this->assertSame(1, AppDevices::used('owner'));
    }

    public function test_removing_a_device_signs_it_out_at_once(): void
    {
        $this->user('owner', ['email' => 'boss@example.com']);
        $device = $this->register('owner');
        $token = $this->login('owner', $device)->assertOk()->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'X-App-Device' => $device, 'Accept' => 'application/json'];
        $this->getJson('/api/v1/app/owner/summary', $h)->assertStatus(200);
        AppDevices::revoke(AppDevices::find($device, 'owner'));
        $this->getJson('/api/v1/app/owner/summary', $h)->assertStatus(401)->assertJsonPath('code', 'DEVICE_REVOKED');
        $this->login('owner', $device)->assertStatus(403);
    }

    public function test_only_access_managers_add_devices_on_the_phone_apps_page(): void
    {
        $owner = $this->user('owner');
        $this->actingAs($owner)->post(route('apps.devices.store'), ['app' => 'staff', 'name' => 'Kitchen phone'])->assertRedirect(route('apps'))->assertSessionHas('device_code');
        $this->assertSame(1, AppDevices::used('staff'));
    }
}
