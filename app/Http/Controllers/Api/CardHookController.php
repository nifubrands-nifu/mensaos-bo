<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TicketOrder;
use App\Services\PesapalService;
use App\Services\TicketPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Where Pesapal calls. The call only says "look at this order": the result is read back from Pesapal with our own keys, so a forged call cannot mark anything paid. */
class CardHookController extends Controller
{
    public function ipn(Request $r, string $token, PesapalService $pesapal, TicketPaymentService $pay): JsonResponse
    {
        $track = (string) $r->input('OrderTrackingId');
        $ref = (string) $r->input('OrderMerchantReference');
        if ($pesapal->valid($token) && $track !== '') {
            try {
                $o = TicketOrder::where('provider', 'pesapal')->where('provider_ref', $track)->first();
                if ($o) {
                    $pay->checkCard($o);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json(['orderNotificationType' => (string) $r->input('OrderNotificationType', 'IPNCHANGE'), 'orderTrackingId' => $track, 'orderMerchantReference' => $ref, 'status' => 200]);
    }
}
