<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OnlineOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The till's side of online ordering: take new orders, confirm them, report how they are going. */
class OnlineOrderSyncController extends Controller
{
    public function __construct(private readonly OnlineOrderService $orders) {}

    /** GET online-orders */
    public function index(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'orders' => $this->orders->forPos($r->attributes->get('site'))]);
    }

    /** POST online-orders/ack {refs: [..]} */
    public function ack(Request $r): JsonResponse
    {
        $in = $r->validate(['refs' => 'required|array|max:50', 'refs.*' => 'string|max:30']);

        return response()->json(['ok' => true, 'acked' => $this->orders->ack($r->attributes->get('site'), $in['refs'])]);
    }

    /** POST online-orders/states {states: {ref: state}} */
    public function states(Request $r): JsonResponse
    {
        $in = $r->validate(['states' => 'required|array|max:100']);

        return response()->json(['ok' => true, 'updated' => $this->orders->states($r->attributes->get('site'), $in['states'])]);
    }

    /** POST online-orders/stock {skus: [..]}: what the till has run out of, so the websites stop offering it. */
    public function stock(Request $r): JsonResponse
    {
        $in = $r->validate(['skus' => 'present|array|max:2000', 'skus.*' => 'string|max:60']);

        return response()->json(['ok' => true, 'sold_out' => $this->orders->posSoldOut($r->attributes->get('site'), $in['skus'])]);
    }
}
