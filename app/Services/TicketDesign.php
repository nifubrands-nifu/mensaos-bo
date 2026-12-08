<?php

namespace App\Services;

use App\Models\Event;
use App\Models\Site;
use App\Models\StoreBrand;
use App\Models\TicketImage;
use App\Models\TicketTemplate;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;

/**
 * How a ticket looks. A site keeps templates (layout, colour, logo, background picture, footer words); one is its default and each event may pick
 * another and add its own feature picture and tagline, so every event's ticket is its own. Pictures are checked by content, scaled and kept as JPEG.
 */
class TicketDesign
{
    public const LAYOUTS = ['standard' => 'Standard ticket: colour blocks, picture, tear-off stub with QR (recommended)', 'classic' => 'Classic: colour band with the event name', 'banner' => 'Banner: the event picture across the top', 'poster' => 'Poster: the picture fills the whole ticket'];

    public const ROLES = ['logo' => 600, 'background' => 1400, 'feature' => 1400];

    public const MAX_UPLOAD = 10485760;

    public function templatesFor(?int $siteId)
    {
        return TicketTemplate::where(fn ($q) => $q->whereNull('site_id')->when($siteId, fn ($w) => $w->orWhere('site_id', $siteId)))->orderByDesc('is_default')->orderBy('name')->get();
    }

    /** @param array<string, mixed> $in */
    public function save(User $by, ?TicketTemplate $t, array $in): TicketTemplate
    {
        BookingService::need($by, 'bookings.setup');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            throw new ApiError('Give the design a name.', 'INVALID', 422);
        }
        $layout = (string) ($in['layout'] ?? 'standard');
        $accent = (string) ($in['accent'] ?? '#21594D');
        if (! isset(self::LAYOUTS[$layout]) || ! preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
            throw new ApiError('Choose a layout and a colour like #21594D.', 'INVALID', 422);
        }
        $siteId = ! empty($in['site_id']) ? (int) $in['site_id'] : null;
        if ($siteId) {
            BookingService::scope($by, $siteId);
        }
        $t ??= new TicketTemplate;
        $t->fill(['name' => mb_substr($name, 0, 80), 'layout' => $layout, 'accent' => $accent, 'site_id' => $siteId, 'show_logo' => ! empty($in['show_logo']),
            'tagline' => mb_substr(trim((string) ($in['tagline'] ?? '')), 0, 160) ?: null, 'footer' => mb_substr(trim((string) ($in['footer'] ?? '')), 0, 200) ?: null])->save();
        if (! empty($in['is_default'])) {
            TicketTemplate::where('id', '!=', $t->id)->where('site_id', $siteId)->update(['is_default' => false]);
            $t->update(['is_default' => true]);
        } elseif ($t->is_default && array_key_exists('is_default', $in)) {
            $t->update(['is_default' => false]);
        }
        Audit::record('ticket_template.save', 'ticket_template', $t->id, null, ['name' => $t->name, 'layout' => $layout]);

        return $t->refresh();
    }

    public function delete(User $by, TicketTemplate $t): void
    {
        BookingService::need($by, 'bookings.setup');
        Event::where('ticket_template_id', $t->id)->update(['ticket_template_id' => null]);
        TicketImage::where('owner_type', 'template')->where('owner_id', $t->id)->delete();
        $t->delete();
    }

    /** Keep a picture for a template or an event. Any png, jpeg or webp up to 10 MB; it is scaled down and saved as JPEG. */
    public function putImage(User $by, string $ownerType, int $ownerId, string $role, UploadedFile $file): TicketImage
    {
        BookingService::need($by, 'bookings.setup');
        if (! in_array($ownerType, ['template', 'event'], true) || ! isset(self::ROLES[$role])) {
            throw new ApiError('Unknown picture.', 'INVALID', 422);
        }
        $raw = (string) @file_get_contents($file->getRealPath());
        [$jpeg, $w, $h] = $this->toJpeg($raw, self::ROLES[$role]);

        return TicketImage::updateOrCreate(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'role' => $role],
            ['data' => base64_encode($jpeg), 'width' => $w, 'height' => $h, 'sha1' => sha1($jpeg)]);
    }

    public function removeImage(User $by, string $ownerType, int $ownerId, string $role): void
    {
        BookingService::need($by, 'bookings.setup');
        TicketImage::where('owner_type', $ownerType)->where('owner_id', $ownerId)->where('role', $role)->delete();
    }

    /** @return array{0: string, 1: int, 2: int} JPEG bytes, width, height */
    public function toJpeg(string $raw, int $maxSide): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_UPLOAD) {
            throw new ApiError('The picture must be a file of at most 10 MB.', 'PICTURE_SIZE', 422);
        }
        $info = @getimagesizefromstring($raw);
        if (! $info || ! in_array($info[2] ?? 0, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new ApiError('Use a PNG, JPEG or WebP picture.', 'PICTURE_TYPE', 422);
        }
        if (($info[0] ?? 0) * ($info[1] ?? 0) > 40000000) {
            throw new ApiError('That picture is too large to process (over 40 megapixels).', 'PICTURE_SIZE', 422);
        }
        $src = @imagecreatefromstring($raw);
        if (! $src) {
            throw new ApiError('That picture could not be read.', 'PICTURE_TYPE', 422);
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $s = min(1.0, $maxSide / max($w, $h));
        $nw = max(1, (int) round($w * $s));
        $nh = max(1, (int) round($h * $s));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent parts become white
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 86);
        $jpeg = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return [$jpeg, $nw, $nh];
    }

    private function image(string $type, int $id, string $role): ?string
    {
        $img = TicketImage::where('owner_type', $type)->where('owner_id', $id)->where('role', $role)->first();

        return $img ? $img->bytes() : null;
    }

    public function templateFor(Event $e): ?TicketTemplate
    {
        if ($e->ticket_template_id && ($t = TicketTemplate::find($e->ticket_template_id))) {
            return $t;
        }

        return TicketTemplate::where('is_default', true)->where('site_id', $e->site_id)->first() ?? TicketTemplate::where('is_default', true)->whereNull('site_id')->first();
    }

    /**
     * What the PDF needs: layout, colour, words and pictures. The event's own picture and tagline win over the template's.
     * The logo: the template's own, else the store's logo from Loyalty branding, else none.
     *
     * @return array<string, mixed>
     */
    public function forEvent(Event $e): array
    {
        $t = $this->templateFor($e);
        $site = Site::find($e->site_id);
        $logo = $t ? $this->image('template', $t->id, 'logo') : null;
        if (! $logo && $site) {
            $b = StoreBrand::where('site_id', $site->id)->first();
            if ($b && $b->logo_data && in_array($b->logo_mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                try {
                    $logo = $this->toJpeg((string) base64_decode($b->logo_data, true), 600)[0];
                } catch (\Throwable) {
                    $logo = null;
                }
            }
        }
        $feature = $this->image('event', $e->id, 'feature');

        return [
            'layout' => $t->layout ?? 'standard', 'accent' => $t->accent ?? '#21594D', 'show_logo' => $t ? (bool) $t->show_logo : true,
            'logo' => $logo, 'background' => $t ? $this->image('template', $t->id, 'background') : null, 'feature' => $feature,
            'footer' => (string) ($t->footer ?? ''), 'tagline' => (string) ($e->ticket_tagline ?: ($t->tagline ?? '')),
        ];
    }
}
