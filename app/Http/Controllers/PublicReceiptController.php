<?php

namespace App\Http\Controllers;

use App\Services\EReceipts;

class PublicReceiptController extends Controller
{
    public function show(string $token)
    {
        $f = app(EReceipts::class)->find($token) ?: abort(404);

        return response()->view('public.receipt', $f)->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }
}
