<?php

namespace App\Services\Documents;

/** Made-up content for previewing a template before any real record of that type exists. */
final class DocumentSamples
{
    /** @return array<string, mixed> */
    public static function make(string $type): array
    {
        $def = DocumentRegistry::get($type);
        $d = ['number' => 'SAMPLE-0001', 'status' => 'approved', 'date' => now()->format('j M Y'), 'site' => null, 'site_id' => null, 'currency' => 'KES', 'parties' => [], 'meta' => [], 'tables' => [], 'totals' => [], 'notes' => 'Sample note: this preview uses made-up data.', 'void' => false, 'total_cents' => 1234550];
        foreach ($def['fields'] as $k => $f) {
            if ($f['kind'] === 'party') {
                $d['parties'][$k] = [$f['label'].' Name Ltd', 'P.O. Box 123, Nairobi', '+254 700 000 000'];
            } elseif ($f['kind'] === 'meta') {
                $d['meta'][$k] = str_contains($k, 'date') || in_array($k, ['expected', 'needed_by', 'valid_until', 'paid_on', 'opened', 'closed'], true) ? now()->format('j M Y') : 'Sample '.strtolower($f['label']);
            } else {
                $d['totals'][$k] = in_array($k, ['total', 'net', 'balance', 'subtotal'], true) ? '12,345.50' : '1,250.00';
            }
        }
        foreach ($def['tables'] as $tk => $t) {
            $rows = [];
            for ($i = 1; $i <= 4; $i++) {
                $row = [];
                foreach ($t['cols'] as $ck => $c) {
                    $row[$ck] = match (true) {
                        $ck === 'code' => 'STK'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), $ck === 'item' => 'Sample item '.$i, $ck === 'unit' => 'kg', $ck === 'description' => 'Sample line '.$i,
                        $ck === 'employee' => 'Employee '.$i, $ck === 'job' => 'Waiter', str_starts_with($ck, 'd') && strlen($ck) === 2 => $i % 2 ? '08:00-16:00' : '', $ck === 'hours' => '40',
                        $ck === 'expiry' || str_contains($ck, 'date') => now()->addDays(10 * $i)->format('j M Y'),
                        $c['align'] === 'r' => number_format(10 * $i * 12.5, 2), default => 'Sample '.strtolower($c['label']),
                    };
                }
                $rows[] = $row;
            }
            $d['tables'][$tk] = ['rows' => $rows];
        }

        return $d;
    }
}
