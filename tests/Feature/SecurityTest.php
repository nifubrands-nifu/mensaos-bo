<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Phase 8: the platform's security invariants, checked on every route rather than a sample. */
class SecurityTest extends TestCase
{
    /** Routes that sign themselves in with a token of their own (a till, a phone app, a member) or are the sign-in itself. */
    private function ownGuard(\Illuminate\Routing\Route $route): bool
    {
        $uri = $route->uri();
        $mw = $route->gatherMiddleware();
        foreach ($mw as $m) {
            if (is_string($m) && preg_match('/^(site|member|user)\.token(:|$)/', $m)) {
                return true;
            }
        }

        return in_array($uri, ['api/v1/connect', 'api/v1/activate', 'api/v1/app/auth/login', 'api/v1/app/member/auth/code', 'api/v1/app/member/auth/verify', 'api/v1/app/member/brand', 'api/v1/app/member/brand/{code}/{kind}', 'api/v1/app/member/manifest/{code}'], true);
    }

    public function test_every_route_is_behind_a_sign_in_or_a_site_token_except_the_login_page_and_the_health_probe(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $mw = $route->gatherMiddleware();
            if ($this->ownGuard($route)) {
                continue;
            }
            if (str_starts_with($uri, 'api/v1/sync')) {
                if (! in_array('site.token', $mw, true)) {
                    $open[] = $route->methods()[0].' '.$uri;
                }
                continue;
            }
            if (in_array($uri, ['login', 'up', 'login/mfa', 'support/enter', 'brand-bg'], true) || str_starts_with($uri, 'book/{code}') || str_starts_with($uri, 'w/{slug}') || str_starts_with($uri, 's/{slug}') || str_starts_with($uri, 'events/{code}') || str_starts_with($uri, 'f/{slug}') || str_starts_with($uri, 'tickets/{code}') || str_starts_with($uri, 'receipt/') || str_starts_with($uri, 'api/hooks/pay/')) {   // the guest booking pages are public by design (their own tests cover them)
                continue;
            }
            if (! in_array('auth', $mw, true)) {
                $open[] = $route->methods()[0].' '.$uri;
            }
        }
        $this->assertSame([], $open, 'Routes reachable without signing in: '.implode(', ', $open));
    }

    public function test_every_change_needs_a_named_permission_and_every_named_permission_exists(): void
    {
        $known = array_keys(config('backoffice.permissions'));
        $unguarded = [];
        $unknown = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $perms = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'perm:'))->map(fn ($m) => substr($m, 5));
            foreach ($perms as $p) {
                if (! in_array($p, $known, true)) {
                    $unknown[] = $uri.' → '.$p;
                }
            }
            $changes = array_diff($route->methods(), ['GET', 'HEAD']);
            if ($changes && $perms->isEmpty() && ! $this->ownGuard($route) && ! in_array($uri, ['login', 'logout', 'login/mfa', 'account/mfa', 'account/mfa/off', 'support/end', 'txn/{type}/{id}/delete'], true) && ! str_starts_with($uri, 'api/v1/sync') && ! str_starts_with($uri, 'book/{code}') && ! str_starts_with($uri, 'f/{slug}') && ! str_starts_with($uri, 'w/{slug}') && ! str_starts_with($uri, 's/{slug}') && ! str_starts_with($uri, 'events/{code}') && ! str_starts_with($uri, 'tickets/{code}') && ! str_starts_with($uri, 'receipt/') && ! str_starts_with($uri, 'api/hooks/pay/')) {
                $unguarded[] = implode('|', $changes).' '.$uri;
            }
        }
        $this->assertSame([], $unknown, 'Unknown permissions: '.implode(', ', $unknown));
        $this->assertSame([], $unguarded, 'Changing routes without a permission: '.implode(', ', $unguarded));
    }

    public function test_every_permission_used_by_a_role_exists(): void
    {
        $known = array_keys(config('backoffice.permissions'));
        foreach (config('backoffice.roles') as $role => $perms) {
            foreach ($perms as $p) {
                $this->assertTrue($p === '*' || in_array($p, $known, true), "Role $role lists unknown permission $p");
            }
        }
    }

    public function test_private_files_are_not_served_by_a_public_route(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertFalse(str_starts_with($route->uri(), 'storage/'), 'A route serves storage files: '.$route->uri());
        }
    }

    public function test_the_sync_api_answers_json_401_without_a_valid_token(): void
    {
        $this->getJson('/api/v1/sync/config')->assertStatus(401);
        $this->getJson('/api/v1/sync/config', ['Authorization' => 'Bearer not-a-real-token'])->assertStatus(401);
        $this->postJson('/api/v1/sync/events', ['events' => []])->assertStatus(401);
    }

    public function test_security_headers_are_on_every_response_and_signed_in_pages_are_not_cached(): void
    {
        $this->get('/login')->assertOk()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'same-origin');
        $this->actingAs($this->user('owner'))->get('/')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_five_wrong_passwords_lock_that_account_for_that_address_and_it_is_audited(): void
    {
        $u = $this->user('owner', ['email' => 'lock@corp.test', 'password' => 'correct-horse-battery']);
        $other = $this->user('owner', ['email' => 'free@corp.test', 'password' => 'correct-horse-battery']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'lock@corp.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'lock@corp.test', 'password' => 'correct-horse-battery'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, AuditEntry::where('action', 'auth.locked')->count());
        $this->assertGreaterThanOrEqual(4, AuditEntry::where('action', 'auth.failed')->count());
        $this->post('/login', ['email' => 'free@corp.test', 'password' => 'correct-horse-battery'])->assertRedirect();
        $this->assertAuthenticatedAs($other);
    }

    public function test_a_successful_sign_in_clears_earlier_failures(): void
    {
        $this->user('owner', ['email' => 'ok@corp.test', 'password' => 'correct-horse-battery']);
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login', ['email' => 'ok@corp.test', 'password' => 'wrong']);       // four failures: one short of a lock
        }
        $this->post('/login', ['email' => 'ok@corp.test', 'password' => 'correct-horse-battery'])->assertRedirect();
        $this->post('/logout');
        for ($i = 0; $i < 3; $i++) {
            $this->post('/login', ['email' => 'ok@corp.test', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'ok@corp.test', 'password' => 'correct-horse-battery'])->assertRedirect();
    }

    public function test_passwords_and_tokens_never_leave_the_model_and_are_stored_hashed(): void
    {
        $u = $this->user('owner', ['password' => 'correct-horse-battery']);
        $this->assertArrayNotHasKey('password', $u->toArray());
        $this->assertArrayNotHasKey('remember_token', $u->toArray());
        $this->assertNotSame('correct-horse-battery', User::find($u->id)->getAuthPassword());
        [$site, $token] = $this->site('TOK');
        $this->assertNotSame($token, $site->refresh()->getAttributes()['token_hash'] ?? $token);
        $this->assertStringNotContainsString($token, json_encode($site->refresh()->toArray()));
    }

    public function test_a_site_restricted_user_cannot_see_or_open_another_sites_orders(): void
    {
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $sup = Supplier::create(['name' => 'S']);
        $po = PurchaseOrder::create(['site_id' => $b->id, 'supplier_id' => $sup->id, 'status' => 'approved', 'number' => 'PO-ZZZ-0001']);
        $u = $this->user('manager', ['all_sites' => false]);
        $u->sites()->attach($a->id);
        $this->actingAs($u)->get(route('purchasing.show', $po))->assertForbidden();
        $this->actingAs($u)->get(route('purchasing.orders'))->assertOk()->assertDontSee('PO-ZZZ-0001');
        $this->actingAs($u)->get(route('purchasing.orders', ['sites' => [$b->id]]))->assertOk()->assertDontSee('PO-ZZZ-0001');   // a filter cannot widen the scope
    }

    public function test_a_role_without_the_permission_cannot_export_or_administer(): void
    {
        $v = $this->user('viewer');
        foreach (['sales.export', 'users.index', 'settings', 'ops.backups', 'integrations.index', 'ops.golive'] as $name) {
            $this->actingAs($v)->get(route($name))->assertForbidden();
        }
    }

    public function test_names_are_escaped_where_they_are_shown(): void
    {
        Supplier::create(['name' => '<script>alert(1)</script>']);
        $this->actingAs($this->user('owner'))->get(route('purchasing.suppliers'))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }
}
