<?php

namespace Tests\Feature;

use App\Mail\MemberCodeMail;
use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerRequest;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Voucher;
use App\Services\CustomerService;
use App\Services\LoyaltyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The customer loyalty app: emailed-code sign-in, sign-up, what a member sees and changes. */
class MemberAppApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['backoffice.member.enabled' => true, 'app.name' => 'Cafe Test']);
        Mail::fake();
    }

    private function code(string $email, ?string $name = null): string
    {
        $this->postJson('/api/v1/app/member/auth/code', ['email' => $email, 'name' => $name])->assertOk();
        $code = null;
        Mail::assertSent(MemberCodeMail::class, function ($m) use (&$code, $email) {
            if ($m->hasTo(strtolower($email))) {
                $code = $m->code;
            }

            return true;
        });

        return (string) $code;
    }

    private function signIn(string $email, ?string $name = null, bool $marketing = false): string
    {
        return $this->postJson('/api/v1/app/member/auth/verify', ['email' => $email, 'code' => $this->code($email, $name), 'marketing' => $marketing, 'device_name' => 'Pixel'])->assertOk()->json('token');
    }

    private function member(string $email = 'amina@example.com', int $points = 0): Customer
    {
        $manager = $this->user('manager');
        $svc = app(CustomerService::class);
        $c = $svc->save($manager, null, ['display_name' => 'Amina Otieno']);
        $svc->addContact($manager, $c, ['kind' => 'email', 'value' => $email]);
        $a = app(LoyaltyService::class)->enroll($manager, $c);
        if ($points) {
            LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'earn', 'points' => $points, 'reason' => 'internal note: till 3']);
        }

        return $c;
    }

    private function rule(): void
    {
        app(LoyaltyService::class)->saveRule($this->user('manager'), now()->toDateString(), ['earn_unit' => '10', 'points_per_unit' => 1, 'redeem_value' => '0.50', 'expiry_months' => 12, 'min_redeem_points' => 5, 'tiers' => "Silver,100,150\nGold,500,200", 'reason' => 'Launch']);
    }

    public function test_it_is_off_until_switched_on(): void
    {
        config(['backoffice.member.enabled' => false]);
        $this->postJson('/api/v1/app/member/auth/code', ['email' => 'a@b.com'])->assertStatus(404)->assertJsonPath('code', 'NOT_ENABLED');
        $this->getJson('/api/v1/app/member/me')->assertStatus(404);
    }

    public function test_a_known_member_signs_in_with_the_emailed_code(): void
    {
        $c = $this->member();
        $t = $this->signIn('Amina@Example.com');
        $this->assertStringStartsWith('mt_', $t);
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertOk()->assertJsonPath('me.name', 'Amina Otieno')->assertJsonPath('me.number', $c->number)->assertJsonPath('me.business', 'Cafe Test');
        $this->assertSame(1, Customer::count(), 'no duplicate customer');
    }

    public function test_asking_for_a_code_looks_the_same_for_unknown_addresses_when_signup_is_closed(): void
    {
        config(['backoffice.member.allow_signup' => false]);
        $a = $this->postJson('/api/v1/app/member/auth/code', ['email' => 'nobody@example.com'])->assertOk()->json();
        $this->member('known@example.com');
        $b = $this->postJson('/api/v1/app/member/auth/code', ['email' => 'known@example.com'])->assertOk()->json();
        $this->assertSame($a, $b);
        Mail::assertSent(MemberCodeMail::class, 1);
    }

    public function test_a_new_person_is_signed_up_enrolled_and_consent_recorded(): void
    {
        $t = $this->signIn('new@example.com', 'Wanjiru K', true);
        $c = Customer::where('display_name', 'Wanjiru K')->first();
        $this->assertSame('web', $c->source);
        $this->assertStringStartsWith('CUS-', $c->number);
        $this->assertTrue(LoyaltyAccount::where('customer_id', $c->id)->exists());
        $this->assertTrue(CustomerContact::where('customer_id', $c->id)->where('normalized', 'new@example.com')->exists());
        $this->assertTrue(ConsentRecord::where('customer_id', $c->id)->where('purpose', 'marketing')->where('granted', true)->exists());
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertJsonPath('me.marketing_email', true);
    }

    public function test_marketing_defaults_to_no(): void
    {
        $t = $this->signIn('quiet@example.com', 'Quiet');
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertJsonPath('me.marketing_email', false);
    }

    public function test_a_wrong_code_fails_and_five_wrong_tries_burn_the_code(): void
    {
        $this->member();
        $good = $this->code('amina@example.com');
        $wrong = $good === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/app/member/auth/verify', ['email' => 'amina@example.com', 'code' => $wrong])->assertStatus(422)->assertJsonPath('code', 'CODE_INVALID');
        }
        $this->postJson('/api/v1/app/member/auth/verify', ['email' => 'amina@example.com', 'code' => $good])->assertStatus(422);
    }

    public function test_a_code_works_once_and_expires(): void
    {
        $this->member();
        $code = $this->code('amina@example.com');
        $this->postJson('/api/v1/app/member/auth/verify', ['email' => 'amina@example.com', 'code' => $code])->assertOk();
        $this->postJson('/api/v1/app/member/auth/verify', ['email' => 'amina@example.com', 'code' => $code])->assertStatus(422);
        Mail::fake();
        $code2 = $this->code('amina@example.com');
        DB::table('member_codes')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/app/member/auth/verify', ['email' => 'amina@example.com', 'code' => $code2])->assertStatus(422);
    }

    public function test_codes_are_rate_limited_per_address(): void
    {
        $this->member();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/app/member/auth/code', ['email' => 'amina@example.com'])->assertOk();
        }
        Mail::assertSent(MemberCodeMail::class, 3);
    }

    public function test_the_code_is_not_stored_in_clear(): void
    {
        $this->member();
        $code = $this->code('amina@example.com');
        $row = DB::table('member_codes')->first();
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(64, strlen($row->code_hash));
        foreach ((array) $row as $v) {
            $this->assertNotSame($code, (string) $v);
        }
    }

    public function test_points_tier_and_next_tier(): void
    {
        $this->rule();
        $this->member('amina@example.com', 120);
        $t = $this->signIn('amina@example.com');
        $me = $this->withToken($t)->getJson('/api/v1/app/member/me')->assertOk()->json('me');
        $this->assertSame(120, $me['points']);
        $this->assertSame('Silver', $me['tier']);
        $this->assertSame(['name' => 'Gold', 'points_needed' => 380], $me['next_tier']);
        $this->assertSame(6000, $me['worth_cents']);
    }

    public function test_history_hides_internal_reasons_and_pages(): void
    {
        $c = $this->member('amina@example.com', 50);
        $a = LoyaltyAccount::where('customer_id', $c->id)->first();
        foreach (range(1, 35) as $i) {
            LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'adjust', 'points' => 1, 'reason' => 'internal note: staff goodwill']);
        }
        $t = $this->signIn('amina@example.com');
        $r = $this->withToken($t)->getJson('/api/v1/app/member/history')->assertOk();
        $this->assertCount(30, $r->json('items'));
        $this->assertNotNull($r->json('next'));
        $this->assertStringNotContainsString('internal note', $r->getContent());
        $r2 = $this->withToken($t)->getJson('/api/v1/app/member/history?before='.$r->json('next'))->assertOk();
        $this->assertCount(6, $r2->json('items'));
        $this->assertNull($r2->json('next'));
    }

    public function test_only_my_usable_vouchers_are_listed(): void
    {
        $c = $this->member();
        $other = $this->member('other@example.com');
        $base = ['kind' => 'amount', 'value_cents' => 5000, 'max_uses' => 1, 'uses' => 0, 'status' => 'issued'];
        Voucher::create(array_merge($base, ['code' => 'MINE1', 'customer_id' => $c->id, 'valid_to' => now()->addDays(10)->toDateString()]));
        Voucher::create(array_merge($base, ['code' => 'USED', 'customer_id' => $c->id, 'uses' => 1]));
        Voucher::create(array_merge($base, ['code' => 'OLD', 'customer_id' => $c->id, 'valid_to' => now()->subDay()->toDateString()]));
        Voucher::create(array_merge($base, ['code' => 'VOID', 'customer_id' => $c->id, 'status' => 'void']));
        Voucher::create(array_merge($base, ['code' => 'THEIRS', 'customer_id' => $other->id]));
        Voucher::create(array_merge($base, ['code' => 'ANYONE', 'customer_id' => null]));
        $t = $this->signIn('amina@example.com');
        $codes = collect($this->withToken($t)->getJson('/api/v1/app/member/vouchers')->assertOk()->json('vouchers'))->pluck('code')->all();
        $this->assertSame(['MINE1'], $codes);
    }

    public function test_a_member_can_rename_and_change_marketing_consent(): void
    {
        $c = $this->member();
        $t = $this->signIn('amina@example.com');
        $this->withToken($t)->patchJson('/api/v1/app/member/me', ['name' => 'Amina O.', 'marketing_email' => true])->assertOk()->assertJsonPath('me.name', 'Amina O.')->assertJsonPath('me.marketing_email', true);
        $this->withToken($t)->patchJson('/api/v1/app/member/me', ['marketing_email' => false])->assertOk()->assertJsonPath('me.marketing_email', false);
        $this->assertSame(2, ConsentRecord::where('customer_id', $c->id)->where('source', 'web')->count(), 'each answer is a new row, nothing overwritten');
        $this->withToken($t)->patchJson('/api/v1/app/member/me', ['name' => str_repeat('x', 200)])->assertStatus(422);
    }

    public function test_a_data_request_is_queued_for_staff_once(): void
    {
        $c = $this->member();
        $t = $this->signIn('amina@example.com');
        $this->withToken($t)->postJson('/api/v1/app/member/requests', ['kind' => 'erasure'])->assertOk()->assertJsonPath('request.status', 'open');
        $this->withToken($t)->postJson('/api/v1/app/member/requests', ['kind' => 'erasure'])->assertOk();
        $this->assertSame(1, CustomerRequest::where('customer_id', $c->id)->where('kind', 'erasure')->count());
        $this->assertSame('open', Customer::find($c->id)->status === 'active' ? 'open' : 'changed', 'nothing is erased by itself');
        $this->withToken($t)->postJson('/api/v1/app/member/requests', ['kind' => 'delete-all'])->assertStatus(422);
    }

    public function test_sign_out_revokes_the_token(): void
    {
        $this->member();
        $t = $this->signIn('amina@example.com');
        $this->withToken($t)->postJson('/api/v1/app/member/auth/logout')->assertOk();
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertStatus(401);
    }

    public function test_tokens_for_other_apps_and_garbage_do_not_work(): void
    {
        $this->getJson('/api/v1/app/member/me')->assertStatus(401);
        $this->withToken('ut_'.str_repeat('a', 48))->getJson('/api/v1/app/member/me')->assertStatus(401);
        $this->withToken('mt_nonsense')->getJson('/api/v1/app/member/me')->assertStatus(401);
    }

    public function test_a_member_token_is_not_a_staff_token(): void
    {
        $this->member();
        $t = $this->signIn('amina@example.com');
        $this->withToken($t)->getJson('/api/v1/app/owner/summary')->assertStatus(401);
        $this->withToken($t)->getJson('/api/v1/app/stock/sites')->assertStatus(401);
    }

    public function test_a_suspended_member_still_sees_the_account_but_a_closed_one_is_out(): void
    {
        $c = $this->member();
        $t = $this->signIn('amina@example.com');
        LoyaltyAccount::where('customer_id', $c->id)->update(['status' => 'suspended']);
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertOk()->assertJsonPath('me.status', 'suspended');
        LoyaltyAccount::where('customer_id', $c->id)->update(['status' => 'closed']);
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertStatus(403)->assertJsonPath('code', 'CLOSED');
    }

    public function test_a_merged_customer_signs_in_as_the_survivor(): void
    {
        $a = $this->member('amina@example.com', 10);
        $b = app(CustomerService::class)->save($this->user('manager'), null, ['display_name' => 'Amina Dup']);
        app(CustomerService::class)->addContact($this->user('manager'), $b, ['kind' => 'email', 'value' => 'dup@example.com']);
        app(CustomerService::class)->merge($this->user('owner'), $a->id, $b->id, 'same person');
        $t = $this->signIn('dup@example.com');
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertOk()->assertJsonPath('me.number', $a->number);
    }

    public function test_an_erased_customer_cannot_sign_in(): void
    {
        $c = $this->member();
        $t = $this->signIn('amina@example.com');
        app(CustomerService::class)->erase($this->user('owner'), $c->fresh(), 'asked');
        $this->withToken($t)->getJson('/api/v1/app/member/me')->assertStatus(401);
    }
}
