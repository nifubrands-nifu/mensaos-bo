<?php

namespace App\Services;

use App\Models\Site;
use App\Models\StoreBrand;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;

/** What a guest sees of a store in the loyalty app: its name, colours, welcome words, logo and picture. Pictures are checked by content, never trusted by name. */
class StoreBranding
{
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public const MAX_LOGO = 307200;       // 300 KB

    public const MAX_HERO = 3145728;      // 3 MB after scaling

    public function forSite(Site $s): StoreBrand
    {
        return StoreBrand::firstOrNew(['site_id' => $s->id], ['display_name' => $s->name]);
    }

    /** @param array<string, mixed> $in */
    public function save(User $by, Site $site, array $in, ?UploadedFile $logo, ?UploadedFile $hero, bool $removeLogo, bool $removeHero): StoreBrand
    {
        $by->allows('settings.manage') || throw new ApiError('You may not change settings.', 'FORBIDDEN', 403);
        $b = StoreBrand::firstOrNew(['site_id' => $site->id]);
        $b->fill(['published' => (bool) ($in['published'] ?? false), 'display_name' => $in['display_name'] ?? $site->name, 'tagline' => $in['tagline'] ?? null, 'welcome_text' => $in['welcome_text'] ?? null,
            'primary_color' => $in['primary_color'] ?? '#072D59', 'accent_color' => $in['accent_color'] ?? '#FD6E88']);
        $changed = false;
        if ($removeLogo) {
            $b->logo_data = $b->logo_mime = null;
            $changed = true;
        }
        if ($removeHero) {
            $b->hero_data = $b->hero_mime = null;
            $changed = true;
        }
        if ($logo) {
            [$bytes, $mime] = $this->check((string) @file_get_contents($logo->getRealPath()), self::MAX_LOGO, 'logo');
            $b->logo_data = base64_encode($bytes);
            $b->logo_mime = $mime;
            $changed = true;
        }
        if ($hero) {
            [$bytes, $mime] = $this->check($this->scale((string) @file_get_contents($hero->getRealPath())), self::MAX_HERO, 'picture');
            $b->hero_data = base64_encode($bytes);
            $b->hero_mime = $mime;
            $changed = true;
        }
        $changed && $b->version = (int) $b->version + 1;
        $b->save();
        Audit::record('store_brand.save', 'site', $site->id, null, ['published' => $b->published, 'logo' => (bool) $b->logo_data, 'hero' => (bool) $b->hero_data], null, $site->id, $by->id);

        return $b;
    }

    /** @return array{0: string, 1: string} */
    private function check(string $bytes, int $max, string $what): array
    {
        $bytes !== '' || throw new ApiError("The $what could not be read.", 'VALIDATION_FAILED', 422);
        strlen($bytes) <= $max || throw new ApiError("The $what is too large (limit ".round($max / 1048576, 1).' MB). Use a smaller picture.', 'VALIDATION_FAILED', 422);
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? '') : '';
        isset(self::TYPES[$mime]) || throw new ApiError("The $what must be a PNG, JPEG or WebP picture.", 'VALIDATION_FAILED', 422);

        return [$bytes, $mime];
    }

    /** Big photos are brought down to 1600 px on the long side so the app opens fast. Without the image library they are kept as they are (and may fail the size check). */
    private function scale(string $bytes): string
    {
        if (! function_exists('imagecreatefromstring') || strlen($bytes) < 400000) {
            return $bytes;
        }
        $im = @imagecreatefromstring($bytes);
        if (! $im) {
            return $bytes;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $max = 1600;
        if ($w > $max || $h > $max) {
            $r = $max / max($w, $h);
            $im = imagescale($im, (int) round($w * $r), (int) round($h * $r)) ?: $im;
        }
        ob_start();
        imagejpeg($im, null, 82);

        return (string) ob_get_clean();
    }

    /** The public face of a store: only what a guest may see, with picture links that change when the pictures do. @return array<string, mixed>|null */
    public function publicPayload(Site $s): ?array
    {
        $b = StoreBrand::where('site_id', $s->id)->first();
        if (! $b || ! $b->published) {
            return null;
        }
        $base = '/api/v1/app/member/brand/'.rawurlencode($s->code);

        return ['code' => $s->code, 'name' => $b->display_name ?: $s->name, 'tagline' => $b->tagline, 'welcome' => $b->welcome_text, 'primary' => $b->primary_color, 'accent' => $b->accent_color,
            'logo' => $b->logo_data ? "$base/logo?v={$b->version}" : null, 'hero' => $b->hero_data ? "$base/hero?v={$b->version}" : null, 'currency' => $s->currency];
    }
}
