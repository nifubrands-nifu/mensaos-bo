<?php

namespace App\Support;

/**
 * A plain PDF with one A5 page per ticket. Written by hand (no library needed). Text uses the built-in Helvetica fonts, so accents are
 * reduced to plain letters. Each ticket may carry a `design` (see TicketDesign): layout classic|banner|poster, an accent colour and up to
 * three JPEG pictures (logo, background, feature). The logo is always printed first, at the very top of the page.
 */
final class TicketPdf
{
    private static float $w = 420.0;

    private static float $h = 595.0;

    /** @var list<array{name: string, bytes: string, w: int, h: int, obj: int}> */
    private static array $images = [];

    /** @param list<array<string, mixed>> $tickets */
    public static function make(array $tickets): string
    {
        self::$images = [];
        $objs = [];
        $kids = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[5] = '<< /Type /ExtGState /ca 0.42 >>';
        $objs[6] = '<< /Type /ExtGState /ca 0.94 >>';
        $n = 7;
        $pages = [];
        foreach ($tickets as $t) {
            $used = [];
            $d0 = (array) ($t['design'] ?? []);
            if (($d0['layout'] ?? '') === 'standard') {
                self::$w = 640.0;
                self::$h = 270.0;
            } else {
                self::$w = 420.0;
                self::$h = 595.0;
            }
            $content = self::page($t, $used);
            $pages[] = [$content, $used, self::$w, self::$h];
        }
        // pictures first, so the page objects can name them
        $imgObj = [];
        foreach (self::$images as $i => $im) {
            $objs[$n] = '<< /Type /XObject /Subtype /Image /Width '.$im['w'].' /Height '.$im['h'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($im['bytes'])." >>\nstream\n".$im['bytes']."\nendstream";
            $imgObj[$im['name']] = $n;
            $n++;
        }
        foreach ($pages as [$content, $used, $pw, $ph]) {
            $xo = '';
            foreach (array_unique($used) as $nm) {
                $xo .= "/$nm ".$imgObj[$nm].' 0 R ';
            }
            $objs[$n] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
            $objs[$n + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.$pw.' '.$ph.'] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /ExtGState << /GS1 5 0 R /GS2 6 0 R >> '.($xo !== '' ? "/XObject << $xo>> " : '').'>> /Contents '.$n.' 0 R >>';
            $kids[] = ($n + 1).' 0 R';
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objs);
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $body) {
            $offsets[$i] = strlen($out);
            $out .= "$i 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref'."\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out.'trailer'."\n<< /Size ".(count($objs) + 1).' /Root 1 0 R >>'."\nstartxref\n$xref\n%%EOF\n";
    }

    private static function esc(string $s): string
    {
        $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: preg_replace('/[^\x20-\x7E]/', '', $s);
        $s = preg_replace('/[^\x20-\x7E]/', '', (string) $s);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) $s);
    }

    private static function text(string $s, float $x, float $y, float $size, bool $bold = false, ?float $maxChars = null, string $rgb = '0 g'): string
    {
        $s = self::esc($s);
        if ($maxChars && strlen($s) > $maxChars) {
            $s = substr($s, 0, (int) $maxChars - 1).'.';
        }

        return sprintf("%s BT /%s %.1F Tf %.1F %.1F Td (%s) Tj ET\n", $rgb, $bold ? 'F2' : 'F1', $size, $x, self::$h - $y, $s);
    }

    /** A filled rectangle, y measured from the top. */
    private static function rect(float $x, float $yTop, float $w, float $h, string $fill, ?string $gs = null): string
    {
        return ($gs ? "q /$gs gs " : 'q ').$fill.sprintf(" %.2F %.2F %.2F %.2F re f Q\n", $x, self::$h - $yTop - $h, $w, $h);
    }

    private static function rgb(string $hex, bool $stroke = false): string
    {
        $hex = ltrim($hex, '#');
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '21594D';
        }
        $v = array_map(fn ($p) => round(hexdec($p) / 255, 3), str_split($hex, 2));

        return implode(' ', $v).($stroke ? ' RG' : ' rg');
    }

    private static function register(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if (! $info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) {
            return null;
        }
        foreach (self::$images as $im) {
            if ($im['bytes'] === $bytes) {
                return $im;
            }
        }
        $im = ['name' => 'Im'.(count(self::$images) + 1), 'bytes' => $bytes, 'w' => (int) $info[0], 'h' => (int) $info[1], 'obj' => 0];
        self::$images[] = $im;

        return $im;
    }

    /** Draws a picture filling the box (cropped to fit), clipped to the box. @param list<string> $used */
    private static function cover(?string $bytes, float $x, float $yTop, float $w, float $h, array &$used): string
    {
        $im = $bytes ? self::register($bytes) : null;
        if (! $im) {
            return '';
        }
        $used[] = $im['name'];
        $s = max($w / $im['w'], $h / $im['h']);
        $dw = $im['w'] * $s;
        $dh = $im['h'] * $s;
        $ox = $x - ($dw - $w) / 2;
        $oy = self::$h - $yTop - $h - ($dh - $h) / 2;

        return sprintf("q %.2F %.2F %.2F %.2F re W n %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $x, self::$h - $yTop - $h, $w, $h, $dw, $dh, $ox, $oy, $im['name']);
    }

    /** Draws a picture whole inside the box, left aligned. @param list<string> $used */
    private static function fit(?string $bytes, float $x, float $yTop, float $w, float $h, array &$used): string
    {
        $im = $bytes ? self::register($bytes) : null;
        if (! $im) {
            return '';
        }
        $used[] = $im['name'];
        $s = min($w / $im['w'], $h / $im['h']);
        $dw = $im['w'] * $s;
        $dh = $im['h'] * $s;

        return sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $dw, $dh, $x, self::$h - $yTop - $h + ($h - $dh) / 2, $im['name']);
    }

    /** @param array<string, mixed> $t @param list<string> $used */
    private static function page(array $t, array &$used): string
    {
        $d = (array) ($t['design'] ?? []);
        if (($d['layout'] ?? '') === 'standard') {
            return self::standard($t, $d, $used);
        }
        $layout = in_array($d['layout'] ?? '', ['classic', 'banner', 'poster'], true) ? $d['layout'] : 'classic';
        $accent = (string) ($d['accent'] ?? '#21594D');
        $logo = $d['logo'] ?? null;
        $feature = $d['feature'] ?? ($d['background'] ?? null);
        $bg = $d['background'] ?? ($d['feature'] ?? null);
        $c = '';

        // page background
        if ($layout === 'poster') {
            $c .= self::rect(0, 0, self::$w, self::$h, self::rgb($accent));
            $c .= self::cover($bg, 0, 0, self::$w, self::$h, $used);
        }
        // 1. THE LOGO STRIP: always the first thing on the page
        $c .= self::rect(0, 0, self::$w, 64, '1 1 1 rg');
        if ($logo && ($d['show_logo'] ?? true)) {
            $c .= self::fit($logo, 24, 10, 170, 44, $used);
            $c .= self::text($t['site'], 400 - min(190, strlen($t['site']) * 5.4), 36, 10, false, 36, '0.3 g');
        } else {
            $c .= self::text($t['site'], 24, 38, 15, true, 34, '0.1 g');
        }
        // 2. THE HEADER: the event
        if ($layout === 'banner' || $layout === 'poster') {
            if ($layout === 'banner') {
                $c .= self::rect(0, 64, self::$w, 148, self::rgb($accent));
                $c .= self::cover($feature, 0, 64, self::$w, 148, $used);
            }
            $c .= self::rect(0, 64, self::$w, 148, '0 0 0 rg', 'GS1');
        } else {
            $c .= self::rect(0, 64, self::$w, 86, self::rgb($accent));
        }
        $titleY = $layout === 'classic' ? 112 : 168;
        $c .= self::text($t['event'], 24, $titleY, 22, true, 30, '1 g');
        if (($t['tagline'] ?? '') !== '') {
            $c .= self::text($t['tagline'], 24, $titleY + 22, 11, false, 62, '1 g');
        }
        // 3. THE DETAILS, on a white panel for the poster so they stay readable over the picture
        $y0 = $layout === 'classic' ? 166 : 228;
        if ($layout === 'poster') {
            $c .= self::rect(14, 220, self::$w - 28, self::$h - 234, '1 1 1 rg', 'GS2');
        }
        $c .= self::text($t['when'], 28, $y0 + 6, 12, true, 52, '0 g');
        $c .= self::text($t['where'], 28, $y0 + 22, 11, false, 56, '0.2 g');
        $c .= self::text(strtoupper($t['kind']).' - '.$t['type'], 28, $y0 + 48, 14, true, 38, self::rgb($accent));
        $y = $y0 + 64;
        if ($t['note'] !== '') {
            $c .= self::text($t['note'], 28, $y, 10, false, 62, '0.2 g');
            $y += 15;
        }
        $c .= self::text('Guest: '.$t['holder'], 28, $y, 12, false, 50, '0 g');
        $y += 18;
        foreach (array_slice($t['lines'], 0, 4) as $line) {
            $c .= self::text($line, 36, $y, 10, false, 60, '0.15 g');
            $y += 13;
        }
        // 4. THE QR
        $m = QrCode::matrix($t['code']);
        $size = 120.0;
        $x0 = (self::$w - $size) / 2;
        $y1 = max($y + 6, 388.0);
        if ($m) {
            $cell = $size / count($m);
            $c .= "0 g\n";
            foreach ($m as $r => $row) {
                foreach ($row as $col => $dark) {
                    if ($dark) {
                        $c .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x0 + $col * $cell, self::$h - $y1 - ($r + 1) * $cell, $cell + 0.15, $cell + 0.15);
                    }
                }
            }
        }
        $c .= self::text($t['code'], ($x0 + $size / 2) - strlen($t['code']) * 6.0, $y1 + $size + 18, 18, true, null, '0 g');
        if (($d['footer'] ?? '') !== '') {
            $c .= self::text((string) $d['footer'], 28, 556, 8, false, 92, '0.25 g');
        }
        $c .= self::text('Order '.$t['order'].' - Show this code at the entrance. One use only.', 28, 574, 8, false, 90, '0.25 g');

        return $c;
    }
    /** A mix of the colour with white; $k 0 = the colour, 1 = white. */
    private static function tint(string $hex, float $k): string
    {
        $hex = ltrim($hex, '#');
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '21594D';
        }
        $v = array_map(fn ($p) => round((hexdec($p) + (255 - hexdec($p)) * $k) / 255, 3), str_split($hex, 2));

        return implode(' ', $v).' rg';
    }

    /** A filled polygon; points are [x, yFromTop] pairs. */
    private static function poly(array $pts, string $fill): string
    {
        $o = 'q '.$fill.' ';
        foreach ($pts as $i => [$x, $y]) {
            $o .= sprintf('%.2F %.2F %s ', $x, self::$h - $y, $i === 0 ? 'm' : 'l');
        }

        return $o."h f Q\n";
    }

    private static function qr(string $code, float $x, float $yTop, float $size): string
    {
        $m = QrCode::matrix($code);
        $c = "0 g\n";
        if ($m) {
            $cell = $size / count($m);
            foreach ($m as $r => $row) {
                foreach ($row as $col => $dark) {
                    if ($dark) {
                        $c .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x + $col * $cell, self::$h - $yTop - ($r + 1) * $cell, $cell + 0.15, $cell + 0.15);
                    }
                }
            }
        }

        return $c;
    }

    /**
     * The standard ticket: landscape, a colour block with a diagonal edge on the left (the event picture sits in it), the event in the middle,
     * and a perforated stub on the right that repeats the title, date and type with the QR. Branding is only the colour and the logo.
     *
     * @param array<string, mixed> $t @param array<string, mixed> $d @param list<string> $used
     */
    private static function standard(array $t, array $d, array &$used): string
    {
        $accent = (string) ($d['accent'] ?? '#21594D');
        $logo = $d['logo'] ?? null;
        $feature = $d['feature'] ?? ($d['background'] ?? null);
        $c = '';
        $sx = 462.0;   // where the stub starts
        // colour blocks with a diagonal edge
        $c .= self::poly([[0, 0], [176, 0], [128, 270], [0, 270]], self::rgb($accent));
        $c .= self::poly([[176, 0], [214, 0], [166, 270], [128, 270]], self::tint($accent, 0.55));
        $c .= self::poly([[214, 0], [236, 0], [188, 270], [166, 270]], self::tint($accent, 0.82));
        if ($feature) {
            $c .= self::rect(15, 62, 100, 146, '1 1 1 rg');
            $c .= self::cover($feature, 18, 65, 94, 140, $used);
        } else {
            $c .= self::rect(15, 62, 100, 146, self::tint($accent, 0.25));
            $c .= self::text('YOUR', 40, 128, 13, true, null, '1 g');
            $c .= self::text('PICTURE', 33, 146, 13, true, null, '1 g');
        }
        // the logo, always first: top of the middle panel, else the site name
        $bx = 248.0;
        if ($logo && ($d['show_logo'] ?? true)) {
            $c .= self::fit($logo, $bx, 14, 150, 38, $used);
        } else {
            $c .= self::text($t['site'], $bx, 36, 13, true, 28, '0.1 g');
        }
        $c .= self::text('EVENT TICKET', $bx, 76, 9, true, null, self::rgb($accent));
        $c .= self::text($t['event'], $bx, 104, 22, true, 24, '0.08 g');
        if (($t['tagline'] ?? '') !== '') {
            $c .= self::text($t['tagline'], $bx, 122, 10, false, 44, '0.35 g');
        }
        $c .= self::text($t['when'], $bx, 148, 12, true, 34, '0 g');
        $c .= self::text($t['where'], $bx, 164, 10, false, 42, '0.25 g');
        $c .= self::text($t['holder'] !== '' ? 'Guest: '.$t['holder'] : '', $bx, 184, 10, false, 40, '0.2 g');
        // the badge: what this ticket is
        $label = strtoupper($t['type']);
        $bw = min(205.0, 22 + strlen($label) * 7.2);
        $c .= self::rect($bx, 196, $bw, 26, self::rgb($accent));
        $c .= self::text($label, $bx + 11, 213, 11, true, 28, '1 g');
        if (($t['note'] ?? '') !== '') {
            $c .= self::text($t['note'], $bx, 238, 8, false, 54, '0.3 g');
        }
        $c .= self::text(($d['footer'] ?? '') !== '' ? (string) $d['footer'] : 'Show this code at the entrance. One use only.', $bx, 256, 7, false, 70, '0.4 g');
        // the perforation
        $c .= "q [4 3] 0 d 0.6 G 0.9 w ".sprintf('%.2F %.2F m %.2F %.2F l S', $sx, 0, $sx, self::$h)." Q\n";
        $c .= self::poly([[$sx - 7, 0], [$sx + 7, 0], [$sx, 7]], '1 1 1 rg');
        $c .= self::poly([[$sx - 7, 270], [$sx + 7, 270], [$sx, 263]], '1 1 1 rg');
        // the stub
        $c .= self::rect($sx + 1, 0, 640 - $sx - 1, 8, self::rgb($accent));
        $c .= self::text($t['event'], $sx + 16, 34, 11, true, 24, '0.08 g');
        $c .= self::text($t['when'], $sx + 16, 50, 8, false, 34, '0.3 g');
        $c .= self::text($t['type'], $sx + 16, 64, 8, true, 34, self::rgb($accent));
        $c .= self::qr($t['code'], $sx + 34, 82, 110);
        $c .= self::text($t['code'], $sx + 89 - strlen($t['code']) * 5.2, 214, 15, true, null, '0 g');
        $c .= self::text('Order '.$t['order'], $sx + 16, 240, 7, false, 34, '0.4 g');

        return $c;
    }
}
