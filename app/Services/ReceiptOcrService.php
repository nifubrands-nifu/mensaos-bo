<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Reads a receipt and suggests the amount, tax, date, receipt number and vendor. It never saves anything itself: the claimant checks and applies the suggestion.
 * Order of attempts: a reading service you set up (Settings ocr_url, optional ocr_key), the text inside a PDF (pdftotext), then Tesseract for pictures. Whatever
 * is not installed is skipped, and the claimant simply types the figures.
 */
class ReceiptOcrService
{
    /** @return array{status: string, fields: array<string, mixed>, text: string} */
    public function extract(string $path, string $mime): array
    {
        $text = '';
        $fields = [];
        try {
            if ((string) Setting::get('ocr_url') !== '') {
                $key = (string) Setting::get('ocr_key');
                $res = Http::timeout(30)->acceptJson()->when($key !== '', fn ($h) => $h->withToken(Crypt::decryptString($key)))->attach('file', file_get_contents($path), basename($path))->post(Setting::get('ocr_url'));
                if ($res->successful()) {
                    $j = $res->json() ?? [];
                    $text = (string) ($j['text'] ?? '');
                    $fields = array_filter(['total' => $j['total'] ?? null, 'tax' => $j['tax'] ?? null, 'date' => $j['date'] ?? null, 'receipt_no' => $j['receipt_no'] ?? null, 'vendor' => $j['vendor'] ?? null], fn ($v) => $v !== null && $v !== '');
                }
            }
            if (! $fields && $text === '') {
                $finder = new ExecutableFinder;
                if ($mime === 'application/pdf' && ($bin = $finder->find('pdftotext'))) {
                    $text = $this->run([$bin, '-layout', '-l', '2', $path, '-'], 20);
                } elseif (str_starts_with($mime, 'image/') && ($bin = $finder->find('tesseract'))) {
                    $text = $this->run([$bin, $path, 'stdout', '--psm', '6'], 40);
                } else {
                    return ['status' => 'unavailable', 'fields' => [], 'text' => ''];
                }
            }
        } catch (\Throwable) {
            return ['status' => 'unreadable', 'fields' => [], 'text' => ''];
        }
        $fields = $fields + $this->parse($text);

        return ['status' => $fields ? 'suggested' : 'unreadable', 'fields' => $fields, 'text' => mb_substr($text, 0, 4000)];
    }

    private function run(array $cmd, int $timeout): string
    {
        $p = new Process($cmd);
        $p->setTimeout($timeout);
        $p->run();

        return $p->isSuccessful() ? $p->getOutput() : '';
    }

    /** Pull the figures out of receipt text. @return array<string, mixed> */
    public function parse(string $text): array
    {
        $text = str_replace("\r", '', $text);
        $out = [];
        $amount = '/(?<![\d.,])(\d{1,3}(?:[, ]\d{3})+\.\d{2}|\d+\.\d{2})(?!\d)/';
        $num = fn (string $s) => (float) str_replace([',', ' '], '', $s);
        $totals = [];
        $taxes = [];
        $all = [];
        foreach (explode("\n", $text) as $line) {
            if (! preg_match_all($amount, $line, $m)) {
                continue;
            }
            $vals = array_map($num, $m[1]);
            $all = array_merge($all, $vals);
            if (preg_match('/\b(vat|tax)\b/i', $line)) {
                $taxes[] = end($vals);
            } elseif (preg_match('/(grand\s*total|total\s*(due|amount|paid|kes|ksh)?|amount\s*(due|paid)|balance\s*due|amt\s*paid)/i', $line) && ! preg_match('/sub\s*-?\s*total/i', $line)) {
                $totals[] = max($vals);
            }
        }
        $total = $totals ? max($totals) : ($all ? max($all) : null);
        if ($total !== null && $total > 0) {
            $out['total'] = number_format($total, 2, '.', '');
        }
        if ($taxes && isset($out['total']) && max($taxes) < (float) $out['total']) {
            $out['tax'] = number_format(max($taxes), 2, '.', '');
        }
        if ($d = $this->date($text)) {
            $out['date'] = $d;
        }
        if (preg_match('/(?:receipt|invoice|inv|rct|trans(?:action)?|etr)\s*(?:(?:no\.?|number|#)\s*[:.#]?|:)\s*([A-Z0-9][A-Z0-9\-\/]{3,24})/i', $text, $m)) {
            $out['receipt_no'] = strtoupper($m[1]);
        }
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (mb_strlen($line) >= 3 && preg_match('/[A-Za-z]{3}/', $line)) {
                $out['vendor'] = mb_substr($line, 0, 80);
                break;
            }
        }

        return $out;
    }

    private function date(string $text): ?string
    {
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $cands = [];
        if (preg_match_all('/\b(20\d{2})[-\/.](0?[1-9]|1[0-2])[-\/.](0?[1-9]|[12]\d|3[01])\b/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $cands[] = [(int) $x[1], (int) $x[2], (int) $x[3]];
            }
        }
        if (preg_match_all('/\b(0?[1-9]|[12]\d|3[01])[-\/.](0?[1-9]|1[0-2])[-\/.](20\d{2})\b/', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $cands[] = [(int) $x[3], (int) $x[2], (int) $x[1]];
            }
        }
        if (preg_match_all('/\b(0?[1-9]|[12]\d|3[01])\s+(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?,?\s+(20\d{2})\b/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $cands[] = [(int) $x[3], $months[strtolower($x[2])], (int) $x[1]];
            }
        }
        foreach ($cands as [$y, $mo, $d]) {
            if (checkdate($mo, $d, $y)) {
                $s = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                if ($s <= Carbon::now()->toDateString()) {
                    return $s;
                }
            }
        }

        return null;
    }
}
