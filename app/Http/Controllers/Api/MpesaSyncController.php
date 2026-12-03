<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The till's questions about M-Pesa money, answered from what Safaricom told us. */
class MpesaSyncController extends Controller
{
    public function __construct(private readonly MpesaService $svc) {}

    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    /** Where the till should tell Safaricom to send STK results, and what to show a guest who pays by paybill. */
    public function relay(): JsonResponse
    {
        return response()->json(['ok' => true] + $this->svc->relay());
    }

    /** GET lookup?checkout=…  |  ?ref=P123  |  ?code=QK12ABC345 */
    public function lookup(Request $r): JsonResponse
    {
        $in = $r->validate(['checkout' => ['nullable', 'string', 'max:80'], 'ref' => ['nullable', 'string', 'max:60'], 'code' => ['nullable', 'string', 'max:40'], 'amount_cents' => ['nullable', 'integer', 'min:1'], 'since' => ['nullable', 'date']]);
        if (! empty($in['amount_cents']) && ! empty($in['since'])) {
            return response()->json(['ok' => true, 'transactions' => $this->svc->findByAmount((int) $in['amount_cents'], \Illuminate\Support\Carbon::parse($in['since']), (string) ($in['ref'] ?? ''))]);
        }
        if (! empty($in['checkout'])) {
            return response()->json(['ok' => true, 'transaction' => $this->svc->lookupStk($in['checkout'])]);
        }
        if (! empty($in['code'])) {
            return response()->json(['ok' => true, 'transaction' => $this->svc->findByCode($in['code'])]);
        }

        return response()->json(['ok' => true, 'transactions' => $this->svc->findByRef((string) ($in['ref'] ?? ''))]);
    }

    /** POST qr {amount_cents, ref}: a Safaricom dynamic QR image (base64 PNG) for one payment. */
    public function qr(Request $r): JsonResponse
    {
        $in = $r->validate(['amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'], 'ref' => ['required', 'string', 'max:20']]);

        return response()->json(['ok' => true] + $this->svc->qr((int) $in['amount_cents'], $in['ref']));
    }

    /** POST claim {trans_id, order_ref}: this receipt pays this bill, and no other. */
    public function claim(Request $r): JsonResponse
    {
        $in = $r->validate(['trans_id' => ['required', 'string', 'max:40'], 'order_ref' => ['required', 'string', 'max:40']]);

        return response()->json(['ok' => true, 'transaction' => $this->svc->claim($this->site($r), $in['trans_id'], $in['order_ref'])]);
    }
}
