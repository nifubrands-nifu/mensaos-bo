<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Services\CustomerService;
use App\Services\MemberPortal;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The loyalty app: `Authorization: Bearer mt_…` is one customer on one device. */
class MemberTokenAuth
{
    public function handle(Request $request, Closure $next)
    {
        if (! MemberPortal::enabled()) {
            throw new ApiError('The loyalty app is not switched on here.', 'NOT_ENABLED', 404);
        }
        $row = MemberPortal::findToken((string) $request->bearerToken());
        $c = $row ? app(CustomerService::class)->resolve((int) $row->customer_id) : null;
        if (! $row || ! $c || ! in_array($c->status, ['active', 'inactive'], true)) {
            throw new ApiError('Please sign in again.', 'TOKEN_INVALID', 401);
        }
        if (LoyaltyAccount::where('customer_id', $c->id)->value('status') === 'closed') {
            throw new ApiError('This membership is closed.', 'CLOSED', 403);
        }
        if (! $row->last_used_at || strtotime((string) $row->last_used_at) < time() - 60) {
            DB::table('member_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        }
        $request->attributes->set('member', $c);
        $request->attributes->set('member_token', $row);

        return $next($request);
    }
}
