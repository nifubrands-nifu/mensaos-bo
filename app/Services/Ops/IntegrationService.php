<?php

namespace App\Services\Ops;

use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\IntegrationSecret;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Plugin lifecycle: register → configure (settings, secrets) → test → enable → monitor → rotate credentials → disable → uninstall.
 *
 * - Secrets are encrypted at rest, versioned and never shown (only the last 4 characters). Rotation adds a version and retires the old one
 *   but keeps it readable, so old calls still point at the version they used. Uninstall purges the ciphertext, not the history.
 * - Enabling needs a successful test of exactly the current settings, secret versions and environment. In production a second person
 *   (not the one who last set a credential) must enable when the approval policy asks for it.
 * - Calls are logged with a correlation id and idempotency key. Transport failures of idempotent operations are retried with bounded,
 *   jittered backoff; a failure of a non-idempotent one (payment, fiscal submission) becomes UNKNOWN and must be reconciled by a person, never retried blindly.
 * - Disabling or uninstalling never deletes events.
 */
class IntegrationService
{
    public const ENVS = ['sandbox', 'production'];

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $code, string $msg, int $status = 409): never
    {
        throw new ApiError($msg, $code, $status);
    }

    private function driver(): IntegrationDriver
    {
        return app()->bound(IntegrationDriver::class) ? app(IntegrationDriver::class) : new ProviderDriver;
    }

    // ------------------------------------------------------------------ lifecycle

    public function register(User $by, string $adapter, string $code, string $name, string $environment = 'sandbox', ?int $siteId = null): Integration
    {
        $this->need($by, 'integrations.manage');
        if (! IntegrationCatalog::get($adapter)) {
            $this->fail('BAD_ADAPTER', 'Choose an adapter from the catalog.', 422);
        }
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{1,38}$/', $code)) {
            $this->fail('BAD_CODE', 'Use a short code of lowercase letters, digits, - or _.', 422);
        }
        if (Integration::where('code', $code)->exists()) {
            $this->fail('DUPLICATE', 'That code is already used.', 422);
        }
        if (! in_array($environment, self::ENVS, true)) {
            $this->fail('BAD_ENV', 'Choose sandbox or production.', 422);
        }
        if ($siteId !== null && ! $by->canSeeSite($siteId)) {
            $this->fail('FORBIDDEN', 'You cannot use that site.', 403);
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('BAD_NAME', 'Give it a name of up to 80 characters.', 422);
        }
        $i = Integration::create(['code' => $code, 'adapter' => $adapter, 'name' => $name, 'environment' => $environment, 'status' => 'registered', 'site_id' => $siteId, 'created_by' => $by->id]);
        $i->update(['config_hash' => $this->hash($i)]);
        Audit::record('integration.registered', 'integration', $code, null, ['adapter' => $adapter, 'environment' => $environment], null, $siteId);

        return $i;
    }

    public function configure(User $by, Integration $i, array $settings, int $timeout, int $retries): Integration
    {
        $this->need($by, 'integrations.manage');
        $this->mutable($i);
        $cat = IntegrationCatalog::get($i->adapter);
        $clean = [];
        foreach ($cat['settings'] as $k => $_) {
            $v = trim((string) ($settings[$k] ?? ''));
            if (mb_strlen($v) > 200) {
                $this->fail('BAD_VALUE', 'A setting is too long.', 422);
            }
            if ($k === 'base_url' && $v !== '') {
                try {
                    HttpJsonDriver::guardUrl($v);
                } catch (IntegrationDecline $e) {
                    $this->fail($e->errorCode, $e->getMessage(), 422);
                }
            }
            $clean[$k] = $v;
        }
        if ($timeout < 1 || $timeout > 60 || $retries < 0 || $retries > 6) {
            $this->fail('BAD_VALUE', 'Timeout is 1 to 60 seconds and retries 0 to 6.', 422);
        }
        $before = ['settings' => $i->settings, 'timeout' => $i->timeout_seconds, 'retries' => $i->max_retries];
        $i->update(['settings' => $clean, 'timeout_seconds' => $timeout, 'max_retries' => $retries]);

        return $this->refresh($i, $before, $by, 'integration.configured');
    }

    /** Add a new secret version. The value is checked, encrypted and forgotten; the old version is retired but stays readable. */
    public function setSecret(User $by, Integration $i, string $name, string $value): Integration
    {
        $this->need($by, 'integrations.secrets');
        if ($i->status === 'uninstalled') {
            $this->fail('UNINSTALLED', 'This integration was uninstalled.');
        }
        $cat = IntegrationCatalog::get($i->adapter);
        if (! isset($cat['secrets'][$name])) {
            $this->fail('BAD_SECRET', 'That credential does not belong to this adapter.', 422);
        }
        if (mb_strlen($value) < 8 || mb_strlen($value) > 500 || preg_match('/\s/', $value)) {
            $this->fail('BAD_VALUE', 'A credential is 8 to 500 characters without spaces.', 422);
        }
        DB::transaction(function () use ($by, $i, $name, $value) {
            $prev = IntegrationSecret::where('integration_id', $i->id)->where('name', $name)->orderByDesc('version')->lockForUpdate()->first();
            $prev?->update(['active' => false, 'retired_at' => now()]);
            IntegrationSecret::create(['integration_id' => $i->id, 'name' => $name, 'version' => ($prev?->version ?? 0) + 1, 'ciphertext' => Crypt::encryptString($value), 'hint' => mb_substr($value, -4), 'active' => true, 'set_by' => $by->id]);
        });
        $ver = IntegrationSecret::where('integration_id', $i->id)->where('name', $name)->max('version');

        return $this->refresh($i->refresh(), null, $by, 'integration.secret_rotated', ['credential' => $name, 'version' => $ver]);
    }

    public function test(User $by, Integration $i): Integration
    {
        $this->need($by, 'integrations.manage');
        if (in_array($i->status, ['uninstalled'], true)) {
            $this->fail('UNINSTALLED', 'This integration was uninstalled.');
        }
        $cat = IntegrationCatalog::get($i->adapter);
        $missing = [];
        foreach (array_keys($cat['settings']) as $k) {
            if (($i->settings[$k] ?? '') === '') {
                $missing[] = $cat['settings'][$k];
            }
        }
        $secrets = $this->activeSecrets($i);
        foreach ($cat['secrets'] as $k => $label) {
            if (! isset($secrets[$k])) {
                $missing[] = $label;
            }
        }
        $cid = $this->cid();
        if ($missing) {
            $ok = false;
            $msg = 'Missing: '.implode(', ', $missing).'.';
        } else {
            try {
                ['ok' => $ok, 'message' => $msg] = $this->driver()->ping($i, $secrets);
            } catch (IntegrationDecline $e) {
                [$ok, $msg] = [false, $e->getMessage()];
            } catch (Throwable $e) {
                [$ok, $msg] = [false, 'The test failed.'];
            }
        }
        $msg = Redactor::text((string) $msg);
        $hash = $this->hash($i);
        $i->update(['last_test_at' => now(), 'last_test_ok' => $ok, 'last_test_message' => mb_substr($msg, 0, 255), 'tested_hash' => $ok ? $hash : null,
            'status' => $ok ? ($i->status === 'enabled' ? 'enabled' : 'tested') : ($i->status === 'enabled' ? 'enabled' : ($missing ? 'registered' : 'configured'))]);
        IntegrationEvent::create(['integration_id' => $i->id, 'correlation_id' => $cid, 'action' => 'test', 'status' => $ok ? 'ok' : 'failed', 'environment' => $i->environment, 'message' => mb_substr($msg, 0, 255), 'actor_id' => $by->id, 'attempts' => 1]);
        Audit::record('integration.tested', 'integration', $i->code, null, ['ok' => $ok], $msg, $i->site_id);

        return $i->refresh();
    }

    public function enable(User $by, Integration $i): Integration
    {
        $this->need($by, 'integrations.enable');
        if ($i->status === 'enabled') {
            return $i;
        }
        if (! in_array($i->status, ['tested', 'disabled'], true) || ! $i->last_test_ok || $i->tested_hash !== $this->hash($i)) {
            $this->fail('TEST_FIRST', 'Run a successful connection test with the current settings and credentials first.');
        }
        if ($i->environment === 'production' && Setting::get('require_second_approver')) {
            $last = IntegrationSecret::where('integration_id', $i->id)->whereNotNull('set_by')->orderByDesc('id')->value('set_by');
            if ($last && (int) $last === $by->id) {
                $this->fail('SELF_APPROVAL', 'Someone other than the person who entered the credentials must switch a production integration on.', 403);
            }
        }
        $i->update(['status' => 'enabled', 'enabled_at' => now(), 'enabled_by' => $by->id]);
        Audit::record('integration.enabled', 'integration', $i->code, null, ['environment' => $i->environment], null, $i->site_id);

        return $i;
    }

    public function disable(User $by, Integration $i, string $reason): Integration
    {
        $this->need($by, 'integrations.manage');
        $reason = $this->reason($reason);
        if ($i->status !== 'enabled') {
            $this->fail('NOT_ENABLED', 'It is not switched on.');
        }
        $i->update(['status' => 'disabled']);
        Audit::record('integration.disabled', 'integration', $i->code, null, null, $reason, $i->site_id);

        return $i;
    }

    public function setEnvironment(User $by, Integration $i, string $env, string $reason): Integration
    {
        $this->need($by, 'integrations.manage');
        $this->mutable($i);
        if (! in_array($env, self::ENVS, true)) {
            $this->fail('BAD_ENV', 'Choose sandbox or production.', 422);
        }
        $reason = $this->reason($reason);
        $before = ['environment' => $i->environment];
        $i->update(['environment' => $env]);

        return $this->refresh($i, $before, $by, 'integration.environment', null, $reason);
    }

    public function uninstall(User $by, Integration $i, string $reason): Integration
    {
        $this->need($by, 'integrations.manage');
        $reason = $this->reason($reason);
        if ($i->status === 'enabled') {
            $this->fail('DISABLE_FIRST', 'Switch it off before uninstalling.');
        }
        if ($i->status === 'uninstalled') {
            return $i;
        }
        IntegrationSecret::where('integration_id', $i->id)->update(['ciphertext' => null, 'active' => false, 'retired_at' => now()]);
        $i->update(['status' => 'uninstalled', 'tested_hash' => null]);
        Audit::record('integration.uninstalled', 'integration', $i->code, null, null, $reason, $i->site_id);

        return $i;
    }

    // ------------------------------------------------------------------ calls, retries, reconciliation

    /** @param array<string, mixed> $payload */
    public function call(User $by, Integration $i, string $action, array $payload, string $key): IntegrationEvent
    {
        $this->need($by, 'integrations.manage');

        return $this->callSystem($i, $action, $payload, $key, $by->id);
    }

    /**
     * The same call for the system's own work (guest messages, scheduled jobs) where no person is signed in. Every other rule still applies:
     * the integration must be switched on, the key makes a repeat answer with what happened, and a non-repeatable call that fails in transit is "unknown".
     * Never expose this to a request that a user can trigger with their own input for the integration or action.
     */
    public function callSystem(Integration $i, string $action, array $payload, string $key, ?int $actorId = null): IntegrationEvent
    {
        $cat = IntegrationCatalog::get($i->adapter);
        if (! array_key_exists($action, $cat['operations'])) {
            $this->fail('NOT_SUPPORTED', 'This integration does not support "'.$action.'".', 422);
        }
        if (! preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $key)) {
            $this->fail('BAD_KEY', 'An idempotency key of 8 to 80 characters is required.', 422);
        }
        if ($i->status !== 'enabled') {
            $this->fail('INTEGRATION_DISABLED', 'The integration is not switched on.');
        }
        $existing = IntegrationEvent::where('idempotency_key', $key)->first();
        if ($existing) {
            if ($existing->integration_id !== $i->id || $existing->action !== $action) {
                $this->fail('KEY_REUSED', 'That key was used for a different request.', 422);
            }

            return $existing;                                   // same request again: answer with what happened, never repeat it
        }
        $ev = IntegrationEvent::create(['integration_id' => $i->id, 'correlation_id' => $this->cid(), 'action' => $action, 'status' => 'pending', 'environment' => $i->environment, 'idempotency_key' => $key,
            'payload_enc' => Crypt::encryptString(json_encode($payload)), 'detail' => ['request' => Redactor::clean($payload)], 'actor_id' => $actorId]);

        return $this->run($i, $ev, $payload);
    }

    public function retry(User $by, IntegrationEvent $ev): IntegrationEvent
    {
        $this->need($by, 'integrations.manage');
        $i = Integration::findOrFail($ev->integration_id);
        $cat = IntegrationCatalog::get($i->adapter);
        if ($ev->status === 'unknown' || ! ($cat['operations'][$ev->action] ?? false)) {
            $this->fail('RECONCILE_FIRST', 'This kind of request is not repeated blindly. Check with the provider and reconcile it instead.');
        }
        if ($ev->status !== 'failed' || ! $ev->retryable) {
            $this->fail('NOT_RETRYABLE', 'Only a failed request that is safe to repeat can be retried.');
        }
        if ($ev->attempts >= 1 + $i->max_retries) {
            $this->fail('RETRIES_EXHAUSTED', 'The retry limit was reached. Reconcile it instead.');
        }
        if ($ev->next_attempt_at && $ev->next_attempt_at->isFuture()) {
            $this->fail('TOO_EARLY', 'Wait until '.$ev->next_attempt_at->format('H:i:s').' before trying again.');
        }
        if ($i->status !== 'enabled') {
            $this->fail('INTEGRATION_DISABLED', 'The integration is not switched on.');
        }
        $claimed = IntegrationEvent::where('id', $ev->id)->where('status', 'failed')->where('attempts', $ev->attempts)->update(['status' => 'pending']);
        if (! $claimed) {
            $this->fail('CONFLICT', 'Someone else just retried this.');
        }
        $ev->refresh();
        Audit::record('integration.retried', 'integration_event', $ev->id, null, ['attempt' => $ev->attempts + 1], null, $i->site_id);

        return $this->run($i, $ev, json_decode(Crypt::decryptString((string) $ev->payload_enc), true) ?: []);
    }

    public function reconcile(User $by, IntegrationEvent $ev, string $outcome, ?string $ref, string $reason): IntegrationEvent
    {
        $this->need($by, 'integrations.manage');
        if (! in_array($outcome, ['ok', 'failed'], true)) {
            $this->fail('BAD_VALUE', 'Say whether the provider processed it or not.', 422);
        }
        if (! in_array($ev->status, ['unknown', 'failed', 'pending'], true)) {
            $this->fail('NOT_OPEN', 'That entry is already settled.');
        }
        $reason = $this->reason($reason);
        $ref = $ref !== null && trim($ref) !== '' ? mb_substr(trim($ref), 0, 100) : null;
        if ($outcome === 'ok' && $ref === null) {
            $this->fail('REF_REQUIRED', 'Enter the provider\'s reference for what was processed.', 422);
        }
        $ev->update(['status' => 'reconciled', 'external_ref' => $ref ?? $ev->external_ref, 'retryable' => false, 'next_attempt_at' => null, 'message' => mb_substr('Reconciled as '.($outcome === 'ok' ? 'processed' : 'not processed').': '.$reason, 0, 255),
            'detail' => array_merge((array) $ev->detail, ['reconciled' => ['outcome' => $outcome, 'by' => $by->id, 'at' => now()->toIso8601String()]])]);
        Audit::record('integration.reconciled', 'integration_event', $ev->id, null, ['outcome' => $outcome, 'ref' => $ref], $reason, Integration::find($ev->integration_id)?->site_id);

        return $ev;
    }

    /** Seconds to wait before attempt N+1: 5s, 10s, 20s… capped at 300s, ±25% jitter. */
    public static function backoff(int $attempts, ?int $rand = null): int
    {
        $base = min(300, 5 * (2 ** max(0, $attempts - 1)));
        $jitter = (int) round($base * 0.25);
        $r = $rand ?? random_int(-$jitter, $jitter);

        return max(1, $base + max(-$jitter, min($jitter, $r)));
    }

    private function run(Integration $i, IntegrationEvent $ev, array $payload): IntegrationEvent
    {
        $cat = IntegrationCatalog::get($i->adapter);
        $idem = (bool) ($cat['operations'][$ev->action] ?? false);
        $secrets = $this->activeSecrets($i);
        $ver = IntegrationSecret::where('integration_id', $i->id)->where('active', true)->max('version');
        $attempts = $ev->attempts + 1;
        try {
            $out = $this->driver()->execute($i, $ev->action, $payload, $secrets, (string) $ev->idempotency_key);
            $ev->update(['status' => 'ok', 'attempts' => $attempts, 'external_ref' => ($out['ref'] ?? '') !== '' ? mb_substr((string) $out['ref'], 0, 100) : $ev->external_ref, 'secret_version' => $ver, 'retryable' => false, 'next_attempt_at' => null,
                'message' => mb_substr(Redactor::text((string) ($out['message'] ?? 'OK')), 0, 255), 'error_code' => null]);
        } catch (IntegrationDecline $e) {
            $ev->update(['status' => 'failed', 'attempts' => $attempts, 'secret_version' => $ver, 'retryable' => false, 'next_attempt_at' => null, 'error_code' => mb_substr($e->errorCode, 0, 40), 'message' => mb_substr(Redactor::text($e->getMessage()), 0, 255)]);
        } catch (IntegrationTransportError $e) {
            if ($idem) {
                $more = $attempts < 1 + $i->max_retries;
                $ev->update(['status' => 'failed', 'attempts' => $attempts, 'secret_version' => $ver, 'retryable' => $more, 'next_attempt_at' => $more ? now()->addSeconds(self::backoff($attempts)) : null, 'error_code' => 'TRANSPORT', 'message' => mb_substr(Redactor::text($e->getMessage()), 0, 255)]);
            } else {
                // The provider may have processed it. Do not repeat; a person finds out and reconciles.
                $ev->update(['status' => 'unknown', 'attempts' => $attempts, 'secret_version' => $ver, 'retryable' => false, 'next_attempt_at' => null, 'error_code' => 'UNKNOWN_OUTCOME', 'message' => 'No answer. It may have been processed. Check with the provider, then reconcile.']);
            }
        } catch (Throwable $e) {
            $ev->update(['status' => $idem ? 'failed' : 'unknown', 'attempts' => $attempts, 'secret_version' => $ver, 'retryable' => false, 'error_code' => 'ERROR', 'message' => mb_substr(Redactor::text($e->getMessage()), 0, 255)]);
        }

        return $ev->refresh();
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, string> name => plain value, only the active versions */
    public function activeSecrets(Integration $i): array
    {
        $out = [];
        foreach (IntegrationSecret::where('integration_id', $i->id)->where('active', true)->whereNotNull('ciphertext')->get() as $s) {
            $out[$s->name] = Crypt::decryptString($s->ciphertext);
        }

        return $out;
    }

    /** Hash of everything a test vouches for: environment, settings, timeout and the active secret versions. */
    public function hash(Integration $i): string
    {
        $v = IntegrationSecret::where('integration_id', $i->id)->where('active', true)->orderBy('name')->get(['name', 'version'])->map(fn ($s) => $s->name.':'.$s->version)->implode(',');
        $s = (array) $i->settings;
        ksort($s);

        return hash('sha256', json_encode([$i->environment, $s, (int) $i->timeout_seconds, $v]));
    }

    private function refresh(Integration $i, ?array $before, User $by, string $audit, ?array $extra = null, ?string $reason = null): Integration
    {
        $cat = IntegrationCatalog::get($i->adapter);
        $secrets = $this->activeSecrets($i);
        $complete = collect($cat['settings'])->every(fn ($_, $k) => ($i->settings[$k] ?? '') !== '') && collect($cat['secrets'])->every(fn ($_, $k) => isset($secrets[$k]));
        $hash = $this->hash($i);
        $status = $i->status;
        if ($status !== 'enabled') {
            $status = $complete ? 'configured' : 'registered';
        }
        // an enabled integration whose configuration changed keeps running but is flagged by health until it is tested again
        $i->update(['config_hash' => $hash, 'status' => $status, 'tested_hash' => $i->tested_hash === $hash ? $hash : ($status === 'enabled' ? $i->tested_hash : null)]);
        Audit::record($audit, 'integration', $i->code, $before, $extra, $reason, $i->site_id);

        return $i->refresh();
    }

    private function mutable(Integration $i): void
    {
        if ($i->status === 'enabled') {
            $this->fail('DISABLE_FIRST', 'Switch it off before changing its settings.');
        }
        if ($i->status === 'uninstalled') {
            $this->fail('UNINSTALLED', 'This integration was uninstalled.');
        }
    }

    private function reason(string $r): string
    {
        $r = trim($r);
        if ($r === '') {
            $this->fail('REASON_REQUIRED', 'Say why.', 422);
        }

        return mb_substr($r, 0, 255);
    }

    private function cid(): string
    {
        $req = request();

        return (string) ($req?->attributes->get('correlation_id') ?: Str::lower(Str::random(16)));
    }

    /** Whether an enabled integration still matches what was tested. */
    public function needsRetest(Integration $i): bool
    {
        return $i->status === 'enabled' && $i->tested_hash !== $this->hash($i);
    }
}
