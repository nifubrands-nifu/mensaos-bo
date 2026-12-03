<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The hourly health summary sent to the MensaOS Admin portal. */
class HealthReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['backoffice.license.admin_url' => 'https://admin.example', 'backoffice.license.deployment_token' => 'dp_test']);
    }

    public function test_it_posts_counts_and_statuses_with_the_token(): void
    {
        $this->site('main');
        Http::fake(['admin.example/*' => Http::response(['ok' => true], 200)]);
        $this->artisan('health:report')->assertSuccessful();
        Http::assertSent(function ($req) {
            $b = $req->data();

            return $req->url() === 'https://admin.example/api/v1/health' && $req->hasHeader('Authorization', 'Bearer dp_test')
                && in_array($b['status'], ['ok', 'warn', 'fail'], true) && $b['counts']['sites'] === 1 && is_array($b['checks']) && count($b['checks']) >= 5
                && ! str_contains(json_encode($b), 'password');
        });
    }

    public function test_an_unreachable_portal_is_not_an_error(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));
        $this->artisan('health:report')->assertSuccessful();
    }

    public function test_a_refusal_fails_and_missing_settings_fail(): void
    {
        Http::fake(['admin.example/*' => Http::response([], 401)]);
        $this->artisan('health:report')->assertFailed();
        config(['backoffice.license.deployment_token' => '']);
        $this->artisan('health:report')->assertFailed();
    }

    public function test_show_prints_without_sending(): void
    {
        Http::fake();
        $this->artisan('health:report --show')->assertSuccessful();
        Http::assertNothingSent();
    }
}
