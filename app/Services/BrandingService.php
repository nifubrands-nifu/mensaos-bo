<?php

namespace App\Services;

use App\Models\BrandLogo;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;

/**
 * Logos for the Back Office screens ("bo") and the POS sign-in screen ("pos").
 * Only png, jpeg and webp (never svg: it can carry script), checked by content not by file name, small, kept in the database.
 * The POS logo travels to the tills inside the next published package, so it is versioned and approved like other configuration.
 */
class BrandingService
{
    public const KINDS = ['bo' => 'Back Office (sign-in page and menu)', 'pos' => 'POS sign-in screen', 'pos_hero' => 'POS sign-in picture (fills the left panel)', 'bo_bg' => 'Back Office sign-in background (behind the form, whole screen)'];

    /** Pictures, not logos: any size up to 10 MB is accepted and the Back Office processes them (orientation, scale, compression). */
    public const IMAGE_KINDS = ['pos_hero', 'bo_bg'];

    public const MAX_IMAGE_BYTES = 10485760;

    /** Longest side of a processed picture, in pixels. Bigger originals are scaled down; smaller ones are never enlarged. */
    public const IMAGE_MAX_SIDE = 2560;

    public const MAX_BYTES = 204800;

    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public static function get(string $kind): ?BrandLogo
    {
        try {
            return BrandLogo::find($kind);
        } catch (\Throwable) {
            return null;   // before migrating, the sign-in page must still render
        }
    }

    public function save(User $by, string $kind, UploadedFile $file): BrandLogo
    {
        if (! $by->allows('settings.manage')) {
            throw new ApiError('You may not change settings.', 'FORBIDDEN', 403);
        }

        return $this->saveBytes($by, $kind, (string) @file_get_contents($file->getRealPath()));
    }

    public function saveBytes(User $by, string $kind, string $bytes): BrandLogo
    {
        $this->kind($kind);
        if (in_array($kind, self::IMAGE_KINDS, true)) {
            return $this->savePicture($by, $kind, $bytes);
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ApiError('The logo must be an image of at most '.(self::MAX_BYTES / 1024).' KB.', 'LOGO_SIZE', 422);
        }
        $info = @getimagesizefromstring($bytes);
        $mime = $info['mime'] ?? '';
        if (! $info || ! isset(self::TYPES[$mime])) {
            throw new ApiError('Use a PNG, JPEG or WebP image.', 'LOGO_TYPE', 422);
        }
        [$w, $h] = $info;
        if ($w < 32 || $h < 32 || $w > 2000 || $h > 2000) {
            throw new ApiError('The logo must be between 32 and 2000 pixels on each side.', 'LOGO_DIMENSIONS', 422);
        }
        $before = self::get($kind);
        $row = BrandLogo::updateOrCreate(['kind' => $kind], ['mime' => $mime, 'data' => base64_encode($bytes), 'sha1' => sha1($bytes), 'width' => $w, 'height' => $h, 'updated_by' => $by->id]);
        Audit::record('branding.logo_set', 'branding', $kind, $before ? ['sha1' => $before->sha1] : null, ['sha1' => $row->sha1, 'bytes' => strlen($bytes), 'size' => "{$w}x{$h}"]);

        return $row;
    }

    /** A sign-in picture: checked by content, limited to 10 MB, then re-drawn as a progressive JPEG of at most 2560 px (EXIF turn applied, metadata dropped). */
    private function savePicture(User $by, string $kind, string $bytes): BrandLogo
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new ApiError('The picture must be an image of at most '.(self::MAX_IMAGE_BYTES / 1048576).' MB.', 'LOGO_SIZE', 422);
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! isset(self::TYPES[$info['mime'] ?? ''])) {
            throw new ApiError('Use a PNG, JPEG or WebP picture.', 'LOGO_TYPE', 422);
        }
        [$w, $h] = $info;
        if ($w < 200 || $h < 200) {
            throw new ApiError('The picture must be at least 200 pixels on each side.', 'LOGO_DIMENSIONS', 422);
        }
        if ($w * $h > 60_000_000) {
            throw new ApiError('That picture has too many pixels to process ('.$w.'×'.$h.'). Reduce it to under 60 megapixels.', 'LOGO_DIMENSIONS', 422);
        }
        if (! function_exists('imagecreatefromstring')) {
            throw new ApiError('Picture processing needs the PHP GD extension on this server.', 'GD_MISSING', 500);
        }
        $src = @imagecreatefromstring($bytes) ?: throw new ApiError('That picture could not be read. Try saving it again as JPEG or PNG.', 'LOGO_TYPE', 422);
        if (($info['mime'] ?? '') === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int) (@exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes))['Orientation'] ?? 1);
            $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($angle && ($rot = imagerotate($src, $angle, 0))) {
                $src = $rot;
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::IMAGE_MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 7, 13, 34));      // transparent areas sit on the brand ground colour
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imageinterlace($dst, true);
        $out = '';
        foreach ([82, 74, 66] as $q) {
            ob_start();
            imagejpeg($dst, null, $q);
            $out = (string) ob_get_clean();
            if (strlen($out) <= 3_500_000) {
                break;
            }
        }
        $before = self::get($kind);
        $row = BrandLogo::updateOrCreate(['kind' => $kind], ['mime' => 'image/jpeg', 'data' => base64_encode($out), 'sha1' => sha1($out), 'width' => $nw, 'height' => $nh, 'updated_by' => $by->id]);
        Audit::record('branding.picture_set', 'branding', $kind, $before ? ['sha1' => $before->sha1] : null, ['sha1' => $row->sha1, 'original_bytes' => strlen($bytes), 'bytes' => strlen($out), 'size' => "{$nw}x{$nh}"]);

        return $row;
    }

    public function remove(User $by, string $kind): void
    {
        if (! $by->allows('settings.manage')) {
            throw new ApiError('You may not change settings.', 'FORBIDDEN', 403);
        }
        $this->kind($kind);
        if ($row = self::get($kind)) {
            $row->delete();
            Audit::record('branding.logo_removed', 'branding', $kind, ['sha1' => $row->sha1], null);
        }
    }

    /** The row that goes into a package for the POS sign-in screen, or null. */
    public static function packageRow(): ?array
    {
        $logo = self::get('pos');

        return $logo ? ['code' => 'POS_LOGIN', 'name' => 'POS login logo', 'data' => ['image' => $logo->dataUri(), 'sha1' => $logo->sha1], 'site_ids' => [], 'is_active' => true,
            'effective_from' => null, 'effective_to' => null] : null;
    }

    /** The package row that puts the sign-in picture on the POS. */
    public static function pictureRow(): ?array
    {
        $p = self::get('pos_hero');

        return $p ? ['code' => 'POS_LOGIN_IMAGE', 'name' => 'POS login picture', 'data' => ['image' => $p->dataUri(), 'sha1' => $p->sha1], 'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null] : null;
    }

    private function kind(string $kind): void
    {
        if (! isset(self::KINDS[$kind])) {
            throw new ApiError('Unknown logo.', 'UNKNOWN_LOGO', 404);
        }
    }
}
