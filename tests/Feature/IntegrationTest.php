<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\IntegrationSecret;
use App\Models\Setting;
use App\Services\Ops\IntegrationService;
use App\Services\Ops\Redactor;
use App\Support\ApiError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phase 7: plugin lifecycle, secrets, safe retries and reconciliation. */
class IntegrationTest extends TestCase
{
    private function svc(): IntegrationService
    {
        return app(IntegrationService::class);
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        }

        return 'NONE';
    }

    /** A fully set-up, tested integration; $enable switches it on as a second owner. */
    private function ready(string $adapter = 'accounting_export', bool $enable = true, string $env = 'sandbox'): Integration
    {
        $this->freshHttp();
        Http::fake(['*' => Http::response(['id' => 'ext-1'], 200)]);
        $a = $this->user('owner');
        $i = $this->svc()->register($a, $adapter, 'int-'.uniqid(), 'Test integration', $env);
        $this->svc()->configure($a, $i, ['base_url' => 'https://api.example.com', 'company' => 'C1', 'merchant_id' => 'M1', 'shortcode' => 'S1', 'store_id' => 'S1', 'property' => 'P1', 'sender' => 'MensaOS', 'taxpayer_pin' => 'P000'], 10, 2);
        foreach (\App\Services\Ops\IntegrationCatalog::get($adapter)['secrets'] as $k => $_) {
            $this->svc()->setSecret($a, $i->refresh(), $k, 'secret-value-'.$k.'-1234');
        }
        $i = $this->svc()->test($a, $i->refresh());
        if ($enable) {
            $i = $this->svc()->enable($this->user('owner'), $i);
        }

        return $i;
    }

    public function test_cannot_enable_before_a_passing_test_and_changes_need_a_new_test(): void
    {
        $a = $this->user('owner');
        $i = $this->svc()->register($a, 'accounting_export', 'acc', 'Accounts', 'sandbox');
        $this->assertSame('TEST_FIRST', $this->code(fn () => $this->svc()->enable($a, $i)));
        $i = $this->ready(enable: false);
        $this->assertSame('tested', $i->status);
        $b = $this->user('owner');
        $i = $this->svc()->enable($b, $i);
        $this->assertSame('enabled', $i->status);
        // rotating a credential while on keeps it running but it is flagged until tested again
        $this->svc()->setSecret($b, $i, 'api_key', 'another-secret-9999');
        $this->assertTrue($this->svc()->needsRetest($i->refresh()));
        $this->assertSame('DISABLE_FIRST', $this->code(fn () => $this->svc()->configure($b, $i, [], 10, 2)));
        $this->svc()->test($b, $i);
        $this->assertFalse($this->svc()->needsRetest($i->refresh()));
    }

    public function test_failed_test_blocks_enabling_and_missing_pieces_are_named(): void
    {
        $this->freshHttp();
        Http::fake(['*' => Http::response('down', 503)]);
        $a = $this->user('owner');
        $i = $this->svc()->register($a, 'accounting_export', 'acc2', 'Accounts', 'sandbox');
        $i = $this->svc()->test($a, $i);
        $this->assertFalse($i->last_test_ok);
        $this->assertStringContainsString('Missing', $i->last_test_message);
        $i = $this->svc()->configure($a, $i, ['base_url' => 'https://api.example.com', 'company' => 'C'], 10, 1);
        $this->svc()->setSecret($a, $i->refresh(), 'api_key', 'abcdefgh1234');
        $i = $this->svc()->test($a, $i->refresh());
        $this->assertFalse($i->last_test_ok);
        $this->assertSame('TEST_FIRST', $this->code(fn () => $this->svc()->enable($a, $i)));
    }

    public function test_secrets_are_encrypted_hidden_versioned_and_never_audited(): void
    {
        $i = $this->ready(enable: false);
        $row = IntegrationSecret::where('integration_id', $i->id)->first();
        $this->assertStringNotContainsString('secret-value', (string) $row->ciphertext);
        $this->assertArrayNotHasKey('ciphertext', $row->toArray());
        $this->assertSame('1234', $row->hint);
        $this->svc()->setSecret($this->user('owner'), $i, 'api_key', 'brand-new-value-7777');
        $all = IntegrationSecret::where('integration_id', $i->id)->where('name', 'api_key')->orderBy('version')->get();
        $this->assertSame([1, 2], $all->pluck('version')->all());
        $this->assertSame([false, true], $all->pluck('active')->all());
        $this->assertNotNull($all[0]->ciphertext);                       // the old version stays readable for old references
        $this->assertSame('brand-new-value-7777', $this->svc()->activeSecrets($i->refresh())['api_key']);
        $this->assertSame(0, AuditEntry::where('after_json', 'like', '%brand-new-value%')->count());
        $this->assertSame('BAD_VALUE', $this->code(fn () => $this->svc()->setSecret($this->user('owner'), $i, 'api_key', 'short')));
        $this->assertSame('BAD_SECRET', $this->code(fn () => $this->svc()->setSecret($this->user('owner'), $i, 'nonsense', 'long-enough-value')));
    }

    public function test_permissions_and_urls_are_enforced(): void
    {
        $m = $this->user('manager');
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->svc()->register($m, 'fiscal', 'fisc', 'Fiscal')));
        $a = $this->user('owner');
        $i = $this->svc()->register($a, 'fiscal', 'fisc', 'Fiscal');
        foreach (['http://api.example.com', 'https://10.0.0.5', 'https://127.0.0.1/x', 'https://user:pw@api.example.com', 'ftp://x.example.com'] as $bad) {
            $this->assertSame('BAD_URL', $this->code(fn () => $this->svc()->configure($a, $i, ['base_url' => $bad], 10, 1)), $bad);
        }
        $this->assertSame('BAD_ADAPTER', $this->code(fn () => $this->svc()->register($a, 'nope', 'x1', 'X')));
        $this->assertSame('DUPLICATE', $this->code(fn () => $this->svc()->register($a, 'fiscal', 'fisc', 'Again')));
        $this->actingAs($m)->get(route('integrations.index'))->assertOk();
        $this->actingAs($m)->post(route('integrations.register'), ['adapter' => 'fiscal', 'code' => 'zz', 'name' => 'Z', 'environment' => 'sandbox'])->assertForbidden();
    }

    public function test_production_needs_a_second_person_to_switch_on(): void
    {
        Setting::put('require_second_approver', true);
        $this->freshHttp();
        Http::fake(['*' => Http::response('', 200)]);
        $a = $this->user('owner');
        $i = $this->svc()->register($a, 'accounting_export', 'prod', 'Prod', 'production');
        $i = $this->svc()->configure($a, $i, ['base_url' => 'https://api.example.com', 'company' => 'C'], 10, 1);
        $this->svc()->setSecret($a, $i->refresh(), 'api_key', 'abcdefgh1234');
        $i = $this->svc()->test($a, $i->refresh());
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $this->svc()->enable($a, $i)));
        $this->assertSame('enabled', $this->svc()->enable($this->user('owner'), $i)->status);
    }

    public function test_idempotent_call_is_not_repeated_and_transport_failures_back_off_then_retry(): void
    {
        $i = $this->ready('accounting_export');
        $u = $this->user('owner');
        $this->freshHttp();
        Http::fake(['*' => fn () => throw new ConnectionException('down')]);
        $ev = $this->svc()->call($u, $i, 'export_journal', ['period' => '2027-01'], 'key-export-0001');
        $this->assertSame('failed', $ev->status);
        $this->assertTrue($ev->retryable);
        $this->assertNotNull($ev->next_attempt_at);
        $this->assertSame('TOO_EARLY', $this->code(fn () => $this->svc()->retry($u, $ev)));
        // the same key again answers with the stored result and makes no new request
        $this->freshHttp();
        Http::fake(['*' => Http::response(['id' => 'ext-9'], 200)]);
        $same = $this->svc()->call($u, $i, 'export_journal', ['period' => '2027-01'], 'key-export-0001');
        $this->assertSame($ev->id, $same->id);
        Http::assertNothingSent();
        $ev->update(['next_attempt_at' => now()->subSecond()]);
        $done = $this->svc()->retry($u, $ev->refresh());
        $this->assertSame('ok', $done->status);
        $this->assertSame('ext-9', $done->external_ref);
        $this->assertSame(2, $done->attempts);
    }

    public function test_retries_are_bounded(): void
    {
        $i = $this->ready('accounting_export');                          // max_retries 2 => 3 attempts
        $u = $this->user('owner');
        $this->freshHttp();
        Http::fake(['*' => fn () => throw new ConnectionException('down')]);
        $ev = $this->svc()->call($u, $i, 'export_journal', ['a' => 1], 'key-bounded-0001');
        foreach ([2, 3] as $n) {
            $ev->update(['next_attempt_at' => now()->subSecond()]);
            $ev = $this->svc()->retry($u, $ev->refresh());
            $this->assertSame($n, $ev->attempts);
        }
        $this->assertFalse($ev->retryable);
        $this->assertSame('NOT_RETRYABLE', $this->code(fn () => $this->svc()->retry($u, $ev)));
    }

    public function test_a_lost_payment_call_becomes_unknown_and_must_be_reconciled(): void
    {
        $i = $this->ready('payment_card');
        $u = $this->user('owner');
        $this->freshHttp();
        Http::fake(['*' => fn () => throw new ConnectionException('timeout')]);
        $ev = $this->svc()->call($u, $i, 'authorize', ['amount' => '10.00', 'card' => '4111111111111111'], 'key-pay-000001');
        $this->assertSame('unknown', $ev->status);
        $this->assertFalse($ev->retryable);
        $this->assertSame('RECONCILE_FIRST', $this->code(fn () => $this->svc()->retry($u, $ev)));
        $this->assertStringNotContainsString('4111111111111111', json_encode($ev->detail));
        $this->assertSame('REASON_REQUIRED', $this->code(fn () => $this->svc()->reconcile($u, $ev, 'ok', 'P-1', ' ')));
        $this->assertSame('REF_REQUIRED', $this->code(fn () => $this->svc()->reconcile($u, $ev, 'ok', '', 'checked portal')));
        $r = $this->svc()->reconcile($u, $ev, 'ok', 'P-1', 'Seen in the provider portal');
        $this->assertSame('reconciled', $r->status);
        $this->assertSame('P-1', $r->external_ref);
        $this->assertSame('NOT_OPEN', $this->code(fn () => $this->svc()->reconcile($u, $r, 'failed', null, 'again')));
    }

    public function test_a_business_decline_is_not_retried_and_unsupported_operations_are_refused(): void
    {
        $i = $this->ready('payment_card');
        $u = $this->user('owner');
        $this->freshHttp();
        Http::fake(['*' => Http::response(['message' => 'Card declined'], 402)]);
        $ev = $this->svc()->call($u, $i, 'authorize', ['amount' => '1.00'], 'key-decline-001');
        $this->assertSame('failed', $ev->status);
        $this->assertFalse($ev->retryable);
        $this->assertSame('HTTP_402', $ev->error_code);
        $this->assertSame('NOT_SUPPORTED', $this->code(fn () => $this->svc()->call($u, $i, 'export_journal', [], 'key-unsupp-0001')));
    }

    public function test_disabled_integration_takes_no_calls_and_uninstall_keeps_history_but_erases_credentials(): void
    {
        $i = $this->ready('accounting_export');
        $u = $this->user('owner');
        $this->svc()->call($u, $i, 'export_journal', ['a' => 1], 'key-hist-00001');
        $this->assertSame('DISABLE_FIRST', $this->code(fn () => $this->svc()->uninstall($u, $i, 'bye')));
        $this->svc()->disable($u, $i, 'maintenance');
        $this->assertSame('INTEGRATION_DISABLED', $this->code(fn () => $this->svc()->call($u, $i->refresh(), 'export_journal', ['a' => 2], 'key-hist-00002')));
        $events = IntegrationEvent::where('integration_id', $i->id)->count();
        $this->svc()->uninstall($u, $i->refresh(), 'replaced');
        $this->assertSame('uninstalled', $i->refresh()->status);
        $this->assertSame(0, IntegrationSecret::where('integration_id', $i->id)->whereNotNull('ciphertext')->count());
        $this->assertSame($events, IntegrationEvent::where('integration_id', $i->id)->count());
        $this->assertSame('UNINSTALLED', $this->code(fn () => $this->svc()->setSecret($u, $i, 'api_key', 'abcdefgh1234')));
    }

    public function test_backoff_grows_and_is_capped_with_bounded_jitter(): void
    {
        $this->assertSame(5, IntegrationService::backoff(1, 0));
        $this->assertSame(10, IntegrationService::backoff(2, 0));
        $this->assertSame(20, IntegrationService::backoff(3, 0));
        $this->assertSame(300, IntegrationService::backoff(20, 0));
        for ($n = 1; $n < 12; $n++) {
            $base = min(300, 5 * 2 ** ($n - 1));
            $s = IntegrationService::backoff($n);
            $this->assertGreaterThanOrEqual(max(1, (int) floor($base * 0.75)), $s);
            $this->assertLessThanOrEqual((int) ceil($base * 1.25), $s);
        }
    }

    public function test_redactor_removes_secrets_cards_tokens_and_emails(): void
    {
        $r = Redactor::clean(['api_key' => 'abc', 'note' => 'Card 4111 1111 1111 1111 for jane.doe@example.com', 'header' => 'Authorization: Bearer abcdef1234567890', 'nested' => ['password' => 'x', 'ok' => 'fine'], 'url' => 'https://x.test/?token=zzz&a=1']);
        $this->assertSame('[redacted]', $r['api_key']);
        $this->assertSame('[redacted]', $r['nested']['password']);
        $this->assertSame('fine', $r['nested']['ok']);
        $this->assertStringNotContainsString('4111', $r['note']);
        $this->assertStringNotContainsString('jane.doe', $r['note']);
        $this->assertStringContainsString('j***@example.com', $r['note']);
        $this->assertStringNotContainsString('abcdef1234567890', $r['header']);
        $this->assertStringNotContainsString('zzz', $r['url']);
        $this->assertStringContainsString('a=1', $r['url']);
    }

    public function test_screens_render_and_never_show_a_credential(): void
    {
        $i = $this->ready('accounting_export', false);
        $this->actingAs($this->user('owner'))->get(route('integrations.show', $i))->assertOk()->assertSee('…1234')->assertDontSee('secret-value-api_key');
        $this->actingAs($this->user('owner'))->get(route('integrations.index'))->assertOk()->assertSee('Test integration');
    }
}
