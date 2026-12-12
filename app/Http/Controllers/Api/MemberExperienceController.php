<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\CustomerExperience;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Customer Experience app's extra screens. A member sees and changes only their own record. */
class MemberExperienceController extends Controller
{
    public function __construct(private readonly CustomerExperience $x) {}

    private function me(Request $r): Customer
    {
        return $r->attributes->get('member');
    }

    public function place(Request $r): JsonResponse
    {
        $in = $r->validate(['store' => ['required', 'string', 'max:20']]);

        return response()->json(['ok' => true, 'place' => $this->x->place($in['store'])]);
    }

    public function reservations(Request $r): JsonResponse
    {
        return response()->json(['ok' => true] + $this->x->reservations($this->me($r)));
    }

    public function cancelReservation(Request $r, int $id): JsonResponse
    {
        $this->x->cancelReservation($this->me($r), $id);

        return response()->json(['ok' => true] + $this->x->reservations($this->me($r)));
    }

    public function waitlist(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'entries' => $this->x->waitlist($this->me($r))]);
    }

    public function joinWaitlist(Request $r): JsonResponse
    {
        $in = $r->validate(['store' => ['required', 'string', 'max:20'], 'party_size' => ['required', 'integer', 'min:1', 'max:20'], 'notes' => ['nullable', 'string', 'max:255']]);
        $this->x->joinWaitlist($this->me($r), $in['store'], (int) $in['party_size'], $in['notes'] ?? null);

        return response()->json(['ok' => true, 'entries' => $this->x->waitlist($this->me($r))]);
    }

    public function leaveWaitlist(Request $r, int $id): JsonResponse
    {
        $this->x->leaveWaitlist($this->me($r), $id);

        return response()->json(['ok' => true, 'entries' => $this->x->waitlist($this->me($r))]);
    }

    public function orders(Request $r): JsonResponse
    {
        $in = $r->validate(['before' => ['nullable', 'integer', 'min:1']]);

        return response()->json(['ok' => true] + $this->x->orders($this->me($r), $in['before'] ?? null));
    }

    public function loyalty(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'loyalty' => $this->x->loyalty($this->me($r))]);
    }

    public function preferences(Request $r): JsonResponse
    {
        return response()->json(['ok' => true] + $this->x->preferences($this->me($r)));
    }

    public function savePreferences(Request $r): JsonResponse
    {
        $in = $r->validate(['channels' => ['nullable', 'array'], 'channels.*' => ['boolean'], 'interests' => ['nullable', 'array', 'max:30'], 'interests.*' => ['string', 'max:40']]);
        $this->x->setPreferences($this->me($r), $in['channels'] ?? null, array_key_exists('interests', $in) ? ($in['interests'] ?? []) : null);

        return response()->json(['ok' => true] + $this->x->preferences($this->me($r)));
    }

    public function privacy(Request $r): JsonResponse
    {
        return response()->json(['ok' => true] + $this->x->privacy($this->me($r)));
    }

    public function acceptPrivacy(Request $r): JsonResponse
    {
        $this->x->acceptPrivacy($this->me($r));

        return response()->json(['ok' => true] + $this->x->privacy($this->me($r)));
    }

    public function export(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $this->x->exportData($this->me($r))])->header('Cache-Control', 'no-store');
    }
}
