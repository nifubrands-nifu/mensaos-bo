<?php

namespace App\Services\Documents;

use App\Models\User;

/** Prepares everything the print page needs from a built document and a template's settings, then renders the HTML. */
final class DocumentRenderer
{
    private const FONT_CSS = ['sans' => "Inter, 'Helvetica Neue', Arial, sans-serif", 'grotesk' => "'Space Grotesk', Inter, Arial, sans-serif", 'serif' => "Georgia, 'Times New Roman', serif", 'mono' => "'Courier New', Courier, monospace"];

    private const PAPER_CSS = ['a4' => '210mm 297mm', 'a5' => '148mm 210mm', 'letter' => '8.5in 11in', 'legal' => '8.5in 14in', 'thermal80' => '80mm auto'];

    /**
     * @param  array<string, mixed>  $doc  from DocumentBuilders
     * @param  array<string, mixed>  $cfg  TemplateConfig::merged
     * @param  array<string, mixed>  $opts  toolbar (bool), templates (list of id=>name), current (id), back (url), sample (bool)
     */
    public static function html(string $type, array $doc, array $cfg, ?User $user, array $opts = []): string
    {
        return view('documents.render', self::model($type, $doc, $cfg, $user, $opts))->render();
    }

    /** @return array<string, mixed> */
    public static function model(string $type, array $doc, array $cfg, ?User $user, array $opts = []): array
    {
        $def = DocumentRegistry::get($type);
        $biz = DocumentService::business();
        $site = $doc['site'] ?? null;
        $fieldCfg = (array) ($cfg['fields'] ?? []);
        $tokens = ['{company}' => $biz['company_name'], '{number}' => (string) ($doc['number'] ?? ''), '{date}' => (string) ($doc['date'] ?? ''), '{site}' => (string) ($site->name ?? ''), '{title}' => (string) ($def['title'] ?? ''),
            '{printed_by}' => (string) ($user->name ?? ''), '{printed_at}' => now(config('app.timezone'))->format('j M Y H:i')];
        $sub = fn (?string $t) => $t === null || $t === '' ? '' : strtr($t, $tokens);

        $parties = $meta = $totals = [];
        foreach (DocumentRegistry::fields($type) as $key => $f) {
            $c = $fieldCfg[$key] ?? ['show' => true, 'label' => ''];
            if (empty($c['show'])) {
                continue;
            }
            $label = ($c['label'] ?? '') !== '' ? $c['label'] : $f['label'];
            if ($f['kind'] === 'party') {
                $lines = array_values(array_filter((array) ($doc['parties'][$key] ?? []), fn ($l) => $l !== null && $l !== ''));
                if ($lines) {
                    $parties[] = ['label' => $label, 'lines' => $lines];
                }
            } elseif ($f['kind'] === 'meta') {
                $v = (string) ($doc['meta'][$key] ?? '');
                if ($v !== '') {
                    $meta[] = ['label' => $label, 'value' => $v];
                }
            } else {
                $v = (string) ($doc['totals'][$key] ?? '');
                if ($v !== '') {
                    $totals[] = ['key' => $key, 'label' => $label, 'value' => $v, 'strong' => in_array($key, ['total', 'net', 'balance'], true)];
                }
            }
        }

        $tables = [];
        foreach (($def['tables'] ?? []) as $tk => $t) {
            $rows = (array) ($doc['tables'][$tk]['rows'] ?? []);
            $dyn = (array) ($doc['tables'][$tk]['labels'] ?? []);
            $order = (array) ($cfg['column_order'][$tk] ?? []);
            $keys = array_keys($t['cols']);
            $base = $keys;
            $rank = fn ($k) => ($i = array_search($k, $order, true)) !== false ? $i : 1000 + array_search($k, $base, true);
            usort($keys, fn ($a, $b) => $rank($a) <=> $rank($b));
            $cols = [];
            foreach ($keys as $ck) {
                $c = $cfg['columns'][$tk][$ck] ?? ['show' => true, 'label' => ''];
                if (empty($c['show'])) {
                    continue;
                }
                $label = $dyn[$ck] ?? (($c['label'] ?? '') !== '' ? $c['label'] : $t['cols'][$ck]['label']);
                $cols[] = ['key' => $ck, 'label' => $label, 'align' => $t['cols'][$ck]['align']];
            }
            if (! $cols || (! $rows && count($def['tables']) > 1)) {
                continue;
            }
            $tables[] = ['key' => $tk, 'title' => $t['title'], 'cols' => $cols, 'rows' => $rows];
        }

        $status = (string) ($doc['status'] ?? '');
        $wm = (string) ($cfg['watermark']['text'] ?? '');
        if ($wm === '' && ! empty($cfg['watermark']['by_status'])) {
            $wm = ! empty($doc['void']) ? 'VOID' : ($status === 'draft' ? 'DRAFT' : '');
        }
        $h = (array) $cfg['header'];
        $addr = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $biz['company_address']) ?: [])));
        $contact = array_values(array_filter([! empty($h['show_phone']) && $biz['company_phone'] !== '' ? $biz['company_phone'] : null, ! empty($h['show_email']) && $biz['company_email'] !== '' ? $biz['company_email'] : null,
            ! empty($h['show_pin']) && $biz['company_pin'] !== '' ? 'PIN '.$biz['company_pin'] : null]));
        $words = ! empty($cfg['body']['amount_in_words']) && isset($doc['total_cents']) && $doc['total_cents'] !== null ? AmountInWords::format((int) $doc['total_cents'], (string) ($doc['currency'] ?? 'KES')) : null;
        $paper = (string) $cfg['paper'];
        $thermal = $paper === 'thermal80';

        return ['type' => $type, 'doc' => $doc, 'cfg' => $cfg, 'title' => $h['title_text'] !== '' ? $sub($h['title_text']) : (string) ($def['title'] ?? 'Document'), 'biz' => $biz, 'logo' => ! empty($h['show_logo']) ? DocumentService::logoUri() : null,
            'addr' => ! empty($h['show_address']) ? $addr : [], 'contact' => $contact, 'siteName' => ! empty($h['show_site']) && $site ? $site->name : null, 'parties' => $parties, 'meta' => $meta, 'totals' => $totals, 'tables' => $tables,
            'words' => $words, 'watermark' => $wm, 'intro' => $sub($cfg['intro_text']), 'customText' => $sub($h['custom_text']), 'footerText' => $sub($cfg['footer']['text']), 'terms' => $sub($cfg['footer']['terms']), 'bank' => $sub($cfg['footer']['bank_details']),
            'sigLabels' => ! empty($cfg['signatures']['show']) ? ($cfg['signatures']['labels'] ?: ($def['signatures'] ?? [])) : [], 'printedBy' => ! empty($cfg['footer']['printed_by']) && $user ? $user->name : null,
            'printedAt' => ! empty($cfg['footer']['printed_at']) ? $tokens['{printed_at}'] : null, 'font' => self::FONT_CSS[$cfg['font']] ?? self::FONT_CSS['sans'], 'pageSize' => self::PAPER_CSS[$paper] ?? self::PAPER_CSS['a4'], 'thermal' => $thermal,
            'landscape' => $cfg['orientation'] === 'landscape' && ! $thermal, 'opts' => $opts, 'statusLabel' => ucfirst(str_replace('_', ' ', $status))];
    }
}
