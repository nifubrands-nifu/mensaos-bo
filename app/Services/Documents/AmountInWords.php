<?php

namespace App\Services\Documents;

/** "KES 1,250.50" as words, for vouchers and invoices: "Kenya Shillings One Thousand Two Hundred and Fifty and 50/100 only". */
final class AmountInWords
{
    private const NAMES = ['KES' => 'Kenya Shillings', 'USD' => 'US Dollars', 'EUR' => 'Euros', 'GBP' => 'Pounds Sterling', 'UGX' => 'Uganda Shillings', 'TZS' => 'Tanzania Shillings'];

    private const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];

    private const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    public static function format(int $cents, string $currency): string
    {
        $cents = abs($cents);
        $whole = intdiv($cents, 100);
        $rest = $cents % 100;
        $name = self::NAMES[strtoupper($currency)] ?? strtoupper($currency);
        $words = $whole === 0 ? 'Zero' : self::number($whole);

        return trim($name.' '.$words.($rest ? sprintf(' and %02d/100', $rest) : '').' only');
    }

    private static function number(int $n): string
    {
        if ($n < 20) {
            return self::ONES[$n];
        }
        if ($n < 100) {
            return self::TENS[intdiv($n, 10)].($n % 10 ? ' '.self::ONES[$n % 10] : '');
        }
        if ($n < 1000) {
            return self::ONES[intdiv($n, 100)].' Hundred'.($n % 100 ? ' and '.self::number($n % 100) : '');
        }
        foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'] as $size => $label) {
            if ($n >= $size) {
                $r = $n % $size;

                return self::number(intdiv($n, $size)).' '.$label.($r ? ($r < 100 ? ' and ' : ' ').self::number($r) : '');
            }
        }

        return (string) $n;
    }
}
