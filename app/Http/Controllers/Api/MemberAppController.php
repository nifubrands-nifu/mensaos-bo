<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\MemberPortal;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The customer loyalty app's API. A member sees and changes only their own record. */
class MemberAppController extends Controller
{
    public function __construct(private readonly MemberPortal $portal) {}

    private function guard(): void
    {
        if (! MemberPortal::enabled()) {
            throw new ApiError('The loyalty app is not switched on here.', 'NOT_ENABLED', 404);
        }
    }

    private function me(Request $r): Customer
    {
        return $r->attributes->get('member');
    }

    public function requestCode(Request $r): JsonResponse
    {
        $this->guard();
        $in = $r->validate(['email' => ['required', 'string', 'max:190'], 'name' => ['nullable', 'string', 'max:120']]);
        $this->portal->requestCode($in['email'], $in['name'] ?? null, $r->ip());

        return response()->json(['ok' => true, 'message' => 'If that address can sign in, a code is on its way.']);
    }

    public function verify(Request $r): JsonResponse
    {
        $this->guard();
        $in = $r->validate(['email' => ['required', 'string', 'max:190'], 'code' => ['required', 'string', 'max:12'], 'device_name' => ['nullable', 'string', 'max:60'], 'marketing' => ['nullable', 'boolean']]);

        return response()->json(['ok' => true] + $this->portal->verify($in['email'], $in['code'], $in['device_name'] ?? null, (bool) ($in['marketing'] ?? false)));
    }

    public function logout(Request $r): JsonResponse
    {
        $this->portal->signOut((int) $r->attributes->get('member_token')->id);

        return response()->json(['ok' => true]);
    }

    public function show(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'me' => $this->portal->me($this->me($r))]);
    }

    public function history(Request $r): JsonResponse
    {
        $in = $r->validate(['before' => ['nullable', 'integer', 'min:1']]);

        return response()->json(['ok' => true] + $this->portal->history($this->me($r), $in['before'] ?? null));
    }

    public function vouchers(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'vouchers' => $this->portal->vouchers($this->me($r))]);
    }

    public function update(Request $r): JsonResponse
    {
        $in = $r->validate(['name' => ['nullable', 'string', 'max:120'], 'marketing_email' => ['nullable', 'boolean'], 'birthday' => ['nullable', 'date', 'before:today', 'after:1900-01-01']]);
        $c = $this->me($r);
        if (! empty($in['birthday']) && ! $c->birthday) {
            $c->forceFill(['birthday' => $in['birthday']])->save();   // set once by the guest; a change goes through the shop
        }
        if (array_key_exists('name', $in) && $in['name'] !== null) {
            $this->portal->rename($c, $in['name']);
        }
        if (array_key_exists('marketing_email', $in) && $in['marketing_email'] !== null) {
            $this->portal->consent($c, 'email', 'marketing', (bool) $in['marketing_email']);
        }

        return response()->json(['ok' => true, 'me' => $this->portal->me($c->fresh())]);
    }

    public function request(Request $r): JsonResponse
    {
        $in = $r->validate(['kind' => ['required', 'in:export,erasure'], 'note' => ['nullable', 'string', 'max:500']]);
        $q = $this->portal->request($this->me($r), $in['kind'], $in['note'] ?? null);

        return response()->json(['ok' => true, 'request' => ['kind' => $q->kind, 'status' => $q->status]]);
    }
}
