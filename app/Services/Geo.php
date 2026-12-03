<?php

namespace App\Services;

/** The small amount of map arithmetic delivery zones need. */
class Geo
{
    /** Metres between two points on the earth. */
    public static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** "lat,lng" lines to [[lat, lng], …]; null when a line is not a coordinate pair. @return list<array{0: float, 1: float}>|null */
    public static function polygon(string $text): ?array
    {
        $pts = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! preg_match('/^\s*(-?\d{1,3}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $line, $m) || abs((float) $m[1]) > 90 || abs((float) $m[2]) > 180) {
                return null;
            }
            $pts[] = [(float) $m[1], (float) $m[2]];
        }

        return $pts;
    }

    /** Ray casting. */
    public static function inside(float $lat, float $lng, array $poly): bool
    {
        $in = false;
        for ($i = 0, $j = count($poly) - 1; $i < count($poly); $j = $i++) {
            [$yi, $xi] = $poly[$i];
            [$yj, $xj] = $poly[$j];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = ! $in;
            }
        }

        return $in;
    }

    /** "from | fee" lines to [[from, fee], …] sorted by from; null when a line is not two numbers. @return list<array{0: float, 1: float}>|null */
    public static function tiers(string $text): ?array
    {
        $rows = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $p = array_map('trim', explode('|', $line));
            if (count($p) !== 2 || ! is_numeric($p[0]) || ! is_numeric($p[1]) || (float) $p[0] < 0 || (float) $p[1] < 0) {
                return null;
            }
            $rows[] = [(float) $p[0], (float) $p[1]];
        }
        usort($rows, fn ($a, $b) => $a[0] <=> $b[0]);

        return $rows;
    }
}
