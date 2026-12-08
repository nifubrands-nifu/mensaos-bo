<?php

namespace App\Support;

/**
 * A small QR encoder for short texts (byte mode, error correction M, versions 1 to 3: up to 42 bytes).
 * Enough for a ticket code or a short link; longer text returns null. Verified against the bundled bo-qr.js module by tests.
 */
final class QrCode
{
    /** version => [data codewords, error-correction codewords] (one block each at level M) */
    private const SIZES = [1 => [16, 10], 2 => [28, 16], 3 => [44, 26]];

    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22]];

    /** @return list<list<bool>>|null the dark modules, row by row */
    public static function matrix(string $text): ?array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $ver = null;
        foreach (self::SIZES as $v => [$dc, $ec]) {
            if (count($bytes) + 2 <= $dc) {
                $ver = $v;
                break;
            }
        }
        if ($ver === null || $bytes === []) {
            return null;
        }
        [$dc, $ec] = self::SIZES[$ver];
        $bits = '0100'.sprintf('%08b', count($bytes));
        foreach ($bytes as $b) {
            $bits .= sprintf('%08b', $b);
        }
        $bits .= str_repeat('0', min(4, $dc * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $cw = array_map('bindec', str_split($bits, 8));
        for ($pad = 0; count($cw) < $dc; $pad++) {
            $cw[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }
        $all = array_merge($cw, self::reedSolomon($cw, $ec));
        $n = 17 + 4 * $ver;
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = self::build($ver, $n, $all, $mask);
            $score = self::penalty($m, $n);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $m;
            }
        }

        return $best;
    }

    /** @param list<int> $data @return list<int> */
    private static function reedSolomon(array $data, int $ec): array
    {
        $exp = [];
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        $mul = fn (int $a, int $b) => ($a === 0 || $b === 0) ? 0 : $exp[($log[$a] + $log[$b]) % 255];
        $gen = [1];
        for ($i = 0; $i < $ec; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $g) {
                $next[$j] ^= $g;
                $next[$j + 1] ^= $mul($g, $exp[$i]);
            }
            $gen = $next;
        }
        $rem = array_merge($data, array_fill(0, $ec, 0));
        for ($i = 0; $i < count($data); $i++) {
            $f = $rem[$i];
            if ($f !== 0) {
                foreach ($gen as $j => $g) {
                    $rem[$i + $j] ^= $mul($g, $f);
                }
            }
        }

        return array_slice($rem, count($data));
    }

    /** @param list<int> $cw @return list<list<bool>> */
    private static function build(int $ver, int $n, array $cw, int $mask): array
    {
        $m = array_fill(0, $n, array_fill(0, $n, null));
        $finder = function (int $r, int $c) use (&$m, $n) {
            for ($dr = -1; $dr <= 7; $dr++) {
                for ($dc = -1; $dc <= 7; $dc++) {
                    $rr = $r + $dr;
                    $cc = $c + $dc;
                    if ($rr < 0 || $cc < 0 || $rr >= $n || $cc >= $n) {
                        continue;
                    }
                    $m[$rr][$cc] = ($dr >= 0 && $dr <= 6 && ($dc === 0 || $dc === 6)) || ($dc >= 0 && $dc <= 6 && ($dr === 0 || $dr === 6)) || ($dr >= 2 && $dr <= 4 && $dc >= 2 && $dc <= 4);
                }
            }
        };
        $finder(0, 0);
        $finder($n - 7, 0);
        $finder(0, $n - 7);
        for ($i = 8; $i < $n - 8; $i++) {
            $m[6][$i] = $i % 2 === 0;
            $m[$i][6] = $i % 2 === 0;
        }
        $pos = self::ALIGN[$ver];
        foreach ($pos as $r) {
            foreach ($pos as $c) {
                if (($r === 6 && $c === 6) || ($r === 6 && $c === $pos[1]) || ($r === $pos[1] && $c === 6)) {
                    continue;
                }
                for ($dr = -2; $dr <= 2; $dr++) {
                    for ($dc = -2; $dc <= 2; $dc++) {
                        $m[$r + $dr][$c + $dc] = max(abs($dr), abs($dc)) !== 1;
                    }
                }
            }
        }
        // format information (error correction M = 00) and the dark module
        $fmt = self::formatBits($mask);
        for ($i = 0; $i < 15; $i++) {
            $bit = (($fmt >> $i) & 1) === 1;
            $m[$i < 6 ? $i : ($i < 8 ? $i + 1 : $n - 15 + $i)][8] = $bit;
            $m[8][$i < 8 ? $n - $i - 1 : ($i < 9 ? 15 - $i : 15 - $i - 1)] = $bit;
        }
        $m[$n - 8][8] = true;
        // data, in the zig-zag order
        $bits = '';
        foreach ($cw as $b) {
            $bits .= sprintf('%08b', $b);
        }
        $bi = 0;
        $up = true;
        for ($col = $n - 1; $col > 0; $col -= 2) {
            if ($col === 6) {
                $col--;
            }
            for ($k = 0; $k < $n; $k++) {
                $row = $up ? $n - 1 - $k : $k;
                for ($d = 0; $d < 2; $d++) {
                    $c = $col - $d;
                    if ($m[$row][$c] !== null) {
                        continue;
                    }
                    $bit = ($bits[$bi] ?? '0') === '1';
                    $bi++;
                    $flip = match ($mask) {
                        0 => ($row + $c) % 2 === 0, 1 => $row % 2 === 0, 2 => $c % 3 === 0, 3 => ($row + $c) % 3 === 0,
                        4 => (intdiv($row, 2) + intdiv($c, 3)) % 2 === 0, 5 => ($row * $c) % 2 + ($row * $c) % 3 === 0,
                        6 => (($row * $c) % 2 + ($row * $c) % 3) % 2 === 0, default => (($row + $c) % 2 + ($row * $c) % 3) % 2 === 0,
                    };
                    $m[$row][$c] = $bit !== $flip;
                }
            }
            $up = ! $up;
        }

        return $m;
    }

    private static function formatBits(int $mask): int
    {
        $data = (0b00 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }

        return (($data << 10) | $rem) ^ 0x5412;
    }

    /** The lost-point rules of the library the ticket screens use, so both pick the same mask. @param list<list<bool>> $m */
    private static function penalty(array $m, int $n): int
    {
        $lost = 0;
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                $same = 0;
                for ($dr = -1; $dr <= 1; $dr++) {
                    for ($dc = -1; $dc <= 1; $dc++) {
                        $rr = $r + $dr;
                        $cc = $c + $dc;
                        if (($dr === 0 && $dc === 0) || $rr < 0 || $rr >= $n || $cc < 0 || $cc >= $n) {
                            continue;
                        }
                        if ($m[$r][$c] === $m[$rr][$cc]) {
                            $same++;
                        }
                    }
                }
                if ($same > 5) {
                    $lost += 3 + $same - 5;
                }
            }
        }
        for ($r = 0; $r < $n - 1; $r++) {
            for ($c = 0; $c < $n - 1; $c++) {
                $count = (int) $m[$r][$c] + (int) $m[$r + 1][$c] + (int) $m[$r][$c + 1] + (int) $m[$r + 1][$c + 1];
                if ($count === 0 || $count === 4) {
                    $lost += 3;
                }
            }
        }
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n - 6; $c++) {
                if ($m[$r][$c] && ! $m[$r][$c + 1] && $m[$r][$c + 2] && $m[$r][$c + 3] && $m[$r][$c + 4] && ! $m[$r][$c + 5] && $m[$r][$c + 6]) {
                    $lost += 40;
                }
            }
        }
        for ($c = 0; $c < $n; $c++) {
            for ($r = 0; $r < $n - 6; $r++) {
                if ($m[$r][$c] && ! $m[$r + 1][$c] && $m[$r + 2][$c] && $m[$r + 3][$c] && $m[$r + 4][$c] && ! $m[$r + 5][$c] && $m[$r + 6][$c]) {
                    $lost += 40;
                }
            }
        }
        $dark = 0;
        foreach ($m as $row) {
            $dark += count(array_filter($row));
        }
        $lost += (int) (abs(100 * $dark / $n / $n - 50) / 5) * 10;

        return $lost;
    }
}
