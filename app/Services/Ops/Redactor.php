<?php

namespace App\Services\Ops;

/** Removes secrets, card numbers and tokens from anything that goes into logs, job details or support bundles. */
class Redactor
{
    private const KEYS = '/pass|secret|token|api[_-]?key|authorization|auth|credential|pin\b|cvv|cvc|pan\b|card|private|signature|bearer|cookie/i';

    public static function clean(mixed $v, ?string $key = null): mixed
    {
        if ($key !== null && preg_match(self::KEYS, $key)) {
            return '[redacted]';
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = self::clean($x, is_string($k) ? $k : null);
            }

            return $out;
        }
        if (is_string($v)) {
            return self::text($v);
        }

        return $v;
    }

    public static function text(string $s): string
    {
        $s = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [redacted]', $s);
        $s = preg_replace('/(?<!\d)\d(?:[ -]?\d){12,18}(?!\d)/', '[number]', $s);                               // card-like numbers
        $s = preg_replace('/\b((?:api[_-]?key|token|secret|password|passwd|pwd|authorization)\s*[=:]\s*)[^\s,;"\'&]+/i', '$1[redacted]', $s);
        $s = preg_replace('/([?&](?:api[_-]?key|token|secret|password|key|sig|signature)=)[^&\s]+/i', '$1[redacted]', $s);
        $s = preg_replace('/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*(@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '$1***$2', $s);   // keep the first letter of an email only

        return $s;
    }
}
