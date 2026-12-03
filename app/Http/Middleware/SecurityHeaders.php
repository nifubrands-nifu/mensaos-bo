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
        $h->set('X-Frame-Options', 'DENY');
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
