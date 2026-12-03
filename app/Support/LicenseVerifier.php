<?php

namespace App\Support;

/**
 * Checks a licence token with the public key only, with no network and no framework: this one file is copied into the Back Office and the
 * POS so they can decide offline. Token = base64url(payload JSON) . base64url(Ed25519 signature of those payload bytes).
 *
 * state: valid (inside the paid period), grace (expired but inside the grace days: keep trading, warn), expired, or invalid (bad signature,
 * malformed, or not yet issued). A revoked licence cannot be told apart offline; the installation learns of it at its next refresh.
 */
final class LicenseVerifier
{
    /** @return array{state: string, payload: ?array<string, mixed>, days_left: ?int} */
    public static function check(string $token, string $publicKeyBase64, ?\DateTimeInterface $now = null): array
    {
        $bad = ['state' => 'invalid', 'payload' => null, 'days_left' => null];
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return $bad;
        }
        $payload = self::unb64($parts[0]);
        $sig = self::unb64($parts[1]);
        $pk = base64_decode($publicKeyBase64, true);
        if ($payload === false || $sig === false || $pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return $bad;
        }
        if (! sodium_crypto_sign_verify_detached($sig, $payload, $pk)) {
            return $bad;
        }
        $p = json_decode($payload, true);
        if (! is_array($p) || ($p['v'] ?? null) !== 1 || ! isset($p['issued_at'], $p['expires_at'], $p['grace_days'])) {
            return $bad;
        }
        $t = ($now ?? new \DateTimeImmutable)->getTimestamp();
        if ($t < $p['issued_at'] - 300) {
            return ['state' => 'invalid', 'payload' => $p, 'days_left' => null];   // issued in the future: the till's clock is wrong
        }
        $left = (int) floor(($p['expires_at'] - $t) / 86400);
        $state = $t < $p['expires_at'] ? 'valid' : ($t < $p['expires_at'] + $p['grace_days'] * 86400 ? 'grace' : 'expired');

        return ['state' => $state, 'payload' => $p, 'days_left' => $left];
    }

    /** The payload of any token signed by MensaOS (licence, support entry), if the signature is good; null otherwise. Callers check what it means. */
    public static function open(string $token, string $publicKeyBase64): ?array
    {
        $parts = explode('.', $token);
        $pk = base64_decode($publicKeyBase64, true);
        if (count($parts) !== 2 || $pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        $payload = self::unb64($parts[0]);
        $sig = self::unb64($parts[1]);
        if ($payload === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($sig, $payload, $pk)) {
            return null;
        }
        $p = json_decode($payload, true);

        return is_array($p) ? $p : null;
    }

    public static function unb64(string $s): string|false
    {
        return base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
