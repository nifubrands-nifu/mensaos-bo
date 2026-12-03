<?php

namespace Tests\Feature;

use App\Models\ActivationCode;
use App\Models\Site;
use App\Models\Terminal;
use Tests\TestCase;

class ActivationTest extends TestCase
{
    public function test_code_is_exchanged_once_for_a_working_token(): void
    {
        [$site, $old] = $this->site();
        $code = ActivationCode::issue($site, null);
        $res = $this->postJson('/api/v1/activate', ['code' => strtolower($code), 'terminal' => 'FRONT-1'])->assertOk()->assertJsonPath('site.code', 'MAIN');
        $token = $res->json('token');
        $this->assertStringStartsWith('bo_', $token);
        $this->assertDatabaseHas('terminals', ['site_id' => $site->id, 'code' => 'FRONT-1']);
        // the new token works, the old one does not
        $this->withToken($token)->getJson('/api/v1/sync/config?have=0')->assertOk();
        $this->withToken($old)->getJson('/api/v1/sync/config?have=0')->assertStatus(401);
        // a code works once
        $this->postJson('/api/v1/activate', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'BAD_CODE');
    }

    public function test_the_sync_code_carries_the_address_and_the_one_time_key(): void
    {
        [$site] = $this->site();
        $code = ActivationCode::issue($site, null);
        $sync = ActivationCode::syncCode('https://bo.example.com/', $code, $site->code);
        $this->assertStringStartsWith('MOS1-', $sync);
        $this->assertDoesNotMatchRegularExpression('/[+\/=\s]/', $sync);                  // safe to paste anywhere
        $d = json_decode(base64_decode(strtr(substr($sync, 5), '-_', '+/')), true);
        $this->assertSame(['u' => 'https://bo.example.com', 'c' => $code, 's' => $site->code], $d);
        $this->postJson('/api/v1/activate', ['code' => $d['c'], 'terminal' => 'FRONT-1'])->assertOk();
    }

    public function test_the_sites_page_hands_out_the_sync_code(): void
    {
        [$site] = $this->site();
        $u = $this->user('owner');
        $this->actingAs($u)->post(route('sites.activation', $site))->assertRedirect(route('sites.index'));
        $page = $this->actingAs($u)->get(route('sites.index'));
        $page->assertOk()->assertSee('Sync code for')->assertSee('MOS1-', false);
    }

    public function test_expired_wrong_and_withdrawn_codes_are_refused(): void
    {
        [$site] = $this->site();
        $code = ActivationCode::issue($site, null);
        ActivationCode::query()->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/activate', ['code' => $code])->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
        $this->postJson('/api/v1/activate', ['code' => 'AAAA-BBBB-CCCC'])->assertStatus(422)->assertJsonPath('code', 'BAD_CODE');
        $first = ActivationCode::issue($site, null);
        ActivationCode::issue($site, null);              // a newer code withdraws the older unused one
        $this->postJson('/api/v1/activate', ['code' => $first])->assertStatus(422)->assertJsonPath('code', 'BAD_CODE');
    }

    public function test_switched_off_site_cannot_activate_and_code_is_stored_hashed(): void
    {
        [$site] = $this->site();
        $code = ActivationCode::issue($site, null);
        $this->assertSame(0, ActivationCode::where('code_hash', str_replace('-', '', $code))->count());
        $site->update(['is_active' => false]);
        $this->postJson('/api/v1/activate', ['code' => $code])->assertStatus(403)->assertJsonPath('code', 'SITE_INACTIVE');
        $this->assertSame(0, Terminal::count());
    }

    public function test_manager_can_issue_a_code_from_the_sites_page(): void
    {
        [$site] = $this->site();
        $this->actingAs($this->user('owner'))->post(route('sites.activation', $site))->assertRedirect(route('sites.index'))->assertSessionHas('activation');
        $this->assertSame(1, ActivationCode::count());
    }

    public function test_a_promoted_backup_takes_the_site_over_and_the_old_main_till_is_refused(): void
    {
        [$site, $token] = $this->site();
        $this->withToken($token)->withHeader('X-Primary-Epoch', '1')->getJson('/api/v1/sync/config?have=0&terminal=A')->assertOk();
        // the backup till is promoted: epoch 2
        $this->withToken($token)->withHeader('X-Primary-Epoch', '2')->getJson('/api/v1/sync/config?have=0&terminal=B')->assertOk();
        $this->assertSame(2, $site->fresh()->primary_epoch);
        $this->assertDatabaseHas('audit_log', ['action' => 'site.primary_changed']);
        // the old main till comes back online with epoch 1 (or an old app without the header)
        $this->withToken($token)->withHeader('X-Primary-Epoch', '1')->getJson('/api/v1/sync/config?have=0&terminal=A')->assertStatus(409)->assertJsonPath('code', 'STALE_PRIMARY');
        $this->withToken($token)->getJson('/api/v1/sync/config?have=0')->assertStatus(409)->assertJsonPath('code', 'STALE_PRIMARY');
        $this->withToken($token)->postJson('/api/v1/sync/events', ['terminal' => 'A', 'events' => []])->assertStatus(409);
        $this->withToken($token)->withHeader('X-Primary-Epoch', '2')->getJson('/api/v1/sync/config?have=0&terminal=B')->assertOk();
    }
}
