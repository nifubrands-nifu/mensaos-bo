<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Currency;
use App\Models\FxRate;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Services\FxService;
use App\Support\ApiError;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 16b: currencies, approved exchange rates, and the rate snapshot taken on each sale. */
class ExchangeRateTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function svc(): FxService
    {
        return app(FxService::class);
    }

    private function setup_currencies(string $reporting = 'KES'): void
    {
        $o = $this->user('owner');
        foreach ([['KES', 'Kenya shilling', 'KSh', 2], ['USD', 'US dollar', '$', 2], ['EUR', 'Euro', '€', 2], ['JPY', 'Yen', '¥', 0]] as [$c, $n, $s, $m]) {
            $this->svc()->saveCurrency($o, ['code' => $c, 'name' => $n, 'symbol' => $s, 'minor_units' => $m, 'is_active' => true]);
        }
        $this->svc()->setReporting($o, $reporting, 'Head office reports in this currency');
    }

    /** A time entered the way the form does, in the rate time zone. */
    private function local(Carbon $t): string
    {
        return $t->copy()->setTimezone('Africa/Nairobi')->format('Y-m-d H:i');
    }

    private function ago(int $days, int $hours = 0): Carbon
    {
        return now()->startOfMinute()->subDays($days)->subHours($hours);
    }

    private function rate(string $base, string $quote, string $rate, Carbon $from, ?Carbon $to = null, string $kind = 'reference', ?string $note = null, bool $approve = true): FxRate
    {
        $r = $this->svc()->propose($this->user('manager'), $base, $quote, $rate, $kind, $this->local($from), $to ? $this->local($to) : null, $note);

        return $approve ? $this->svc()->act($this->user('accountant'), $r, 'approve') : $r;
    }

    private function close(string $token, int $order, Carbon $at, int $total = 10000, string $cur = 'USD', array $extra = []): void
    {
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [['event_id' => 'order.closed:'.$order.':'.$total, 'type' => 'order.closed', 'occurred_at' => $at->toIso8601String(),
            'payload' => ['order_id' => $order, 'closed_at' => $at->toIso8601String(), 'total_cents' => $total, 'tax_cents' => 1600, 'currency' => $cur] + $extra]]], $this->bearer($token))->assertOk();
    }

    private function sale(Site $site, int $order): Sale
    {
        return Sale::where('site_id', $site->id)->where('pos_order_id', $order)->firstOrFail();
    }

    // ------------------------------------------------------------ arithmetic

    public function test_conversion_is_exact_and_follows_the_rounding_rule(): void
    {
        // 0.05 USD at 129.5 = 6.475 KES: the half cent decides the rule.
        $this->assertSame(648, FxService::convertCents(5, 2, 2, 12950000000, false, 'half_up'));
        $this->assertSame(648, FxService::convertCents(5, 2, 2, 12950000000, false, 'half_even'));   // 647.5 -> 648 (even)
        $this->assertSame(647, FxService::convertCents(5, 2, 2, 12950000000, false, 'down'));
        $this->assertSame(645, FxService::convertCents(5, 2, 2, 12900000000, false, 'half_even'));   // 6.45 exactly
        $this->assertSame(1295000, FxService::convertCents(10000, 2, 2, 12950000000, false));
        // an exact tie at .5 goes to the even neighbour for half_even and up for half_up
        $this->assertSame(2, FxService::convertCents(1, 0, 0, 150000000, false, 'half_even'));        // 1.5 -> 2
        $this->assertSame(2, FxService::convertCents(5, 0, 0, 50000000, false, 'half_even'));         // 2.5 -> 2
        $this->assertSame(3, FxService::convertCents(5, 0, 0, 50000000, false, 'half_up'));           // 2.5 -> 3
        $this->assertSame(2, FxService::convertCents(5, 0, 0, 50000000, false, 'down'));
        // different decimal places: 1000 yen (0 dp) at 0.85 KES = 850.00 KES = 85000 cents
        $this->assertSame(85000, FxService::convertCents(1000, 0, 2, 85000000, false));
        // and back: 85000 cents at 0.85 quoted the other way = 1000 yen
        $this->assertSame(1000, FxService::convertCents(85000, 2, 0, 85000000, true));
        // an inverse rate divides: 12950 KES cents at (1 USD = 129.5 KES) is 100 cents of USD
        $this->assertSame(10000, FxService::convertCents(1295000, 2, 2, 12950000000, true));
        $this->assertSame(0, FxService::convertCents(0, 2, 2, 12950000000, false));
        $this->assertSame(-1295000, FxService::convertCents(-10000, 2, 2, 12950000000, false));     // refunds convert symmetrically
        // large amounts do not lose digits: 9,999,999,999.99 at 99999.99999999
        $this->assertSame(99999999999890000, FxService::convertCents(999999999999, 2, 2, 9999999999999, false, 'down'));
    }

    public function test_a_rate_must_be_a_clean_positive_number(): void
    {
        $this->assertSame(12950000000, FxService::parseRate('129.5'));
        $this->assertSame(12950000000, FxService::parseRate('129.50'));
        $this->assertSame(1, FxService::parseRate('0.00000001'));
        foreach (['0', '0.0', '-1', 'abc', '', '1.123456789', '100000', '1e3', '12,34,5x'] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => FxService::parseRate($bad)), "\"$bad\" should be refused");
        }
        $this->assertSame('129.50', FxService::showRate(12950000000));
        $this->assertSame('0.00000001', FxService::showRate(1));
    }

    // ------------------------------------------------------------ currencies and settings

    public function test_currencies_are_validated_and_only_finance_staff_may_change_them(): void
    {
        $m = $this->user('manager');
        $ok = fn (array $o = []) => $this->svc()->saveCurrency($m, $o + ['code' => 'GBP', 'name' => 'Pound', 'symbol' => '£', 'minor_units' => 2, 'is_active' => true]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->saveCurrency($this->user('viewer'), ['code' => 'GBP', 'name' => 'Pound', 'symbol' => '£', 'minor_units' => 2])));
        foreach ([['code' => 'GB'], ['code' => 'gbpx'], ['code' => '123'], ['name' => ' '], ['symbol' => ''], ['minor_units' => 5], ['minor_units' => -1], ['minor_units' => '1.5'], ['minor_units' => 'x']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $ok($bad)), json_encode($bad));
        }
        $this->assertSame('OK', $this->code(fn () => $ok(['code' => 'gbp'])));
        $this->assertSame('GBP', Currency::first()->code);                          // upper-cased
        $this->assertSame(1, AuditEntry::where('action', 'currency.create')->count());
    }

    public function test_a_currency_in_use_keeps_its_decimal_places_and_the_reporting_currency_stays_active(): void
    {
        $this->setup_currencies();
        $o = $this->user('owner');
        $this->rate('USD', 'KES', '129.5', $this->ago(2));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->saveCurrency($o, ['code' => 'USD', 'name' => 'US dollar', 'symbol' => '$', 'minor_units' => 3, 'is_active' => true])));
        $this->assertSame('OK', $this->code(fn () => $this->svc()->saveCurrency($o, ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => 'US$', 'minor_units' => 2, 'is_active' => true])));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->saveCurrency($o, ['code' => 'KES', 'name' => 'Kenya shilling', 'symbol' => 'KSh', 'minor_units' => 2, 'is_active' => false])));
    }

    public function test_the_reporting_currency_needs_an_approver_a_reason_and_an_active_currency(): void
    {
        $this->setup_currencies('KES');
        $acc = $this->user('accountant');
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->setReporting($this->user('manager'), 'USD', 'x')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->setReporting($acc, 'USD', ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->setReporting($acc, 'ZZZ', 'x')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->setReporting($acc, 'KES', 'same')));
        $this->svc()->setReporting($acc, 'USD', 'Group reports in dollars');
        $this->assertSame('USD', FxService::reporting());
        $a = AuditEntry::where('action', 'fx.reporting_currency')->latest('id')->first();
        $this->assertSame('Group reports in dollars', $a->reason);
        $this->assertSame('KES', $a->before_json['value']);
    }

    public function test_the_rules_are_validated_and_audited(): void
    {
        $this->setup_currencies();
        $acc = $this->user('accountant');
        $good = ['fx_rounding' => 'half_even', 'fx_rate_kind' => 'sell', 'fx_max_move_pct' => 10, 'fx_timezone' => 'Europe/London'];
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->saveSettings($this->user('manager'), $good)));
        foreach ([['fx_rounding' => 'up'], ['fx_rate_kind' => 'mid'], ['fx_max_move_pct' => 0], ['fx_max_move_pct' => 101], ['fx_max_move_pct' => 'x'], ['fx_timezone' => 'Mars/Base']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $this->svc()->saveSettings($acc, $bad + $good)), json_encode($bad));
        }
        $this->svc()->saveSettings($acc, $good);
        $this->assertSame('half_even', Setting::get('fx_rounding'));
        $this->assertSame(1, AuditEntry::where('action', 'fx.settings')->count());
    }

    // ------------------------------------------------------------ entering and approving rates

    public function test_a_rate_is_validated_when_entered(): void
    {
        $this->setup_currencies();
        $this->svc()->saveCurrency($this->user('owner'), ['code' => 'GBP', 'name' => 'Pound', 'symbol' => '£', 'minor_units' => 2, 'is_active' => false]);
        $m = $this->user('manager');
        $t = $this->local($this->ago(1));
        $p = fn (array $o = []) => $this->svc()->propose($m, $o['base'] ?? 'USD', $o['quote'] ?? 'KES', $o['rate'] ?? '129.5', $o['kind'] ?? 'reference', $o['at'] ?? $t, $o['to'] ?? null, $o['note'] ?? null);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->propose($this->user('viewer'), 'USD', 'KES', '129.5', 'reference', $t, null, null)));
        foreach ([['base' => 'USD', 'quote' => 'USD'], ['base' => 'XXX'], ['quote' => 'GBP'], ['rate' => '0'], ['rate' => 'x'], ['kind' => 'mid'], ['at' => 'soon'], ['at' => '2026-02-30 10:00'], ['at' => '2026-02-10 25:00'],
            ['at' => $this->local($this->ago(8))], ['at' => $this->local(now()->addDays(400))], ['to' => $this->local($this->ago(2))], ['note' => str_repeat('x', 256)]] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $p($bad)), json_encode($bad));
        }
        $r = $p(['to' => $this->local(now()->addDays(2))]);
        $this->assertSame('pending', $r->status);
        $this->assertSame('manual', $r->source);
        $this->assertSame(12950000000, $r->rate_e8);
        $this->assertSame($this->ago(1)->toIso8601String(), $r->effective_at->copy()->utc()->toIso8601String());   // stored in UTC
        $this->assertSame('INVALID', $this->code(fn () => $p()));                                                      // same pair, kind and start
        $this->assertSame(1, AuditEntry::where('action', 'fx.propose')->count());
    }

    public function test_a_pending_rate_is_not_used_until_someone_else_approves_it(): void
    {
        $this->setup_currencies();
        $acc = $this->user('accountant');
        $mgr = $this->user('manager');
        $r = $this->rate('USD', 'KES', '129.5', $this->ago(2), approve: false);
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()));                                                  // pending is invisible
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->act($mgr, $r, 'approve')));                  // no approval right
        Setting::put('require_second_approver', true);
        $own = $this->svc()->propose($acc, 'USD', 'EUR', '0.9', 'reference', $this->local($this->ago(1)), null, null);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $this->svc()->act($acc, $own, 'approve')));
        Setting::put('require_second_approver', false);
        $this->assertSame('OK', $this->code(fn () => $this->svc()->act($acc, $own, 'approve')));
        Setting::put('require_second_approver', true);
        $this->svc()->act($acc, $r, 'approve');
        $this->assertNotNull($this->svc()->rateAt('USD', 'KES', now()));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->act($acc, $r->fresh(), 'approve')));         // twice
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->act($acc, $r->fresh(), 'reject', 'late')));
        $a = AuditEntry::where('action', 'fx.approve')->latest('id')->first();
        $this->assertSame($acc->id, $a->actor_user_id);
    }

    public function test_rejecting_needs_a_reason_and_withdrawing_is_for_the_author_or_an_approver(): void
    {
        $this->setup_currencies();
        $acc = $this->user('accountant');
        $mgr = $this->user('manager');
        $other = $this->user('manager');
        $r = $this->rate('USD', 'KES', '129.5', $this->ago(2), approve: false);
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->act($acc, $r, 'reject', ' ')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->act($mgr, $r, 'reject', 'wrong')));
        $this->svc()->act($acc, $r, 'reject', 'Source rate is stale');
        $this->assertSame('rejected', $r->fresh()->status);
        $this->assertSame('Source rate is stale', AuditEntry::where('action', 'fx.reject')->first()->reason);
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()));

        $w = $this->svc()->propose($mgr, 'USD', 'KES', '130', 'reference', $this->local($this->ago(1)), null, null);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->act($other, $w, 'withdraw')));              // someone else's rate
        $this->svc()->act($mgr, $w, 'withdraw');
        $this->assertSame('withdrawn', $w->fresh()->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->act($acc, $w->fresh(), 'approve')));
    }

    public function test_a_big_move_needs_a_note_and_a_second_approved_rate_cannot_share_a_start(): void
    {
        $this->setup_currencies();
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $m = $this->user('manager');
        $at = $this->local($this->ago(1));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->propose($m, 'USD', 'KES', '121', 'reference', $at, null, null)));          // +21% > 20%
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->propose($m, 'USD', 'KES', '79', 'reference', $at, null, '')));
        $this->assertSame('OK', $this->code(fn () => $this->svc()->propose($m, 'USD', 'KES', '120', 'reference', $at, null, null)));               // exactly 20% is fine
        $this->assertSame('OK', $this->code(fn () => $this->svc()->propose($m, 'USD', 'KES', '150', 'reference', $this->local($this->ago(0, 2)), null, 'Devaluation announced')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->propose($m, 'USD', 'KES', '120', 'reference', $at, null, null)));          // duplicate start
    }

    // ------------------------------------------------------------ which rate holds

    public function test_the_rate_in_force_changes_at_the_start_and_ends_at_the_expiry(): void
    {
        $this->setup_currencies();
        $a = $this->rate('USD', 'KES', '100', $this->ago(3), $this->ago(1));
        $b = $this->rate('USD', 'KES', '110', $this->ago(1), null, 'reference', 'step up');
        $at = fn (Carbon $t) => $this->svc()->rateAt('USD', 'KES', $t);
        $this->assertNull($at($this->ago(3)->subMinute()));                                       // before the first starts
        $this->assertSame($a->id, $at($this->ago(3))[0]->id);                                     // start is inclusive
        $this->assertSame($a->id, $at($this->ago(1)->subMinute())[0]->id);
        $this->assertSame($b->id, $at($this->ago(1))[0]->id);                                     // a newer rate takes over exactly at its start
        $c = $this->rate('USD', 'KES', '105', $this->ago(0, 6), $this->ago(0, 3), 'reference', 'intraday');
        $this->assertSame($c->id, $at($this->ago(0, 5))[0]->id);
        $this->assertSame($b->id, $at($this->ago(0, 3))[0]->id);                                  // expiry is exclusive, so b holds again
    }

    public function test_an_expired_rate_leaves_a_gap_that_is_not_filled_by_guessing(): void
    {
        $this->setup_currencies();
        $this->rate('USD', 'KES', '100', $this->ago(3), $this->ago(1));
        $this->assertNull($this->svc()->rateAt('USD', 'KES', $this->ago(1)));
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()));
    }

    public function test_a_rate_can_be_used_the_other_way_round_and_by_kind(): void
    {
        $this->setup_currencies();
        $this->rate('USD', 'KES', '129.5', $this->ago(2));
        $this->rate('USD', 'KES', '131', $this->ago(2), null, 'sell');
        [$r, $inv] = $this->svc()->rateAt('KES', 'USD', now());
        $this->assertTrue($inv);
        $this->assertSame('USD', $r->base);
        $this->assertSame(12950000000, $r->rate_e8);                                              // the reference rate by default
        Setting::put('fx_rate_kind', 'sell');
        $this->assertSame(13100000000, $this->svc()->rateAt('USD', 'KES', now())[0]->rate_e8);
        Setting::put('fx_rate_kind', 'buy');
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()));
        $this->assertNull($this->svc()->rateAt('USD', 'EUR', now()));                              // no chaining through a third currency
    }

    public function test_ending_a_rate_needs_an_approver_a_reason_and_a_future_time(): void
    {
        $this->setup_currencies();
        $r = $this->rate('USD', 'KES', '129.5', $this->ago(2));
        $acc = $this->user('accountant');
        $later = $this->local(now()->addDay());
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->expire($this->user('manager'), $r, $later, 'x')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->expire($acc, $r, $later, ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->expire($acc, $r, $this->local($this->ago(1)), 'backdated')));   // never reaches back
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->expire($acc, $r, 'tomorrow', 'x')));
        $this->svc()->expire($acc, $r, $later, 'Source discontinued');
        $this->assertNotNull($this->svc()->rateAt('USD', 'KES', now()));
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()->addDays(2)));
        $p = $this->svc()->propose($this->user('manager'), 'USD', 'EUR', '0.9', 'reference', $this->local($this->ago(1)), null, null);
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->svc()->expire($acc, $p, $later, 'x')));                              // not approved yet
        $this->assertSame('Source discontinued', AuditEntry::where('action', 'fx.expire')->first()->reason);
    }

    // ------------------------------------------------------------ the sale snapshot

    public function test_a_sale_keeps_the_rate_that_held_when_it_closed(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $a = $this->rate('USD', 'KES', '100', $this->ago(3));
        $this->close($token, 1, $this->ago(2));
        $s = $this->sale($site, 1);
        $this->assertSame('bo', $s->fx_status);
        $this->assertSame($a->id, $s->fx_rate_id);
        $this->assertSame('USD', $s->fx_from);
        $this->assertSame('KES', $s->fx_to);
        $this->assertSame(1000000, $s->fx_total_cents);                                            // 100.00 USD x 100 = 10,000.00 KES
        $this->assertSame(160000, $s->fx_tax_cents);
        $this->assertSame(10000, $s->total_cents);                                                 // the sale keeps its own currency amounts

        $this->rate('USD', 'KES', '110', $this->ago(1), null, 'reference', 'step up');            // a later rate...
        $this->svc()->resolveMissing($this->user('manager'), $this->ago(5)->toDateString(), now()->toDateString(), 'tidy up');
        $s = $s->fresh();
        $this->assertSame(1000000, $s->fx_total_cents);                                            // ...never rewrites it
        $this->assertSame($a->id, $s->fx_rate_id);
        $this->close($token, 2, $this->ago(0, 2));                                                 // a new sale takes the new rate
        $this->assertSame(1100000, $this->sale($site, 2)->fx_total_cents);
    }

    public function test_a_repeated_event_keeps_the_snapshot_and_follows_a_corrected_total(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $this->close($token, 1, $this->ago(2));
        $first = $this->sale($site, 1);
        $at = $first->fx_at;
        $this->rate('USD', 'KES', '105', $this->ago(2, 1), null, 'reference', 'backdated step');   // starts before the sale closed
        $this->close($token, 1, $this->ago(2));                                                    // the same event again
        $again = $this->sale($site, 1);
        $this->assertSame($first->fx_rate_id, $again->fx_rate_id);
        $this->assertSame($at->toIso8601String(), $again->fx_at->toIso8601String());
        $this->assertSame(1, Sale::count());
        $this->close($token, 1, $this->ago(2), 20000);                                              // corrected total, new event id
        $c = $this->sale($site, 1);
        $this->assertSame(2000000, $c->fx_total_cents);                                            // old rate x new total
        $this->assertSame($first->fx_rate_id, $c->fx_rate_id);
    }

    public function test_a_sale_in_the_reporting_currency_is_marked_same(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->close($token, 1, $this->ago(1), 5000, 'KES');
        $s = $this->sale($site, 1);
        $this->assertSame('same', $s->fx_status);
        $this->assertSame(5000, $s->fx_total_cents);
        $this->assertNull($s->fx_rate_id);
    }

    public function test_a_sale_with_no_rate_is_flagged_not_guessed(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '100', $this->ago(3), $this->ago(2));
        $this->close($token, 1, $this->ago(1));                                                    // after the rate ended
        $this->close($token, 2, $this->ago(1), 1000, 'XOF');                                       // a currency nobody set up
        foreach ([1, 2] as $n) {
            $s = $this->sale($site, $n);
            $this->assertSame('missing', $s->fx_status);
            $this->assertNull($s->fx_total_cents);
            $this->assertNotEmpty($s->fx_note);
        }
        $this->assertSame(2, Sale::where('status', 'closed')->count());                           // the sale itself was not lost
        $m = $this->svc()->missing($this->user('accountant'));
        $this->assertSame(2, collect($m['missing'])->sum('n'));
        $this->assertEqualsCanonicalizing(['USD', 'XOF'], collect($m['missing'])->pluck('currency')->all());
    }

    public function test_the_till_rate_is_the_fact_of_the_transaction(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $this->close($token, 1, $this->ago(1), 10000, 'USD', ['fx' => ['from' => 'USD', 'to' => 'KES', 'rate' => '128.75']]);
        $s = $this->sale($site, 1);
        $this->assertSame('pos', $s->fx_status);
        $this->assertSame(12875000000, $s->fx_rate_e8);
        $this->assertSame(1287500, $s->fx_total_cents);
        $this->assertNull($s->fx_rate_id);
        $this->assertStringContainsString('far from', (string) $s->fx_note);                      // 28% away from the approved rate is flagged
        // a till rate for a different pair, or an unreadable one, is ignored in favour of the approved rate
        $this->close($token, 2, $this->ago(1), 10000, 'USD', ['fx' => ['from' => 'USD', 'to' => 'EUR', 'rate' => '0.9']]);
        $this->close($token, 3, $this->ago(1), 10000, 'USD', ['fx' => ['from' => 'USD', 'to' => 'KES', 'rate' => 'lots']]);
        $this->close($token, 4, $this->ago(1), 10000, 'USD', ['fx' => ['from' => 'USD', 'to' => 'KES', 'rate' => '-5']]);
        foreach ([2, 3, 4] as $n) {
            $this->assertSame('bo', $this->sale($site, $n)->fx_status);
            $this->assertSame(1000000, $this->sale($site, $n)->fx_total_cents);
        }
        $this->assertStringContainsString('could not be read', (string) $this->sale($site, 3)->fx_note);
    }

    public function test_rounding_follows_the_rule_in_force_when_the_sale_is_converted(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '129.5', $this->ago(3));
        $this->close($token, 1, $this->ago(1), 5);                                                  // 0.05 USD = 6.475 KES
        $this->assertSame(648, $this->sale($site, 1)->fx_total_cents);
        Setting::put('fx_rounding', 'down');
        $this->close($token, 2, $this->ago(1), 5);
        $this->assertSame(647, $this->sale($site, 2)->fx_total_cents);
        $this->assertSame('down', $this->sale($site, 2)->fx_rounding);
        $this->assertSame(648, $this->sale($site, 1)->fresh()->fx_total_cents);                    // earlier sales are not re-rounded
        Setting::put('fx_rounding', 'half_up');
    }

    public function test_an_inverse_rate_converts_a_sale_and_the_decimal_places_are_respected(): void
    {
        $this->setup_currencies('USD');
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '129.5', $this->ago(3));
        $this->rate('JPY', 'USD', '0.0067', $this->ago(3));
        $this->close($token, 1, $this->ago(1), 1295000, 'KES');                                     // 12,950.00 KES -> 100.00 USD
        $s = $this->sale($site, 1);
        $this->assertTrue($s->fx_inverse);
        $this->assertSame(10000, $s->fx_total_cents);
        $this->close($token, 2, $this->ago(1), 10000, 'JPY');                                       // 10,000 yen (no minor unit) -> 67.00 USD
        $this->assertSame(6700, $this->sale($site, 2)->fx_total_cents);
    }

    public function test_nothing_is_converted_until_a_reporting_currency_is_chosen(): void
    {
        $o = $this->user('owner');
        foreach ([['KES', 2], ['USD', 2]] as [$c, $m]) {
            $this->svc()->saveCurrency($o, ['code' => $c, 'name' => $c, 'symbol' => $c, 'minor_units' => $m, 'is_active' => true]);
        }
        [$site, $token] = $this->site('AAA');
        $this->close($token, 1, $this->ago(1));
        $this->assertNull($this->sale($site, 1)->fx_status);
        $this->assertSame(1, $this->svc()->missing($this->user('accountant'))['unconverted']);
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->resolveMissing($this->user('accountant'), $this->ago(2)->toDateString(), now()->toDateString(), 'try')));
    }

    public function test_changing_the_reporting_currency_does_not_touch_earlier_sales(): void
    {
        $this->setup_currencies('KES');
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $this->rate('USD', 'EUR', '0.9', $this->ago(3));
        $this->close($token, 1, $this->ago(1));
        $this->svc()->setReporting($this->user('accountant'), 'EUR', 'Group moves to euro');
        $this->close($token, 2, $this->ago(1));
        $old = $this->sale($site, 1);
        $new = $this->sale($site, 2);
        $this->assertSame(['KES', 1000000], [$old->fx_to, $old->fx_total_cents]);
        $this->assertSame(['EUR', 9000], [$new->fx_to, $new->fx_total_cents]);
        $rep = $this->svc()->report($this->user('accountant'), $this->ago(5)->toDateString(), now()->toDateString());
        $this->assertSame('EUR', $rep['reporting']);
        $this->assertSame(9000, $rep['converted_total']);                                           // the KES snapshot is not mixed into a EUR total
        $this->assertSame(1, (int) $rep['rows']->first()->n_other);
    }

    // ------------------------------------------------------------ resolving missing rates

    public function test_missing_sales_are_converted_only_by_an_explicit_audited_action(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->close($token, 1, $this->ago(2));
        $this->close($token, 2, $this->ago(1));
        $this->assertSame('missing', $this->sale($site, 1)->fx_status);
        $this->rate('USD', 'KES', '100', $this->ago(3), $this->ago(1, 12));                          // covers the first sale but not the second
        $this->assertSame('missing', $this->sale($site, 1)->fresh()->fx_status);                    // approving a rate converts nothing by itself

        $acc = $this->user('accountant');
        $from = $this->ago(5)->toDateString();
        $to = now()->toDateString();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->resolveMissing($this->user('viewer'), $from, $to, 'x')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->resolveMissing($acc, $from, $to, ' ')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->resolveMissing($acc, $to, $from, 'x')));
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->resolveMissing($acc, '2020-01-01', $to, 'x')));          // more than 92 days
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->resolveMissing($acc, 'yesterday', $to, 'x')));
        $res = $this->svc()->resolveMissing($acc, $from, $to, 'Rate approved late');
        $this->assertSame(['converted' => 1, 'still_missing' => 1], $res);
        $this->assertSame('bo', $this->sale($site, 1)->fresh()->fx_status);
        $this->assertSame(1000000, $this->sale($site, 1)->fresh()->fx_total_cents);
        $this->assertSame('missing', $this->sale($site, 2)->fresh()->fx_status);
        $a = AuditEntry::where('action', 'fx.resolve')->first();
        $this->assertSame('Rate approved late', $a->reason);
        $this->assertSame(1, $a->after_json['converted']);
        // running it again changes nothing that is already converted
        $again = $this->svc()->resolveMissing($acc, $from, $to, 'Second run');
        $this->assertSame(['converted' => 0, 'still_missing' => 1], $again);
        $this->assertSame(1000000, $this->sale($site, 1)->fresh()->fx_total_cents);
    }

    public function test_resolving_respects_the_sites_a_user_may_see(): void
    {
        $this->setup_currencies();
        [$a, $ta] = $this->site('AAA');
        [$b, $tb] = $this->site('BBB');
        $this->close($ta, 1, $this->ago(1));
        $this->close($tb, 1, $this->ago(1));
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $scoped = $this->user('accountant', ['all_sites' => false]);
        $scoped->sites()->attach($a->id);
        $res = $this->svc()->resolveMissing($scoped, $this->ago(2)->toDateString(), now()->toDateString(), 'My site only');
        $this->assertSame(1, $res['converted']);
        $this->assertSame('bo', $this->sale($a, 1)->fresh()->fx_status);
        $this->assertSame('missing', $this->sale($b, 1)->fresh()->fx_status);
    }

    // ------------------------------------------------------------ import, export, report

    public function test_an_import_saves_nothing_when_any_row_is_wrong(): void
    {
        $this->setup_currencies();
        $at = $this->local($this->ago(1));
        $csv = "base,quote,rate,effective_at,kind,note\nUSD,KES,129.5,$at,reference,ok\nEUR,KES,abc,$at,,\nGBP,KES,150,$at,,\nUSD,KES,130,$at,reference,dup of row 2\nUSD,EUR,0.9,$at,mid,\n";
        $res = $this->svc()->import($this->user('manager'), $csv);
        $this->assertSame(0, $res['created']);
        $this->assertSame([3, 4, 5, 6], array_column($res['errors'], 'row'));
        $this->assertSame(0, FxRate::count());
        $this->assertSame(0, AuditEntry::where('action', 'fx.propose')->count());
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->import($this->user('manager'), "base,quote\nUSD,KES\n")));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->import($this->user('viewer'), $csv)));
        $this->assertSame(0, $this->svc()->import($this->user('manager'), "base,quote,rate,effective_at\n")['created']);
    }

    public function test_a_good_import_makes_pending_imported_rates_that_still_need_approval(): void
    {
        $this->setup_currencies();
        $at = $this->local($this->ago(1));
        $res = $this->svc()->import($this->user('manager'), "\xEF\xBB\xBFbase,quote,rate,effective_at\nUSD,KES,129.5,$at\nusd,eur,0.92,$at\n");
        $this->assertSame(2, $res['created']);
        $this->assertSame(['pending', 'pending'], FxRate::orderBy('id')->pluck('status')->all());
        $this->assertSame(['imported', 'imported'], FxRate::orderBy('id')->pluck('source')->all());
        $this->assertNull($this->svc()->rateAt('USD', 'KES', now()));
    }

    public function test_the_export_cannot_carry_a_spreadsheet_formula(): void
    {
        $this->setup_currencies();
        $this->rate('USD', 'KES', '129.5', $this->ago(2), null, 'reference', '=HYPERLINK("http://x")');
        $lines = array_values(array_filter(explode("\n", $this->svc()->csv())));
        $this->assertSame('base,quote,rate,kind,effective_at,expires_at,status,source,note', $lines[0]);
        $this->assertStringContainsString("'=HYPERLINK", $lines[1]);
        $this->assertStringContainsString('129.50', $lines[1]);
    }

    public function test_the_report_adds_up_converted_sales_and_counts_the_rest(): void
    {
        $this->setup_currencies();
        [$site, $token] = $this->site('AAA');
        $this->rate('USD', 'KES', '100', $this->ago(3));
        $this->close($token, 1, $this->ago(1), 10000);
        $this->close($token, 2, $this->ago(1), 20000);
        $this->close($token, 3, $this->ago(1), 7000, 'KES');
        $this->close($token, 4, $this->ago(1), 1000, 'XOF');
        $rep = $this->svc()->report($this->user('accountant'), $this->ago(2)->toDateString(), now()->toDateString());
        $this->assertSame(3000000 + 7000, $rep['converted_total']);
        $this->assertSame(1, $rep['missing']);
        $by = $rep['rows']->keyBy('currency');
        $this->assertSame(2, (int) $by['USD']->n);
        $this->assertSame(30000, (int) $by['USD']->total);
        $this->assertSame(3000000, (int) $by['USD']->converted);
        $this->assertSame(0, (int) $by['XOF']->converted);
        $this->assertSame('INVALID', $this->code(fn () => $this->svc()->report($this->user('accountant'), 'x', 'y')));
    }

    // ------------------------------------------------------------ screens

    public function test_the_screens_respect_permissions_and_show_each_state(): void
    {
        $this->setup_currencies();
        $this->rate('USD', 'KES', '129.5', $this->ago(2));
        $this->rate('USD', 'EUR', '0.9', $this->ago(2), approve: false);
        $acc = $this->user('accountant');
        $this->actingAs($this->user('viewer'))->get(route('fx.index'))->assertForbidden();
        $this->actingAs($this->user('manager'))->get(route('fx.index'))->assertOk()->assertSee('Enter a rate')->assertDontSee('>Approve<', false);
        $this->actingAs($acc)->get(route('fx.index'))->assertOk()->assertSee('129.5')->assertSee('Approve');
        $this->actingAs($acc)->get(route('fx.currencies'))->assertOk()->assertSee('Reporting currency');
        $this->actingAs($acc)->get(route('fx.report'))->assertOk()->assertSee('No sales in this period');
        $this->actingAs($acc)->get(route('fx.import.form'))->assertOk();
        $this->actingAs($acc)->get(route('fx.export'))->assertOk();
        // a manager may enter but not approve
        $this->actingAs($this->user('manager'))->post(route('fx.act', [FxRate::where('status', 'pending')->first(), 'approve']))->assertForbidden();
        $this->actingAs($this->user('manager'))->post(route('fx.reporting'), ['code' => 'USD', 'reason' => 'x'])->assertForbidden();
        // a refusal comes back as a message on the form
        $this->actingAs($acc)->from(route('fx.index'))->post(route('fx.propose'), ['base' => 'USD', 'quote' => 'USD', 'rate' => '1', 'kind' => 'reference', 'effective_at' => $this->local($this->ago(1))])
            ->assertRedirect(route('fx.index'))->assertSessionHasErrors('form');
        // approving through the screen
        $p = FxRate::where('status', 'pending')->first();
        $this->actingAs($acc)->post(route('fx.act', [$p, 'approve']))->assertSessionHas('ok');
        $this->assertSame('approved', $p->fresh()->status);
    }

    public function test_an_import_through_the_screen_lists_row_problems(): void
    {
        $this->setup_currencies();
        $at = $this->local($this->ago(1));
        $file = UploadedFile::fake()->createWithContent('rates.csv', "base,quote,rate,effective_at\nUSD,KES,zzz,$at\n");
        $this->actingAs($this->user('manager'))->post(route('fx.import'), ['file' => $file])->assertOk()->assertSee('Nothing was saved')->assertSee('Enter the rate as a number');
        $this->assertSame(0, FxRate::count());
    }
}
