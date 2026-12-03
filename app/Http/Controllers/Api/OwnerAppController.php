<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\User;
use App\Services\ExpenseService;
use App\Services\HrService;
use App\Services\LeaveService;
use App\Services\OverviewService;
use App\Services\Push\Notifier;
use App\Services\PurchasingService;
use App\Services\StockControlService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The owner / management phone app: how the business is doing and the decisions waiting for you.
 * It only reads, except for approvals, which go through the same services (and the same rules, e.g. nobody approves their own work) as the website.
 */
class OwnerAppController extends Controller
{
    public function __construct(private readonly StockControlService $stock, private readonly PurchasingService $purchasing, private readonly LeaveService $leave, private readonly ExpenseService $expenses, private readonly HrService $hr) {}

    private function wrap(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            throw new ApiError((string) collect($e->errors())->flatten()->first(), 'VALIDATION_FAILED', 422);
        }
    }

    public function summary(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! $u->allows('sales.view')) {
            throw new ApiError('You are not allowed to see sales.', 'FORBIDDEN', 403);
        }
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $today = now()->toDateString();
        $closed = fn () => Sale::visibleTo($u)->where('sales.status', 'closed');
        $perSite = (clone $closed())->whereDate('sales.business_date', $today)->selectRaw('site_id, currency, sum(total_cents) t, count(*) n')->groupBy('site_id', 'currency')->get()->groupBy('site_id');
        $weekRows = (clone $closed())->whereDate('sales.business_date', '>=', now()->subDays(6)->toDateString())->selectRaw('business_date d, currency, sum(total_cents) t, count(*) n')->groupBy('business_date', 'currency')->get();
        $cur = app(OverviewService::class)->currency($sites);
        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = now()->subDays($i)->toDateString();
            $rows = $weekRows->filter(fn ($x) => substr((string) $x->d, 0, 10) === $d && strtoupper((string) $x->currency) === $cur);
            $days[] = ['date' => $d, 'total_cents' => (int) $rows->sum('t'), 'count' => (int) $rows->sum('n')];
        }
        $others = $weekRows->filter(fn ($x) => strtoupper((string) $x->currency) !== $cur)->sum('n');
        $stock = $u->allows('purchasing.view') ? app(OverviewService::class)->stock($u, $sites) : null;

        return response()->json(['ok' => true, 'plugins' => \App\Services\SmartOps::enabled() ? ['smart_ops'] : [], 'currency' => $cur, 'today' => $today,
            'sites' => $sites->map(function ($s) use ($perSite) {
                $rows = $perSite[$s->id] ?? collect();
                $seen = $s->last_seen_at;

                return ['id' => $s->id, 'name' => $s->name, 'currency' => $s->currency, 'total_cents' => (int) $rows->sum('t'), 'count' => (int) $rows->sum('n'),
                    'last_seen_at' => $seen?->toIso8601String(), 'online' => $seen ? $seen->gt(now()->subMinutes(15)) : false];
            })->values(),
            'week' => $days, 'week_other_currency_sales' => (int) $others,
            'stock' => $stock ? ['low' => $stock['low'], 'low_list' => array_slice($stock['low_list'], 0, 6), 'open_counts' => $stock['open_counts']] : null,
            'approvals' => $this->pending($u)->count(),
            'unread' => DB::table('user_notifications')->where('user_id', $u->id)->whereNull('read_at')->count()]);
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    private function pending(User $u)
    {
        $out = collect();
        $second = (bool) Setting::get('require_second_approver');
        if ($u->allows('stock.adjust')) {
            StockCount::where('status', 'submitted')->orderBy('updated_at')->get()->filter(fn ($c) => $u->canSeeSite($c->site_id))->each(function ($c) use (&$out, $u, $second) {
                $lines = StockCountLine::where('stock_count_id', $c->id)->get()->whereNotNull('counted_qty');
                $out->push(['type' => 'count', 'id' => $c->id, 'number' => $c->number, 'site' => Site::where('id', $c->site_id)->value('name'), 'by' => User::where('id', $c->created_by)->value('name'),
                    'at' => $c->updated_at?->toIso8601String(), 'summary' => $lines->count().' counted, '.$lines->filter(fn ($l) => abs($l->counted_qty - $l->expected_qty) > 0.0005)->count().' differences',
                    'can_decide' => ! ($second && (int) $c->created_by === $u->id)]);
            });
        }
        if ($u->allows('purchasing.approve')) {
            PurchaseOrder::with(['supplier', 'lines'])->where('status', 'submitted')->orderBy('updated_at')->get()->filter(fn ($p) => $u->canSeeSite($p->site_id))->each(function ($p) use (&$out, $u, $second) {
                $out->push(['type' => 'po', 'id' => $p->id, 'number' => $p->number ?: 'Order '.$p->id, 'site' => Site::where('id', $p->site_id)->value('name'), 'by' => User::where('id', $p->created_by)->value('name'),
                    'at' => $p->updated_at?->toIso8601String(), 'summary' => ($p->supplier?->name ?? 'Supplier').' · '.$p->lines->count().' lines · '.number_format($p->totalCents() / 100, 2),
                    'can_decide' => ! ($second && (int) $p->created_by === $u->id)]);
            });
        }

        if ($u->allows('leave.approve')) {
            LeaveRequest::where('status', 'requested')->whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))->orderBy('updated_at')->get()->each(function ($l) use (&$out, $u) {
                $e = Employee::find($l->employee_id);
                $out->push(['type' => 'leave', 'id' => $l->id, 'number' => $l->number ?: 'Leave '.$l->id, 'site' => null, 'by' => $e?->display_name, 'at' => $l->updated_at?->toIso8601String(),
                    'summary' => ($e?->display_name ?? 'Employee').' · '.(LeaveType::where('id', $l->leave_type_id)->value('name') ?? 'Leave').' · '.$l->days.' day(s) from '.substr((string) $l->starts_on, 0, 10),
                    'can_decide' => ! ($e && $e->user_id && (int) $e->user_id === $u->id)]);
            });
        }
        if ($u->allows('finance.approve')) {
            Expense::with(['claimant', 'category'])->where('status', 'submitted')->orderBy('updated_at')->get()->filter(fn ($x) => $u->canSeeSite($x->site_id))->each(function ($x) use (&$out, $u, $second) {
                $out->push(['type' => 'exp', 'id' => $x->id, 'number' => $x->number ?: 'Claim '.$x->id, 'site' => Site::where('id', $x->site_id)->value('name'), 'by' => $x->claimant?->name, 'at' => $x->updated_at?->toIso8601String(),
                    'summary' => ($x->category?->name ?? 'Expense').' · '.number_format($x->amount_cents / 100, 2).' '.$x->currency.' · '.mb_substr((string) $x->description, 0, 60),
                    'can_decide' => ! ($second && (int) $x->claimant_id === $u->id)]);
            });
        }

        return $out->sortBy('at')->values();
    }

    public function approvals(Request $r): JsonResponse
    {
        return response()->json(['ok' => true, 'items' => $this->pending($r->user())]);
    }

    public function approval(Request $r, string $type, int $id): JsonResponse
    {
        $u = $r->user();
        if ($type === 'count') {
            abort_unless($u->allows('stock.adjust'), 403);
            $c = StockCount::findOrFail($id);
            abort_unless($u->canSeeSite($c->site_id), 403);
            $lines = StockCountLine::where('stock_count_id', $c->id)->with('item')->get()->whereNotNull('counted_qty');

            return response()->json(['ok' => true, 'type' => 'count', 'id' => $c->id, 'number' => $c->number, 'status' => $c->status, 'site' => Site::where('id', $c->site_id)->value('name'),
                'lines' => $lines->map(fn ($l) => ['name' => $l->item->name, 'unit' => $l->item->unit, 'counted' => $l->counted_qty, 'expected' => $l->expected_qty, 'variance' => round($l->counted_qty - $l->expected_qty, 3)])
                    ->sortByDesc(fn ($l) => abs($l['variance']))->values()]);
        }
        if ($type === 'po') {
            abort_unless($u->allows('purchasing.approve'), 403);
            $p = PurchaseOrder::with(['supplier', 'lines.item'])->findOrFail($id);
            abort_unless($u->canSeeSite($p->site_id), 403);

            return response()->json(['ok' => true, 'type' => 'po', 'id' => $p->id, 'number' => $p->number, 'status' => $p->status, 'site' => Site::where('id', $p->site_id)->value('name'), 'supplier' => $p->supplier?->name, 'notes' => $p->notes,
                'total_cents' => $p->totalCents(), 'lines' => $p->lines->map(fn ($l) => ['name' => $l->item->name, 'unit' => $l->item->unit, 'qty' => $l->qty, 'unit_cost_cents' => $l->unit_cost_cents])->values()]);
        }
        if ($type === 'leave') {
            abort_unless($u->allows('leave.approve'), 403);
            $l = LeaveRequest::findOrFail($id);
            abort_unless($this->hr->scope($u)->where('employees.id', $l->employee_id)->exists(), 403);
            $e = Employee::find($l->employee_id);

            return response()->json(['ok' => true, 'type' => 'leave', 'id' => $l->id, 'number' => $l->number, 'status' => $l->status, 'site' => null, 'employee' => $e?->display_name,
                'leave_type' => LeaveType::where('id', $l->leave_type_id)->value('name'), 'starts_on' => substr((string) $l->starts_on, 0, 10), 'ends_on' => substr((string) $l->ends_on, 0, 10), 'days' => $l->days, 'half_day' => (bool) $l->half_day,
                'note' => $l->note, 'balance' => $this->leave->balance($l->employee_id, $l->leave_type_id)]);
        }
        if ($type === 'exp') {
            abort_unless($u->allows('finance.approve'), 403);
            $x = Expense::with(['claimant', 'category'])->findOrFail($id);
            abort_unless($u->canSeeSite($x->site_id), 403);

            return response()->json(['ok' => true, 'type' => 'exp', 'id' => $x->id, 'number' => $x->number, 'status' => $x->status, 'site' => Site::where('id', $x->site_id)->value('name'), 'claimant' => $x->claimant?->name,
                'category' => $x->category?->name, 'description' => $x->description, 'amount_cents' => (int) $x->amount_cents, 'currency' => $x->currency, 'date' => substr((string) $x->expense_date, 0, 10), 'receipt_ref' => $x->receipt_ref]);
        }
        throw new ApiError('Unknown item.', 'NOT_FOUND', 404);
    }

    public function decide(Request $r, string $type, int $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['approve', 'reject'], true), 404);
        $in = $r->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $u = $r->user();

        return $this->wrap(function () use ($u, $type, $id, $action, $in) {
            if ($type === 'count') {
                $c = StockCount::findOrFail($id);
                abort_unless($u->canSeeSite($c->site_id), 403);
                $c = $this->stock->countAction($u, $c, $action, $in['reason'] ?? null);

                return response()->json(['ok' => true, 'status' => $c->status]);
            }
            if ($type === 'po') {
                $p = PurchaseOrder::findOrFail($id);
                abort_unless($u->canSeeSite($p->site_id), 403);
                $p = $this->purchasing->transition($u, $p, $action, $in['reason'] ?? null);

                return response()->json(['ok' => true, 'status' => $p->status]);
            }
            if ($type === 'leave') {
                $l = $this->leave->act($u, LeaveRequest::findOrFail($id), $action, $in['reason'] ?? null);

                return response()->json(['ok' => true, 'status' => $l->status]);
            }
            if ($type === 'exp') {
                $x = $this->expenses->act($u, Expense::findOrFail($id), $action, $in['reason'] ?? null);

                return response()->json(['ok' => true, 'status' => $x->status]);
            }
            throw new ApiError('Unknown item.', 'NOT_FOUND', 404);
        });
    }

    // ---- notifications and push ----------------------------------------------------------------------------------------------------

    public function notifications(Request $r): JsonResponse
    {
        $rows = DB::table('user_notifications')->where('user_id', $r->user()->id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['ok' => true, 'unread' => $rows->whereNull('read_at')->count(), 'notifications' => $rows->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'title' => $n->title, 'body' => $n->body,
            'data' => $n->data ? json_decode($n->data, true) : null, 'read' => $n->read_at !== null, 'at' => (string) $n->created_at])->values()]);
    }

    public function markRead(Request $r): JsonResponse
    {
        DB::table('user_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function pushKey(): JsonResponse
    {
        return response()->json(['ok' => true, 'public_key' => Notifier::vapid()['public']]);
    }

    public function subscribe(Request $r): JsonResponse
    {
        $in = $r->validate(['endpoint' => ['required', 'url', 'max:1000'], 'keys.p256dh' => ['required', 'string', 'max:160'], 'keys.auth' => ['required', 'string', 'max:40']]);
        DB::table('user_push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $in['endpoint'])], ['user_id' => $r->user()->id, 'endpoint' => $in['endpoint'],
            'p256dh' => $in['keys']['p256dh'], 'auth' => $in['keys']['auth'], 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $r): JsonResponse
    {
        $in = $r->validate(['endpoint' => ['required', 'string', 'max:1000']]);
        DB::table('user_push_subscriptions')->where('user_id', $r->user()->id)->where('endpoint_hash', hash('sha256', $in['endpoint']))->delete();

        return response()->json(['ok' => true]);
    }
}
