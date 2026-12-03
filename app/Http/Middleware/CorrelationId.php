<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Every request gets a correlation id (the caller's X-Correlation-Id if it is sane, else a new one): into the audit trail, logs and the response. */
class CorrelationId
{
    public function handle(Request $request, Closure $next)
    {
        $in = (string) $request->headers->get('X-Correlation-Id', '');
        $id = preg_match('/^[A-Za-z0-9._-]{8,40}$/', $in) ? $in : Str::lower(Str::random(16));
        $request->attributes->set('correlation_id', $id);
        Log::withContext(['correlation_id' => $id]);
        $response = $next($request);
        $response->headers->set('X-Correlation-Id', $id);

        return $response;
    }
}
