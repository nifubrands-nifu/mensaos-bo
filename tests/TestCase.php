<?php

namespace Tests;

use App\Models\ConfigEntry;
use App\Models\ConfigPackage;
use App\Models\Site;
use App\Models\User;
use App\Services\ConfigService;
use App\Services\PackageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \App\Services\Access\AccessEngine::flush();   // ids repeat between tests; never reuse a previous test's cached access
        // Tests assume manual work posts straight away; the ones about a second approver switch the setting on themselves.
        config(['backoffice.settings.require_second_approver' => false]);
        config(['backoffice.app_devices_required' => false]);   // the device set-up has its own tests; the app tests sign in directly
    }

    use RefreshDatabase;

    /** Http::fake() adds to earlier fakes and the first match wins, so a test that changes the answer starts from a clean client. */
    protected function freshHttp(): void
    {
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
    }

    protected function user(string $role = 'owner', array $over = []): User
    {
        static $n = 0;

        return User::create($over + ['name' => ucfirst($role).' '.(++$n), 'email' => "$role$n@example.com", 'password' => 'correct-horse-battery', 'role' => $role, 'all_sites' => true, 'is_active' => true]);
    }

    /** @return array{0: Site, 1: string} the site and its plain token */
    protected function site(string $code = 'MAIN', string $tz = 'UTC'): array
    {
        for ($n = 2, $base = $code; Site::where('code', $code)->exists(); $n++) {   // a test that makes several sites with the default code still gets distinct ones
            $code = $base.'-'.$n;
        }
        $s = Site::create(['code' => $code, 'name' => "Site $code", 'timezone' => $tz, 'currency' => 'KES', 'is_active' => true]);

        return [$s, $s->issueToken()];
    }

    protected function entry(User $by, string $entity, array $in): ConfigEntry
    {
        if ($entity === 'item' && empty($in['production_place'])) {   // every item needs an active production place
            ConfigEntry::firstOrCreate(['entity' => 'production_place', 'code' => 'COUNTER'], ['name' => 'Counter', 'data' => [], 'is_active' => true, 'revision' => 1]);
            $in['production_place'] = 'COUNTER';
        }

        return app(ConfigService::class)->save($by, $entity, null, $in);
    }

    /** Prepare, approve (by a second user) and publish the current configuration. */
    protected function publish(?User $maker = null, ?User $approver = null): ConfigPackage
    {
        $maker ??= $this->user('manager');
        $approver ??= $this->user('manager');
        $svc = app(PackageService::class);
        $p = $svc->build($maker, 'test');
        $svc->approve($approver, $p);

        return $svc->publish($approver, $p->refresh());
    }

    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }
}
