<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Site;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketPackageItem;
use App\Models\TicketType;
use App\Services\TicketDelivery;
use App\Services\TicketingService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** What a till needs to sell event tickets at the counter and to take a ticket voucher off a bill. The money of a till sale stays with the till (its shift); tickets are sent to the guest from here. */
class TicketSyncController extends Controller
{
    public function __construct(private readonly TicketingService $svc) {}

    private function site(Request $r): Site
    {
        return $r->attributes->get('site');
    }

    private function run(callable $f): JsonResponse
    {
        try {
            return response()->json(['ok' => true] + $f());
        } catch (ApiError $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'error' => collect($e->errors())->flatten()->first(), 'code' => 'INVALID'], 422);
        }
    }

    /** GET tickets: the events whose tickets may be sold at the till, with what each ticket type is and how many are left. */
    public function events(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $site = $this->site($r);
            $events = Event::where('site_id', $site->id)->where('is_ticketed', true)->where('sales_channel', '!=', 'online')->whereIn('status', ['quoted', 'confirmed'])->where('ends_at', '>=', now())->orderBy('starts_at')->get();
            $out = [];
            foreach ($events as $e) {
                $all = $this->svc->eventLeft($e);
                $types = TicketType::where('event_id', $e->id)->where('is_active', true)->orderBy('price_cents')->get()->filter(fn ($t) => (! $t->sales_start || $t->sales_start->lte(now())) && (! $t->sales_end || $t->sales_end->gte(now())));
                $out[] = ['id' => $e->id, 'number' => $e->number, 'name' => $e->name, 'starts_at' => $e->starts_at->utc()->toIso8601String(), 'ends_at' => $e->ends_at->utc()->toIso8601String(), 'left' => $all,
                    'types' => $types->map(function ($t) use ($all) {
                        $left = max(0, $t->capacity - $this->svc->sold($t));

                        return ['id' => $t->id, 'name' => $t->name, 'price_cents' => (int) $t->price_cents, 'kind' => $t->kind, 'voucher_cents' => (int) $t->voucher_cents, 'description' => $t->description, 'per_order_max' => (int) $t->per_order_max,
                            'left' => $all === null ? $left : min($left, $all), 'items' => TicketPackageItem::where('ticket_type_id', $t->id)->orderBy('sort')->get()->map(fn ($i) => ['name' => $i->name, 'qty' => (int) $i->qty])->all()];
                    })->values()->all()];
            }

            return ['events' => $out, 'currency' => $site->currency ?: 'KES'];
        });
    }

    /** POST tickets/sell: event_id, qty {type id: count}, buyer_name, phone, method (cash|mpesa|card|bank), pos_ref, key. Answers with what the receipt needs. */
    public function sell(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $site = $this->site($r);
            $o = $this->svc->sellForPos($site, $r->only(['event_id', 'qty', 'buyer_name', 'phone', 'email', 'method', 'pos_ref', 'holders']), $r->input('key'));
            $e = Event::find($o->event_id);
            $types = TicketType::where('event_id', $e->id)->get()->keyBy('id');
            $tickets = Ticket::where('ticket_order_id', $o->id)->orderBy('id')->get();

            return ['order' => ['number' => $o->number, 'total_cents' => (int) $o->total_cents, 'method' => $o->method, 'buyer' => $o->buyer_name, 'phone' => $o->phone, 'whatsapp' => $o->wa_status, 'pdf' => app(TicketDelivery::class)->url($o)],
                'event' => ['name' => $e->name, 'starts_at' => $e->starts_at->utc()->toIso8601String()],
                'lines' => $tickets->groupBy('ticket_type_id')->map(fn ($g, $id) => ['name' => $types[$id]->name ?? 'Ticket', 'qty' => $g->count(), 'unit_cents' => (int) $g->first()->price_cents, 'total_cents' => (int) $g->sum('price_cents')])->values()->all(),
                'codes' => $tickets->pluck('code')->all()];
        });
    }

    /** GET tickets/voucher/{code} */
    public function voucher(Request $r, string $code): JsonResponse
    {
        return $this->run(function () use ($r, $code) {
            $v = $this->svc->voucherInfo($code, $this->site($r)->id);

            return $v ? ['voucher' => $v] : throw new ApiError('No such voucher at this site.', 'NOT_FOUND', 404);
        });
    }

    /** POST tickets/voucher/redeem: code, cents, ref (the till's order number, so a retry does not take it twice). */
    public function redeem(Request $r): JsonResponse
    {
        return $this->run(fn () => ['voucher' => $this->svc->redeemVoucher((string) $r->input('code'), (int) $r->input('cents'), (string) $r->input('ref'), $this->site($r)->id)]);
    }

    /** POST tickets/voucher/void: the till refunded a payment made with this voucher, so the voucher is cancelled. */
    public function voidVoucher(Request $r): JsonResponse
    {
        return $this->run(fn () => ['voucher' => $this->svc->voidVoucher((string) $r->input('code'), (string) $r->input('reason'), $this->site($r)->id)]);
    }

    /** GET tickets/orders?numbers=A,B: whether the till's ticket orders still stand (paid) or were refunded in the Back Office. */
    public function orderStatuses(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $site = $this->site($r);
            $numbers = array_slice(array_filter(array_map('trim', explode(',', (string) $r->query('numbers')))), 0, 200);

            return ['orders' => \App\Models\TicketOrder::where('site_id', $site->id)->whereIn('number', $numbers)->pluck('status', 'number')->all()];
        });
    }
}
