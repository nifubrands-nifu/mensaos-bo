<?php

namespace App\Services;

use App\Models\BrandImage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * How the guest pages look: the online reservation page of a site, and the QR menu / online ordering page of a website.
 * A venue sets its colours, font, shape and layout, and adds a logo, a cover picture and a gallery. Pictures are checked by content
 * (png, jpeg, webp, never svg), re-drawn at a sensible size and kept in the database, like the other brand pictures.
 */
class GuestBrandService
{
    public const FONTS = ['modern' => 'Modern (Inter)', 'elegant' => 'Elegant (serif)', 'friendly' => 'Friendly (rounded)', 'classic' => 'Classic (system)'];

    public const RADII = ['sharp' => 'Square corners', 'soft' => 'Softly rounded', 'round' => 'Very round'];

    public const MODES = ['auto' => 'Follow the guest\'s phone (light or dark)', 'light' => 'Always light', 'dark' => 'Always dark'];

    public const LAYOUTS = ['list' => 'List with small pictures', 'grid' => 'Two-column picture grid', 'cards' => 'Large picture cards'];

    public const ROLES = ['logo', 'cover', 'gallery'];

    public const MAX_GALLERY = 12;

    private const MAX_BYTES = 8_388_608;

    private const TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    private const FONT_CSS = [
        'modern' => ['Inter', 'Inter:wght@400;500;600;700', '"Space Grotesk",Inter'],
        'elegant' => ['"Playfair Display",Georgia,serif', 'Playfair+Display:wght@500;700&family=Lora:wght@400;600', 'Lora,Georgia,serif'],
        'friendly' => ['Nunito,"Segoe UI",sans-serif', 'Nunito:wght@400;600;700;800', 'Nunito,"Segoe UI",sans-serif'],
        'classic' => ['system-ui,-apple-system,"Segoe UI",sans-serif', null, 'Georgia,"Times New Roman",serif'],
    ];

    private const RADIUS_PX = ['sharp' => [4, 2], 'soft' => [14, 10], 'round' => [24, 99]];

    /** Clean design settings from raw input (a form, or the stored JSON). Unknown or invalid values fall back to the defaults. */
    public static function clean(array $in): array
    {
        $hex = fn ($v, $d) => preg_match('/^#[0-9a-fA-F]{6}$/', (string) $v) ? strtolower((string) $v) : $d;
        $text = fn ($k, $max) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);

        return [
            'color' => $hex($in['color'] ?? null, '#072d59'),
            'accent' => $hex($in['accent'] ?? null, '#fd6e88'),
            'mode' => array_key_exists($in['mode'] ?? '', self::MODES) ? $in['mode'] : 'auto',
            'font' => array_key_exists($in['font'] ?? '', self::FONTS) ? $in['font'] : 'modern',
            'radius' => array_key_exists($in['radius'] ?? '', self::RADII) ? $in['radius'] : 'soft',
            'layout' => array_key_exists($in['layout'] ?? '', self::LAYOUTS) ? $in['layout'] : 'list',
            'headline' => $text('headline', 120), 'about' => $text('about', 600), 'hours' => $text('hours', 200), 'address' => $text('address', 200), 'phone' => $text('phone', 40),
            'show_gallery' => filter_var($in['show_gallery'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function forSite(int $siteId): array
    {
        $v = \App\Models\Setting::get('guest_brand.'.$siteId);

        return self::clean(is_array($v) ? $v : []);
    }

    public function saveSite(User $by, \App\Models\Site $site, array $in): array
    {
        $this->allow($by, 'site', $site->id);
        $clean = self::clean($in);
        \App\Models\Setting::put('guest_brand.'.$site->id, $clean);
        Audit::record('guest_brand.site', 'site', $site->id, null, ['accent' => $clean['accent'], 'font' => $clean['font'], 'mode' => $clean['mode']], null, $site->id);

        return $clean;
    }

    /** Colours and shapes as CSS for the guest page (overrides the base page variables). */
    public static function css(array $d): string
    {
        $d = self::clean($d);
        [$card, $btn] = self::RADIUS_PX[$d['radius']];
        $font = self::FONT_CSS[$d['font']];
        $ink = self::inkFor($d['accent']);
        $css = ':root{--brand:'.$d['color'].';--accent:'.$d['accent'].';--accent-ink:'.$ink.';--r:'.$card.'px;--rb:'.$btn.'px;--font:'.$font[0].';--head:'.$font[2].'}';
        $light = '--ink:#0B1633;--muted:#4A5873;--line:#DDE7EF;--bg:#F7F8FA;--card:#fff;';
        $dark = '--ink:#EAF0F6;--muted:#9FB0C3;--line:#27384d;--bg:#0c1522;--card:#142133;';
        if ($d['mode'] === 'light') {
            $css .= ':root{'.$light.'color-scheme:light}';
        } elseif ($d['mode'] === 'dark') {
            $css .= ':root{'.$dark.'color-scheme:dark}';
        }

        return $css;
    }

    /** [body stack, Google font family or null, heading stack] for a font key. */
    public static function fontStack(string $font): array
    {
        return self::FONT_CSS[$font] ?? self::FONT_CSS['modern'];
    }

    /** The font stylesheet link for the chosen font, or ''. */
    public static function fontLink(array $d): string
    {
        $f = self::FONT_CSS[self::clean($d)['font']][1];

        return $f ? 'https://fonts.googleapis.com/css2?family='.$f.'&display=swap' : '';
    }

    public static function inkFor(string $hex): string
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x') + [0, 0, 0];

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#070d22' : '#ffffff';
    }

    // ------------------------------------------------------------------ pictures

    /** @return array{logo: ?BrandImage, cover: ?BrandImage, gallery: Collection<int, BrandImage>} (without the picture data) */
    public static function images(string $type, int $ownerId): array
    {
        try {
            $all = BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->orderBy('sort')->orderBy('id')->get(['id', 'owner_type', 'owner_id', 'role', 'caption', 'sort', 'mime', 'sha1', 'width', 'height', 'updated_at']);
        } catch (\Throwable) {
            $all = collect();    // before migrating, the guest pages must still render
        }

        return ['logo' => $all->firstWhere('role', 'logo'), 'cover' => $all->firstWhere('role', 'cover'), 'gallery' => $all->where('role', 'gallery')->values()];
    }

    public function upload(User $by, string $type, int $ownerId, int $siteId, string $role, UploadedFile $file, ?string $caption = null): BrandImage
    {
        return $this->store($by, $type, $ownerId, $siteId, $role, (string) @file_get_contents($file->getRealPath()), $caption);
    }

    public function store(User $by, string $type, int $ownerId, int $siteId, string $role, string $bytes, ?string $caption = null): BrandImage
    {
        $this->allow($by, $type, $siteId);
        if (! in_array($role, self::ROLES, true) || ! in_array($type, ['site', 'website', 'event'], true) || ($type === 'event' && $role !== 'cover')) {
            throw new ApiError('Unknown picture kind.', 'BAD_KIND', 422);
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ApiError('The picture must be an image of at most 8 MB.', 'IMAGE_SIZE', 422);
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info['mime'] ?? '', self::TYPES, true)) {
            throw new ApiError('Use a PNG, JPEG or WebP picture.', 'IMAGE_TYPE', 422);
        }
        if ($role === 'gallery' && BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->where('role', 'gallery')->count() >= self::MAX_GALLERY) {
            throw new ApiError('A gallery can hold up to '.self::MAX_GALLERY.' pictures. Remove one first.', 'GALLERY_FULL', 422);
        }
        [$out, $mime, $w, $h] = $this->redraw($bytes, $info, $role === 'logo' ? 800 : 1800, $role === 'logo');
        $fields = ['mime' => $mime, 'data' => base64_encode($out), 'sha1' => sha1($out), 'width' => $w, 'height' => $h, 'updated_by' => $by->id, 'caption' => $caption !== null ? mb_substr(trim($caption), 0, 120) : null];
        if ($role === 'gallery') {
            $row = BrandImage::create(['owner_type' => $type, 'owner_id' => $ownerId, 'role' => $role, 'sort' => (int) BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->where('role', 'gallery')->max('sort') + 1] + $fields);
        } else {
            $row = BrandImage::updateOrCreate(['owner_type' => $type, 'owner_id' => $ownerId, 'role' => $role], $fields);
        }
        Audit::record('guest_brand.image', $type, $ownerId, null, ['role' => $role, 'sha1' => $row->sha1, 'bytes' => strlen($out)], null, $siteId);

        return $row;
    }

    public function remove(User $by, string $type, int $ownerId, int $siteId, int $imageId): void
    {
        $this->allow($by, $type, $siteId);
        $row = BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->find($imageId);
        if ($row) {
            $row->delete();
            Audit::record('guest_brand.image_removed', $type, $ownerId, ['role' => $row->role, 'sha1' => $row->sha1], null, $siteId);
        }
    }

    public function caption(User $by, string $type, int $ownerId, int $siteId, int $imageId, ?string $caption): void
    {
        $this->allow($by, $type, $siteId);
        BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->whereKey($imageId)->update(['caption' => $caption !== null ? mb_substr(trim($caption), 0, 120) : null]);
    }

    /** The picture bytes for a public page, only when it belongs to this owner. */
    public static function find(string $type, int $ownerId, string $sha): ?BrandImage
    {
        return BrandImage::where('owner_type', $type)->where('owner_id', $ownerId)->where('sha1', $sha)->first();
    }

    private function allow(User $by, string $type, int $siteId): void
    {
        $perm = match ($type) {
            'site' => 'bookings.setup',
            'event' => 'bookings.manage',
            default => 'config.edit',
        };
        if (! $by->allows($perm)) {
            throw new ApiError('You may not change how the guest pages look.', 'FORBIDDEN', 403);
        }
        $ids = $by->siteIds();
        if ($ids !== null && ! in_array($siteId, $ids, true)) {
            throw new ApiError('That site is not one of yours.', 'FORBIDDEN', 403);
        }
    }

    /** Scale down (never up), apply the camera's rotation, drop metadata. A logo keeps its transparency (PNG). Without GD the original is kept as it is. */
    private function redraw(string $bytes, array $info, int $maxSide, bool $keepAlpha): array
    {
        [$w, $h] = $info;
        if (! function_exists('imagecreatefromstring')) {
            return [$bytes, $info['mime'], $w, $h];
        }
        $src = @imagecreatefromstring($bytes) ?: throw new ApiError('That picture could not be read. Try saving it again as JPEG or PNG.', 'IMAGE_TYPE', 422);
        if ($info['mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int) (@exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes))['Orientation'] ?? 1);
            if (($angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0) && ($rot = imagerotate($src, $angle, 0))) {
                $src = $rot;
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($keepAlpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        } else {
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        if ($keepAlpha) {
            imagepng($dst, null, 7);
            $mime = 'image/png';
        } else {
            imageinterlace($dst, true);
            imagejpeg($dst, null, 80);
            $mime = 'image/jpeg';
        }

        return [(string) ob_get_clean(), $mime, $nw, $nh];
    }
}
