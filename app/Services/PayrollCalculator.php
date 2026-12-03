<?php

namespace App\Services;

/**
 * The pay arithmetic, kept free of the database so it can be tested on its own. Money is integer cents; every percentage is applied to cents and
 * rounded half up once per line. The rules (bands, rates, limits, which contributions reduce taxable pay) all come from the dated rate tables
 * passed in; nothing about any country's law is built in.
 */
final class PayrollCalculator
{
    public static function round(float $x): int
    {
        return (int) round($x, 0, PHP_ROUND_HALF_UP);
    }

    private static function pct(int $cents, float $pct): int
    {
        return self::round($cents * $pct / 100);
    }

    /**
     * Progressive tax on one month's taxable pay. Bands are cumulative upper limits in cents (null = no limit) with a percentage each.
     *
     * @param  list<array{up_to_cents: int|null, rate_pct: float|int}>  $bands
     */
    public static function bandedTax(int $taxable, array $bands): int
    {
        $tax = 0.0;
        $prev = 0;
        foreach ($bands as $b) {
            $top = $b['up_to_cents'] ?? PHP_INT_MAX;
            if ($taxable > $prev) {
                $tax += (min($taxable, $top) - $prev) * ((float) $b['rate_pct']) / 100;
            }
            $prev = $top;
            if ($taxable <= $top) {
                break;
            }
        }

        return self::round($tax);
    }

    /**
     * @param  array<string, mixed>  $c  taxable_cents, nontaxable_cents, other_deductions_cents, pays_paye/nssf/shif/housing, personal_relief, insurance_premium_cents, rates{paye,nssf,shif,housing_levy}
     * @return array<string, int>
     */
    public static function compute(array $c): array
    {
        $base = max(0, (int) $c['taxable_cents']);           // the statutory base: taxable earnings
        $r = $c['rates'];
        $nssfEe = $nssfEr = $shif = $housEe = $housEr = 0;
        if ($c['pays_nssf'] ?? true) {
            $capped = isset($r['nssf']['upper_limit_cents']) ? min($base, (int) $r['nssf']['upper_limit_cents']) : $base;
            $nssfEe = self::pct($capped, (float) $r['nssf']['employee_rate_pct']);
            $nssfEr = self::pct($capped, (float) $r['nssf']['employer_rate_pct']);
        }
        if ($c['pays_shif'] ?? true) {
            $shif = self::pct($base, (float) $r['shif']['rate_pct']);
            $shif = max($shif, (int) ($r['shif']['min_cents'] ?? 0));
            if (isset($r['shif']['max_cents'])) {
                $shif = min($shif, (int) $r['shif']['max_cents']);
            }
            $shif = min($shif, $base);
        }
        if ($c['pays_housing'] ?? true) {
            $capped = isset($r['housing_levy']['cap_cents']) ? min($base, (int) $r['housing_levy']['cap_cents']) : $base;
            $housEe = self::pct($capped, (float) $r['housing_levy']['employee_rate_pct']);
            $housEr = self::pct($capped, (float) $r['housing_levy']['employer_rate_pct']);
        }
        $p = $r['paye'];
        $deductible = ($p['deduct_nssf'] ?? false ? $nssfEe : 0) + ($p['deduct_shif'] ?? false ? $shif : 0) + ($p['deduct_housing_levy'] ?? false ? $housEe : 0);
        $after = max(0, $base - $deductible);
        $paye = 0;
        if ($c['pays_paye'] ?? true) {
            $tax = self::bandedTax($after, $p['bands']);
            $relief = ($c['personal_relief'] ?? true) && $tax > 0 ? (int) ($p['personal_relief_cents'] ?? 0) : 0;
            $ins = min(self::pct((int) ($c['insurance_premium_cents'] ?? 0), (float) ($p['insurance_relief_rate_pct'] ?? 0)), (int) ($p['insurance_relief_cap_cents'] ?? 0));
            $paye = max(0, $tax - $relief - ($tax > 0 ? $ins : 0));
        }
        $gross = $base + max(0, (int) $c['nontaxable_cents']);
        $other = max(0, (int) ($c['other_deductions_cents'] ?? 0));
        $net = $gross - $paye - $nssfEe - $shif - $housEe - $other;

        return ['gross_cents' => $gross, 'taxable_cents' => $base, 'taxable_after_cents' => $after, 'paye_cents' => $paye, 'nssf_employee_cents' => $nssfEe, 'nssf_employer_cents' => $nssfEr, 'shif_cents' => $shif,
            'housing_employee_cents' => $housEe, 'housing_employer_cents' => $housEr, 'other_deductions_cents' => $other, 'net_cents' => $net];
    }
}
