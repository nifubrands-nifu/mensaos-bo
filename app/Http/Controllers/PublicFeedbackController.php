<?php

namespace App\Http\Controllers;

use App\Models\FeedbackForm;
use App\Models\Site;
use App\Services\FeedbackService;
use App\Support\ApiError;
use Illuminate\Http\Request;

/** The guest-facing feedback page: reached from a QR code, a link on social media, or embedded in the venue's own website. No sign-in. */
class PublicFeedbackController extends Controller
{
    public function __construct(private readonly FeedbackService $svc) {}

    private function form(string $slug): FeedbackForm
    {
        return FeedbackForm::with('site')->where('slug', $slug)->where('is_active', true)->firstOrFail();
    }

    public function show(Request $r, string $slug)
    {
        return $this->page($r, $slug, false);
    }

    public function embed(Request $r, string $slug)
    {
        return $this->page($r, $slug, true);
    }

    private function page(Request $r, string $slug, bool $embed)
    {
        $f = $this->form($slug);
        $sites = $f->site_id ? collect() : Site::where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $site = (int) $r->query('s', 0);

        return view('public.feedback', ['f' => $f, 'embed' => $embed, 'sites' => $sites->count() > 1 ? $sites : collect(), 'site' => $site, 'src' => $embed ? 'embed' : ($r->query('src') === 'qr' ? 'qr' : (string) ($r->query('src') === 'order' ? 'order' : 'link')),
            'ref' => (string) $r->query('ref', ''), 'color' => $f->color ?: '#072D59']);
    }

    public function submit(Request $r, string $slug)
    {
        $f = $this->form($slug);
        if ($r->filled('website')) {   // the honeypot: people leave it empty
            return response()->json(['ok' => true, 'thanks' => $f->thank_you ?: 'Thank you for your feedback.']);
        }
        try {
            $row = $this->svc->submit($f, $r->all(), (string) $r->ip(), (string) $r->input('src', 'link'));
        } catch (ApiError $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'thanks' => $f->thank_you ?: 'Thank you for your feedback. It helps us look after our guests better.',
            'review' => $f->review_url && $row->overall >= $f->review_from ? $f->review_url : null]);
    }

    /** The one-line script a venue pastes into its website: it draws the form where the script sits. */
    public function script(string $slug)
    {
        $f = $this->form($slug);
        $src = json_encode(route('fb.embed', $f->slug), JSON_UNESCAPED_SLASHES);
        $js = "(function(){var s=document.currentScript,f=document.createElement('iframe');f.src={$src};f.title='Guest feedback';f.style.cssText='width:100%;max-width:560px;height:760px;border:0;border-radius:14px';f.loading='lazy';"
            ."window.addEventListener('message',function(e){if(e.data&&e.data.mensaFeedback&&e.source===f.contentWindow){f.style.height=Math.max(380,+e.data.mensaFeedback)+'px';}});s.parentNode.insertBefore(f,s);})();";

        return response($js, 200, ['Content-Type' => 'application/javascript; charset=utf-8', 'Cache-Control' => 'public, max-age=300', 'X-Content-Type-Options' => 'nosniff']);
    }
}
