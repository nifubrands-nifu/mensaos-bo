<?php

namespace App\Services\Documents;

/**
 * The layout settings of a document template: what they may hold, their defaults, and a cleaner that turns whatever a form
 * posts into safe values (colours, fonts and sizes are whitelisted or clamped, text is trimmed). Nothing here is executed:
 * the renderer escapes every value.
 */
final class TemplateConfig
{
    public const PAPERS = ['a4' => 'A4 (210 × 297 mm)', 'a5' => 'A5 (148 × 210 mm)', 'letter' => 'US Letter', 'legal' => 'US Legal', 'thermal80' => 'Receipt roll 80 mm'];

    public const FONTS = ['sans' => 'Inter / Arial', 'grotesk' => 'Space Grotesk', 'serif' => 'Georgia (serif)', 'mono' => 'Courier (monospace)'];

    public const TABLE_STYLES = ['grid' => 'Grid (all lines)', 'lines' => 'Row lines', 'striped' => 'Striped rows', 'plain' => 'Plain'];

    public const HEADER_LAYOUTS = ['split' => 'Business left, document title right', 'center' => 'Everything centred', 'left' => 'All on the left'];

    /** @return array<string, mixed> */
    public static function defaults(string $type): array
    {
        $def = DocumentRegistry::get($type);

        return [
            'paper' => $def['paper'] ?? 'a4', 'orientation' => $def['orientation'] ?? 'portrait', 'margin_mm' => 14,
            'font' => 'sans', 'font_size' => 11, 'accent' => '#072D59', 'text_color' => '#070D22',
            'header' => ['layout' => 'split', 'show_logo' => true, 'logo_height' => 60, 'logo_side' => 'left', 'name_position' => 'below', 'show_name' => true, 'show_address' => true, 'show_phone' => true,
                'show_email' => true, 'show_pin' => true, 'show_site' => false, 'title_text' => '', 'custom_text' => ''],
            'body' => ['table_style' => 'lines', 'header_fill' => 'light', 'row_numbers' => false, 'show_status' => true, 'amount_in_words' => (bool) ($def['money'] ?? false), 'compact' => false],
            'intro_text' => '',
            'footer' => ['text' => '', 'terms' => '', 'bank_details' => '', 'page_numbers' => true, 'printed_by' => true, 'printed_at' => true],
            'signatures' => ['show' => (bool) ($def['signatures'] ?? false), 'labels' => $def['signatures'] ?? []],
            'watermark' => ['text' => '', 'by_status' => true],
            'fields' => [], 'columns' => [], 'column_order' => [],
        ];
    }

    private static function bool(mixed $v): bool
    {
        return in_array($v, [true, 1, '1', 'on', 'true'], true);
    }

    private static function text(mixed $v, int $max): string
    {
        return mb_substr(trim(str_replace("\r", '', (string) $v)), 0, $max);
    }

    private static function pick(mixed $v, array $allowed, string $fallback): string
    {
        return is_string($v) && array_key_exists($v, $allowed) ? $v : $fallback;
    }

    private static function color(mixed $v, string $fallback): string
    {
        return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $fallback;
    }

    private static function num(mixed $v, int $min, int $max, int $fallback): int
    {
        return is_numeric($v) ? max($min, min($max, (int) $v)) : $fallback;
    }

    /**
     * @param  array<string, mixed>  $in  what the form posted (missing checkboxes count as off)
     * @return array<string, mixed>
     */
    public static function clean(string $type, array $in): array
    {
        $d = self::defaults($type);
        $def = DocumentRegistry::get($type);
        $h = (array) ($in['header'] ?? []);
        $b = (array) ($in['body'] ?? []);
        $f = (array) ($in['footer'] ?? []);
        $w = (array) ($in['watermark'] ?? []);
        $sg = (array) ($in['signatures'] ?? []);

        $labels = [];
        foreach (preg_split('/\R/', (string) ($sg['labels'] ?? '')) ?: [] as $l) {
            $l = self::text($l, 40);
            if ($l !== '' && count($labels) < 6) {
                $labels[] = $l;
            }
        }

        $fields = [];
        foreach ((array) ($in['fields'] ?? []) as $k => $row) {
            if (isset(DocumentRegistry::fields($type)[$k]) && is_array($row)) {
                $fields[$k] = ['show' => self::bool($row['show'] ?? false), 'label' => self::text($row['label'] ?? '', 40)];
            }
        }
        $columns = [];
        $order = [];
        foreach ((array) ($in['columns'] ?? []) as $tk => $cols) {
            $known = DocumentRegistry::columns($type)[$tk] ?? null;
            if ($known === null || ! is_array($cols)) {
                continue;
            }
            foreach ($cols as $ck => $row) {
                if (isset($known[$ck]) && is_array($row)) {
                    $columns[$tk][$ck] = ['show' => self::bool($row['show'] ?? false), 'label' => self::text($row['label'] ?? '', 40)];
                    if (isset($row['pos']) && is_numeric($row['pos'])) {
                        $order[$tk][$ck] = (float) $row['pos'];
                    }
                }
            }
            if (! empty($order[$tk])) {
                asort($order[$tk]);
                $order[$tk] = array_keys($order[$tk]);
            }
        }

        $orientation = self::pick($in['orientation'] ?? null, ['portrait' => 1, 'landscape' => 1], $d['orientation']);
        $paper = self::pick($in['paper'] ?? null, self::PAPERS, $d['paper']);

        return [
            'paper' => $paper, 'orientation' => $paper === 'thermal80' ? 'portrait' : $orientation, 'margin_mm' => self::num($in['margin_mm'] ?? null, 4, 40, $d['margin_mm']),
            'font' => self::pick($in['font'] ?? null, self::FONTS, $d['font']), 'font_size' => self::num($in['font_size'] ?? null, 8, 16, $d['font_size']),
            'accent' => self::color($in['accent'] ?? null, $d['accent']), 'text_color' => self::color($in['text_color'] ?? null, $d['text_color']),
            'header' => ['layout' => self::pick($h['layout'] ?? null, self::HEADER_LAYOUTS, 'split'), 'show_logo' => self::bool($h['show_logo'] ?? false), 'logo_height' => self::num($h['logo_height'] ?? null, 20, 160, 60),
                'logo_side' => self::pick($h['logo_side'] ?? null, ['left' => 1, 'right' => 1], 'left'), 'name_position' => self::pick($h['name_position'] ?? null, ['below' => 1, 'beside' => 1], 'below'), 'show_name' => self::bool($h['show_name'] ?? false), 'show_address' => self::bool($h['show_address'] ?? false),
                'show_phone' => self::bool($h['show_phone'] ?? false), 'show_email' => self::bool($h['show_email'] ?? false), 'show_pin' => self::bool($h['show_pin'] ?? false),
                'show_site' => self::bool($h['show_site'] ?? false), 'title_text' => self::text($h['title_text'] ?? '', 60), 'custom_text' => self::text($h['custom_text'] ?? '', 300)],
            'body' => ['table_style' => self::pick($b['table_style'] ?? null, self::TABLE_STYLES, 'lines'), 'header_fill' => self::pick($b['header_fill'] ?? null, ['accent' => 1, 'light' => 1, 'none' => 1], 'light'),
                'row_numbers' => self::bool($b['row_numbers'] ?? false), 'show_status' => self::bool($b['show_status'] ?? false), 'amount_in_words' => ($def['money'] ?? false) && self::bool($b['amount_in_words'] ?? false),
                'compact' => self::bool($b['compact'] ?? false)],
            'intro_text' => self::text($in['intro_text'] ?? '', 600),
            'footer' => ['text' => self::text($f['text'] ?? '', 300), 'terms' => self::text($f['terms'] ?? '', 1500), 'bank_details' => self::text($f['bank_details'] ?? '', 400),
                'page_numbers' => self::bool($f['page_numbers'] ?? false), 'printed_by' => self::bool($f['printed_by'] ?? false), 'printed_at' => self::bool($f['printed_at'] ?? false)],
            'signatures' => ['show' => self::bool($sg['show'] ?? false), 'labels' => $labels],
            'watermark' => ['text' => self::text($w['text'] ?? '', 20), 'by_status' => self::bool($w['by_status'] ?? false)],
            'fields' => $fields, 'columns' => $columns, 'column_order' => $order,
        ];
    }

    /** A saved config merged over the defaults, so a template saved before a setting existed still renders. */
    public static function merged(string $type, ?array $saved): array
    {
        $d = self::defaults($type);
        $saved ??= [];
        foreach ($saved as $k => $v) {
            $d[$k] = is_array($v) && is_array($d[$k] ?? null) && ! in_array($k, ['fields', 'columns', 'column_order'], true) ? array_replace($d[$k], $v) : $v;
        }

        return $d;
    }
}
