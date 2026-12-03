<?php

namespace App\Services\Reports;

use ZipArchive;

/** CSV and Excel (.xlsx) files from a built report. Excel needs PHP's zip extension; CSV never does. */
final class ReportExporter
{
    public static function excelAvailable(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /** A cell that starts like a formula would run in a spreadsheet; the apostrophe keeps it text. */
    private static function safe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && ! is_numeric($v) ? "'".$v : $v;
    }

    public static function csv(array $r): string
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, [$r['title'], $r['scope']['label'], $r['generated_at']], ',', '"', '');
        fputcsv($f, [], ',', '"', '');
        foreach ($r['kpis'] as $k) {
            fputcsv($f, [self::safe($k['label']), self::plain($k)], ',', '"', '');
        }
        foreach ($r['tables'] as $t) {
            fputcsv($f, [], ',', '"', '');
            fputcsv($f, [self::safe($t['title'])], ',', '"', '');
            fputcsv($f, array_map(fn ($c) => self::safe($c['label']), $t['columns']), ',', '"', '');
            foreach ($t['rows'] as $row) {
                fputcsv($f, array_map(fn ($c) => self::safe($row[$c['key']] ?? ''), $t['columns']), ',', '"', '');
            }
            if ($t['totals']) {
                fputcsv($f, array_map(fn ($c) => self::safe($t['totals'][$c['key']] ?? ''), $t['columns']), ',', '"', '');
            }
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);

        return $out;
    }

    private static function plain(array $k): string
    {
        return $k['kind'] === 'money' ? number_format($k['value'] / 100, 2, '.', '') : (string) $k['value'];
    }

    /** @return string the path of a temporary .xlsx file */
    public static function xlsx(array $r): string
    {
        $sheets = [['Summary', array_merge([[$r['title']], [$r['scope']['label']], []], array_map(fn ($k) => [$k['label'], $k['kind'] === 'money' ? $k['value'] / 100 : $k['value']], $r['kpis']))]];
        foreach ($r['tables'] as $t) {
            $rows = [array_map(fn ($c) => $c['label'], $t['columns'])];
            foreach ($t['rows'] as $row) {
                $rows[] = array_map(fn ($c) => $row[$c['key']] ?? '', $t['columns']);
            }
            if ($t['totals']) {
                $rows[] = array_map(fn ($c) => $t['totals'][$c['key']] ?? '', $t['columns']);
            }
            $sheets[] = [$t['title'], $rows];
        }
        $path = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
        $z = new ZipArchive;
        $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $names = [];
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($sheets as $i => [$title, $rows]) {
            $n = $i + 1;
            $name = self::sheetName($title, $names);
            $names[] = $name;
            $z->addFromString("xl/worksheets/sheet$n.xml", self::sheet($rows));
            $ct .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="'.htmlspecialchars($name, ENT_XML1).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rel .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        }
        $z->addFromString('[Content_Types].xml', $ct.'</Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $z->addFromString('xl/workbook.xml', $wb.'</sheets></workbook>');
        $z->addFromString('xl/_rels/workbook.xml.rels', $rel.'</Relationships>');
        $z->close();

        return $path;
    }

    private static function sheetName(string $t, array $used): string
    {
        $n = trim(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $t), 0, 31)) ?: 'Sheet';
        $base = $n;
        for ($i = 2; in_array($n, $used, true); $i++) {
            $n = mb_substr($base, 0, 28).' '.$i;
        }

        return $n;
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private static function sheet(array $rows): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach (array_values($rows) as $ri => $row) {
            $x .= '<row r="'.($ri + 1).'">';
            foreach (array_values($row) as $ci => $v) {
                $ref = self::col($ci).($ri + 1);
                if (is_int($v) || is_float($v)) {
                    $x .= '<c r="'.$ref.'"><v>'.$v.'</v></c>';
                } elseif ($v !== '' && $v !== null) {
                    $x .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v), ENT_XML1).'</t></is></c>';
                }
            }
            $x .= '</row>';
        }

        return $x.'</sheetData></worksheet>';
    }
}
