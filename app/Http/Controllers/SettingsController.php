<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Audit;
use App\Services\BrandingService;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    private const KEYS = ['require_second_approver', 'auto_publish', 'negative_stock', 'scale_prefix_weight', 'scale_prefix_piece'];

    public function edit()
    {
        return view('settings', ['second' => (bool) Setting::get('require_second_approver'), 'autoPublish' => \App\Services\AutoPublisher::enabled(), 'autoStatus' => Setting::get('auto_publish_status'), 'negative' => Setting::get('negative_stock') === 'allow',
            'prefixW' => Setting::get('scale_prefix_weight') ?: '20', 'prefixP' => Setting::get('scale_prefix_piece') ?: '21',
            'logos' => collect(BrandingService::KINDS)->map(fn ($label, $k) => ['label' => $label, 'row' => BrandingService::get($k)])->all()]);
    }

    public function update(Request $r)
    {
        $r->validate(['scale_prefix_weight' => ['nullable', 'regex:/^\d{2}$/'], 'scale_prefix_piece' => ['nullable', 'regex:/^\d{2}$/']]);
        $before = collect(self::KEYS)->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();
        $after = ['require_second_approver' => $r->boolean('require_second_approver'), 'auto_publish' => $r->boolean('auto_publish'), 'negative_stock' => $r->boolean('negative_stock') ? 'allow' : 'block',
            'scale_prefix_weight' => $r->input('scale_prefix_weight') ?: '20', 'scale_prefix_piece' => $r->input('scale_prefix_piece') ?: '21'];
        foreach ($after as $k => $v) {
            Setting::put($k, $v);
        }
        Audit::record('settings.updated', 'settings', 'approval', $before, $after);

        return back()->with('ok', 'Saved.');
    }

    public function logoSave(Request $r, string $kind, BrandingService $svc)
    {
        $r->validate(['logo' => ['required', 'file', 'max:'.(in_array($kind, BrandingService::IMAGE_KINDS, true) ? BrandingService::MAX_IMAGE_BYTES / 1024 : 200)]]);
        try {
            $svc->save($r->user(), $kind, $r->file('logo'));
        } catch (\App\Support\ApiError $e) {
            return back()->withErrors(['logo_'.$kind => $e->getMessage()]);
        }

        return back()->with('ok', (['pos' => 'POS logo saved. It reaches the tills with the next published package.', 'pos_hero' => 'POS sign-in picture saved. It reaches the tills with the next published package.', 'bo_bg' => 'Back Office sign-in background saved.'][$kind] ?? 'Back Office logo saved.'));
    }

    public function logoRemove(Request $r, string $kind, BrandingService $svc)
    {
        $svc->remove($r->user(), $kind);

        return back()->with('ok', 'Logo removed.');
    }

    /** The Back Office logo for the menu (signed-in users only; the sign-in page embeds it). */
    public function logoImage(string $kind)
    {
        abort_unless($kind === 'bo', 404);
        $row = BrandingService::get('bo') ?? abort(404);

        return response(base64_decode($row->data), 200, ['Content-Type' => $row->mime, 'Cache-Control' => 'private, max-age=300', 'ETag' => '"'.$row->sha1.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The Back Office sign-in background: public (the sign-in page shows it before anyone signs in), cached by its hash. */
    public function backgroundImage()
    {
        $row = BrandingService::get('bo_bg') ?? abort(404);

        return response(base64_decode($row->data), 200, ['Content-Type' => $row->mime, 'Cache-Control' => 'public, max-age=3600', 'ETag' => '"'.$row->sha1.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Preview of the POS sign-in picture for the settings page (signed-in users). */
    public function heroImage()
    {
        $row = BrandingService::get('pos_hero') ?? abort(404);

        return response(base64_decode($row->data), 200, ['Content-Type' => $row->mime, 'Cache-Control' => 'private, max-age=300', 'ETag' => '"'.$row->sha1.'"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
