<?php

namespace App\Services;

use App\Models\MenuImage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;

/**
 * Pictures for POS category and item buttons. Only png, jpeg and webp (never svg: it can carry script), checked by content.
 * Every picture is cropped to the same 4:3 shape and shrunk to {W}x{H}, so every tile on the POS shows the picture the same way and
 * leaves the same room for the name and price. Re-saving the same picture gives the same hash, so nothing is stored twice.
 */
class MenuImageService
{
    public const W = 400;

    public const H = 300;

    public const MAX_UPLOAD = 4194304;

    private const TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function fromUpload(User $by, UploadedFile $file): string
    {
        $bytes = (string) @file_get_contents($file->getRealPath());

        return $this->fromBytes($by, $bytes);
    }

    public function fromBytes(User $by, string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_UPLOAD) {
            throw new ApiError('The picture must be at most '.(self::MAX_UPLOAD / 1048576).' MB.', 'IMAGE_SIZE', 422);
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info['mime'] ?? '', self::TYPES, true)) {
            throw new ApiError('Use a PNG, JPEG or WebP picture.', 'IMAGE_TYPE', 422);
        }
        [$w, $h] = $info;
        if ($w < 64 || $h < 48 || $w > 6000 || $h > 6000) {
            throw new ApiError('The picture must be between 64 and 6000 pixels wide.', 'IMAGE_DIMENSIONS', 422);
        }
        if (! function_exists('imagecreatefromstring')) {
            throw new ApiError('This server cannot resize pictures (the PHP GD extension is missing).', 'IMAGE_UNSUPPORTED', 500);
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            throw new ApiError('That picture could not be read.', 'IMAGE_TYPE', 422);
        }
        // Centre-crop to 4:3, then scale down (never up beyond the source).
        $targetRatio = self::W / self::H;
        $cw = $w;
        $ch = $h;
        if ($w / $h > $targetRatio) {
            $cw = (int) round($h * $targetRatio);
        } else {
            $ch = (int) round($w / $targetRatio);
        }
        $sx = (int) floor(($w - $cw) / 2);
        $sy = (int) floor(($h - $ch) / 2);
        $ow = min(self::W, $cw);
        $oh = (int) round($ow / $targetRatio);
        $dst = imagecreatetruecolor($ow, $oh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparency becomes white
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $ow, $oh, $cw, $ch);
        ob_start();
        imagejpeg($dst, null, 80);
        $out = (string) ob_get_clean();
        unset($src, $dst);

        $sha = sha1($out);
        if (! MenuImage::find($sha)) {
            MenuImage::create(['sha1' => $sha, 'mime' => 'image/jpeg', 'data' => base64_encode($out), 'width' => $ow, 'height' => $oh, 'bytes' => strlen($out), 'created_by' => $by->id]);
        }

        return $sha;
    }

    public static function exists(string $sha): bool
    {
        return (bool) preg_match('/^[a-f0-9]{40}$/', $sha) && MenuImage::whereKey($sha)->exists();
    }

    /** Package rows for the pictures the configuration rows refer to. @param array<string, list<array<string, mixed>>> $entities */
    public static function packageRows(array $entities): array
    {
        $shas = [];
        foreach (config('entities') as $entity => $def) {
            $keys = array_keys(array_filter($def['fields'], fn ($f) => $f['type'] === 'image'));
            foreach ($keys as $k) {
                foreach ($entities[$entity] ?? [] as $r) {
                    if (! empty($r['is_active']) && ! empty($r['data'][$k]) && is_string($r['data'][$k])) {
                        $shas[$r['data'][$k]] = true;
                    }
                }
            }
        }
        $rows = [];
        foreach (MenuImage::whereIn('sha1', array_keys($shas))->orderBy('sha1')->get() as $img) {
            $rows[] = ['code' => $img->sha1, 'name' => 'Menu picture', 'data' => ['image' => $img->dataUri(), 'width' => $img->width, 'height' => $img->height],
                'site_ids' => [], 'is_active' => true, 'effective_from' => null, 'effective_to' => null];
        }

        return $rows;
    }
}
