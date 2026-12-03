<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Setting;
use App\Models\User;
use App\Services\SupportAccess;
use App\Support\LicenseVerifier;
use Tests\TestCase;

/** MensaOS support sessions: signed single-use entry, read-only, time-boxed, visible and audited. */
class SupportAccessTest extends TestCase
{
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $kp = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($kp);
        config(['backoffice.license.public_key' => base64_encode(sodium_crypto_sign_publickey($kp))]);
    }

    private function token(array $over = [], ?string $secret = null): string
    {
        $p = $over + ['v' => 1, 'typ' => 'support', 'sid' => 'ss1', 'host' => 'localhost', 'op' => 'Amina', 'reason' => 'Printer will not connect', 'iat' => time(), 'exp' => time() + 120, 'until' => time() + 1800];
        ksort($p);
        $j = json_encode($p);

        return LicenseVerifier::b64($j).'.'.LicenseVerifier::b64(sodium_crypto_sign_detached($j, $secret ?? $this->secret));
    }

    private function enter(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->get('/support/enter?t='.urlencode($this->token($over)));
    }

    public function test_a_valid_link_signs_the_operator_in_read_only_and_records_it(): void
    {
        $this->enter()->assertRedirect('/');
        $u = User::where('email', SupportAccess::EMAIL)->first();
        $this->assertSame('support', $u->role);
        $this->assertAuthenticatedAs($u);
        $this->assertSame('Amina', SupportAccess::window()['op']);
        $a = AuditEntry::where('action', 'support.enter')->first();
        $this->assertSame('Printer will not connect', $a->reason);
        $this->assertSame($u->id, $a->actor_user_id);
    }

    public function test_the_banner_shows_who_why_and_until_when(): void
    {
        $this->enter();
        $this->get('/')->assertOk()->assertSee('MensaOS support (Amina)')->assertSee('Printer will not connect');
    }

    public function test_a_link_works_once(): void
    {
        $this->enter()->assertRedirect('/');
        auth()->logout();
        $this->enter()->assertRedirect('/login')->assertSessionHasErrors('email');
    }

    public function test_bad_links_are_refused(): void
    {
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        foreach ([
            $this->token([], $other), $this->token(['typ' => 'license']), $this->token(['host' => 'other.example']), $this->token(['exp' => time() - 5, 'sid' => 'a']),
            $this->token(['until' => time() - 5, 'sid' => 'b']), 'garbage', '',
        ] as $t) {
            $this->get('/support/enter?t='.urlencode($t))->assertRedirect('/login');
            $this->assertGuest();
        }
        $this->assertNull(User::where('email', SupportAccess::EMAIL)->first());
    }

    public function test_the_window_is_capped_at_two_hours(): void
    {
        $this->enter(['until' => time() + 86400]);
        $this->assertLessThanOrEqual(time() + 7200, SupportAccess::window()['until']);
    }

    public function test_support_can_look_but_not_change_or_see_sales_staff_or_money(): void
    {
        $this->enter();
        $this->get('/')->assertOk();
        $this->post('/users', ['name' => 'x'])->assertForbidden();
        $this->get('/users')->assertForbidden();
        $this->get('/finance/accounts')->assertForbidden();
        $this->get(route('hr.index'))->assertForbidden();
    }

    public function test_every_page_viewed_is_recorded(): void
    {
        $this->enter();
        $this->get('/');
        $this->assertTrue(AuditEntry::where('action', 'support.view')->where('after_json->path', '/')->exists());
    }

    public function test_after_the_window_the_next_request_signs_out_and_closes_it(): void
    {
        $this->enter();
        Setting::put('support_window', ['sid' => 'ss1', 'op' => 'Amina', 'reason' => 'x', 'until' => time() - 1, 'started' => time() - 900]);
        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertFalse((bool) User::where('email', SupportAccess::EMAIL)->value('is_active'));
        $this->assertTrue(AuditEntry::where('action', 'support.expired')->exists());
    }

    public function test_the_sweep_closes_an_expired_window_and_ignores_an_open_one(): void
    {
        $this->enter();
        auth()->logout();
        $this->artisan('support:sweep')->assertSuccessful();
        $this->assertNotNull(SupportAccess::window(), 'still open');
        Setting::put('support_window', ['sid' => 'ss1', 'op' => 'A', 'reason' => 'x', 'until' => time() - 1, 'started' => 1]);
        $this->artisan('support:sweep')->assertSuccessful();
        $this->assertFalse((bool) User::where('email', SupportAccess::EMAIL)->value('is_active'));
    }

    public function test_the_customer_owner_can_end_it_and_support_is_locked_out(): void
    {
        $this->enter();
        auth()->logout();
        $owner = $this->user('owner');
        $this->actingAs($owner)->post('/support/end')->assertRedirect();
        $this->assertNull(SupportAccess::window());
        $this->assertFalse((bool) User::where('email', SupportAccess::EMAIL)->value('is_active'));
        $this->assertTrue(AuditEntry::where('action', 'support.end')->where('actor_user_id', $owner->id)->exists());
    }

    public function test_only_an_owner_may_end_it(): void
    {
        $this->actingAs($this->user('manager'))->post('/support/end')->assertForbidden();
    }

    public function test_the_support_user_is_hidden_and_cannot_be_made_by_hand(): void
    {
        $this->enter();
        auth()->logout();
        $owner = $this->user('owner');
        $sup = User::where('email', SupportAccess::EMAIL)->first();
        $this->actingAs($owner)->get('/users')->assertOk()->assertDontSee(SupportAccess::EMAIL);
        $this->get("/users/{$sup->id}/edit")->assertNotFound();
        $this->post('/users', ['name' => 'Sneaky', 'email' => 'x@y.com', 'password' => 'longenoughpass1', 'role' => 'support'])->assertSessionHasErrors('role');
    }

    public function test_the_support_role_has_no_sensitive_permissions(): void
    {
        $perms = config('backoffice.roles.support');
        foreach ($perms as $p) {
            $this->assertStringEndsWith('.view', $p);
        }
        foreach (['sales.view', 'hr.view', 'payroll.view', 'finance.view', 'customers.view'] as $p) {
            $this->assertNotContains($p, $perms);
        }
    }
}
