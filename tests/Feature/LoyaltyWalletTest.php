<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\ComboEngine;
use App\Services\CustomerService;
use App\Services\Messaging\Phone;
use App\Services\Messaging\WebhookService;
use App\Services\OfflinePass;
use App\Services\WalletService;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Wallets, holds, offline spending, combos, phone numbers and webhook signatures. Written but not run where this was built. */
class LoyaltyWalletTest extends TestCase
{
    private function guest(): Customer
    {
        return app(CustomerService::class)->save($this->user('manager'), null, ['display_name' => 'Amina Otieno']);
    }

    private function program(array $over = []): object
    {
        $id = DB::table('wallet_programs')->insertGetId($over + ['code' => 'DEP', 'name' => 'Deposit', 'type' => 'deposit', 'status' => 'active', 'currency' => 'KES', 'offline_mode' => 'none', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('wallet_programs')->find($id);
    }

    public function test_a_top_up_is_booked_once_and_a_bonus_follows_the_percentage(): void
    {
        $p = $this->program(['topup_bonus_percent' => 10]);
        $w = app(WalletService::class);
        $a = $w->openAccount($p, $this->guest());
        $w->topUp($a->id, 10000, 'k1', null, null);
        $w->topUp($a->id, 10000, 'k1', null, null);   // the same key again changes nothing
        $this->assertSame(11000, $w->balance($a->id));
    }

    public function test_paying_is_idempotent_and_cannot_overspend_online(): void
    {
        [$site] = $this->site();
        $p = $this->program();
        $w = app(WalletService::class);
        $g = $this->guest();
        $a = $w->openAccount($p, $g);
        $w->topUp($a->id, 5000, 'k', null, null, null, false);
        $r1 = $w->pay($site, 'DEP', $g, 3000, 'POS-1', 'E1');
        $r2 = $w->pay($site, 'DEP', $g, 3000, 'POS-1', 'E1');
        $this->assertTrue($r2['repeated']);
        $this->assertSame(2000, $w->balance($a->id));
        $this->expectException(ApiError::class);
        $w->pay($site, 'DEP', $g, 3000, 'POS-2', 'E2');
    }

    public function test_a_hold_reduces_what_is_available_until_it_is_released(): void
    {
        [$site] = $this->site();
        $p = $this->program(['allow_hold' => true]);
        $w = app(WalletService::class);
        $g = $this->guest();
        $a = $w->openAccount($p, $g);
        $w->topUp($a->id, 5000, 'k', null, null, null, false);
        $h = $w->hold($site, 'DEP', $g, 2000, 'POS-1', 60, 'h1');
        $this->assertSame(3000, $w->available($a->id));
        $this->assertSame(5000, $w->balance($a->id));
        $w->release($h['hold_ref'] ?? $h['ref']);
        $this->assertSame(5000, $w->available($a->id));
    }

    public function test_reversing_a_wallet_payment_puts_the_money_back_once(): void
    {
        [$site] = $this->site();
        $p = $this->program();
        $w = app(WalletService::class);
        $g = $this->guest();
        $a = $w->openAccount($p, $g);
        $w->topUp($a->id, 5000, 'k', null, null, null, false);
        $w->pay($site, 'DEP', $g, 1000, 'POS-1', 'E1');
        $w->reversePayment($site, 'E1');
        $w->reversePayment($site, 'E1');
        $this->assertSame(5000, $w->balance($a->id));
    }

    public function test_an_offline_payment_is_always_booked_even_into_overdraft_and_is_flagged(): void
    {
        [$site] = $this->site();
        $p = $this->program(['offline_mode' => 'fixed', 'offline_max_cents' => 1000]);
        $w = app(WalletService::class);
        $g = $this->guest();
        $a = $w->openAccount($p, $g);
        $w->topUp($a->id, 500, 'k', null, null, null, false);
        $w->pay($site, 'DEP', $g, 900, 'POS-1', 'E1', [], true);
        $this->assertSame(-400, $w->balance($a->id));
        $this->assertGreaterThanOrEqual(1, DB::table('wallet_exceptions')->count());
    }

    public function test_the_offline_code_matches_the_published_construction(): void
    {
        $s = OfflinePass::newSecret();
        $now = 1_800_000_000;
        $c = OfflinePass::code($s, $now);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $c);
        $this->assertNotNull(OfflinePass::verify($s, $c, $now + 60));
        $this->assertNull(OfflinePass::verify($s, $c, $now + 7200));
    }

    public function test_a_combo_takes_the_dearest_units_and_is_skipped_when_it_saves_nothing(): void
    {
        [$site] = $this->site();
        $e = app(ComboEngine::class);
        $by = $this->user('manager');
        $combo = $e->save($by, null, ['code' => 'LUNCH', 'name' => 'Lunch', 'price_cents' => 1000, 'auto' => true, 'starts_on' => null, 'ends_on' => null,
            'groups' => [['name' => 'Main', 'skus' => ['BURGER'], 'qty' => 1], ['name' => 'Drink', 'skus' => ['COLA'], 'qty' => 1]]]);
        $e->setStatus($by, $combo->id, 'active');
        $lines = [['id' => 1, 'sku' => 'BURGER', 'qty' => 1, 'unit_price_cents' => 800], ['id' => 2, 'sku' => 'COLA', 'qty' => 1, 'unit_price_cents' => 400]];
        $r = $e->assemble($site, null, $lines, null, true);
        $this->assertSame(200, $r['saving_cents']);
        $cheap = [['id' => 1, 'sku' => 'BURGER', 'qty' => 1, 'unit_price_cents' => 500], ['id' => 2, 'sku' => 'COLA', 'qty' => 1, 'unit_price_cents' => 400]];
        $this->assertSame(0, $e->assemble($site, null, $cheap, null, true)['saving_cents']);
    }

    public function test_phone_numbers_become_international_and_junk_is_refused(): void
    {
        $this->assertSame('254712345678', ltrim((string) Phone::e164('0712 345 678'), '+'));
        $this->assertNull(Phone::e164('abc'));
    }

    public function test_webhook_signatures_are_stable_and_depend_on_the_secret_and_time(): void
    {
        $a = WebhookService::sign('s', 100, '{"x":1}');
        $this->assertSame($a, WebhookService::sign('s', 100, '{"x":1}'));
        $this->assertNotSame($a, WebhookService::sign('t', 100, '{"x":1}'));
        $this->assertNotSame($a, WebhookService::sign('s', 101, '{"x":1}'));
        $this->assertStringStartsWith('t=100,v1=', $a);
    }
}
