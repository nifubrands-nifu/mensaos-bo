<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Baseline browser protections on every response. Pages with a signed-in user are never cached, so the back button cannot show them after sign-out. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        // the guest feedback form is meant to be embedded on the venue's own website; everything else may never be framed,
        // except the ticket design preview: a PDF shown in a frame on our own design page ("DENY" blocked it with a browser error)
        if ($request->route()?->getName() === 'fb.embed') {
            $h->set('Content-Security-Policy', 'frame-ancestors *');
        } elseif (in_array($request->route()?->getName(), ['web.order'], true) || ($request->route()?->getName() === 'web.show' && $request->boolean('embed'))) {
            $h->set('X-Frame-Options', 'SAMEORIGIN');   // the website's own Order page shows the ordering page in a frame, and nobody else may
            $h->set('Content-Security-Policy', "frame-ancestors 'self'");
        } elseif (in_array($request->route()?->getName(), ['book.form', 'book.manage', 'ev.index', 'fb.show', 'tk.form', 'tk.order'], true)) {
            $h->set('X-Frame-Options', 'SAMEORIGIN');   // the Customer Experience app shows these pages inside itself, and nobody else may
            $h->set('Content-Security-Policy', "frame-ancestors 'self'");
        } elseif (in_array($request->route()?->getName(), ['bq.tickets.designs.preview', 'bq.tickets.designs.sample'], true)) {
            $h->set('X-Frame-Options', 'SAMEORIGIN');   // only our own design page may show it
            $h->set('Content-Security-Policy', "frame-ancestors 'self'");
        } else {
            $h->set('X-Frame-Options', 'DENY');
        }
        $h->set('Referrer-Policy', 'same-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($request->user() && ! $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            $h->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
