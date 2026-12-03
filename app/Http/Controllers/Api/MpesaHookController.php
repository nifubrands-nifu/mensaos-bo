<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** Where Safaricom calls. The secret in the address is the only credential Safaricom can send, so a wrong one is answered like any other request and does nothing. */
class MpesaHookController extends Controller
{
    private const OK = ['ResultCode' => 0, 'ResultDesc' => 'Accepted'];

    public function __construct(private readonly MpesaService $svc) {}

    /** Money is never refused here: a wrong account number is sorted out by a person, not bounced by an automatic reply. */
    public function c2bValidate(Request $r, string $token): JsonResponse
    {
        if (! $this->svc->valid($token) || ! $this->svc->settings()['enabled']) {
            return response()->json(['ResultCode' => 'C2B00012', 'ResultDesc' => 'Rejected']);
        }

        return response()->json(self::OK);
    }

    public function c2bConfirm(Request $r, string $token): JsonResponse
    {
        if ($this->svc->valid($token)) {
            try {
                $this->svc->recordC2b($r->all());
            } catch (Throwable $e) {
                report($e);   // still answer 200: Safaricom would only repeat the same call
            }
        }

        return response()->json(self::OK);
    }

    public function stk(Request $r, string $token): JsonResponse
    {
        if ($this->svc->valid($token)) {
            try {
                app(\App\Services\TicketPaymentService::class)->onStk($this->svc->recordStk($r->all()));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json(self::OK);
    }
}
