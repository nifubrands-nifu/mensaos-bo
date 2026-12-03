<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\Site;
use App\Models\StockCount;
use App\Models\StockItem;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\StockControlService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Stock counts and transfers between sites. */
class StockControlController extends Controller
{
    public function __construct(private readonly StockControlService $svc) {}

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }

    private function history(string $type, int $id)
    {
        $h = AuditEntry::where('entity_type', $type)->where('entity_id', (string) $id)->orderBy('id')->get();
        $names = User::whereIn('id', $h->pluck('actor_user_id')->filter())->pluck('name', 'id');

        return $h->map(fn ($e) => ['when' => $e->created_at?->format('Y-m-d H:i'), 'action' => $e->action, 'by' => $names[$e->actor_user_id] ?? '—', 'reason' => $e->reason]);
    }

    // counts
    public function counts(Request $r)
    {
        $q = StockCount::orderByDesc('id')->limit(200);
        if (($ids = $r->user()->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }

        return view('stockctl.counts', ['rows' => $q->get(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'siteNames' => Site::pluck('name', 'id'), 'can' => $r->user()->allows('stock.adjust'),
            'storages' => \App\Models\Storage::where('is_active', true)->whereIn('site_id', Site::visibleTo($r->user())->select('id'))->orderBy('name')->get()]);
    }

    public function startCount(Request $r)
    {
        return $this->guard(fn () => redirect()->route('stockctl.count', $this->svc->startCount($r->user(), (int) $r->input('site'), $r->input('notes'), $r->input('storage_id')))->with('ok', 'Count started. Stock on hand was captured as the expected figure.'));
    }

    public function count(Request $r, StockCount $count)
    {
        abort_unless($r->user()->canSeeSite($count->site_id), 403);

        $rec = app(\App\Services\StockReconciliationService::class);
        $show = $count->status !== 'open';      // blind: counters do not see what is expected until the count is submitted
        $case = $show ? $rec->caseOf($count) : null;

        return view('stockctl.count', ['c' => $count->load('lines.item'), 'site' => Site::find($count->site_id), 'history' => $this->history('stock_count', $count->id), 'can' => $r->user()->allows('stock.adjust'),
            'show' => $show, 'fig' => $show ? $rec->figures($count) : null, 'case' => $case, 'disps' => $case ? $case->dispositions : collect(), 'left' => $case ? $rec->remaining($case) : null,
            'respIds' => $rec->responsibles($count), 'needsDecision' => $show && $rec->required($count), 'canCharge' => $r->user()->allows('stock.chargeback'),
            'names' => \App\Models\Employee::pluck('display_name', 'id'), 'employees' => \App\Models\Employee::whereIn('status', ['active', 'suspended'])->orderBy('display_name')->get(['id', 'display_name']),
            'accounts' => \App\Models\GlAccount::where('type', 'expense')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']), 'suppliers' => \App\Models\Supplier::orderBy('name')->get(['id', 'name']),
            'storageName' => $count->storage_id ? \App\Models\Storage::find($count->storage_id)?->name : null]);
    }

    public function saveCount(Request $r, StockCount $count)
    {
        return $this->guard(function () use ($r, $count) {
            $this->svc->saveCounts($r->user(), $count, (array) $r->input('counted', []));
            if ($r->input('do') === 'submit') {
                $this->svc->countAction($r->user(), $count, 'submit');
            }

            return redirect()->route('stockctl.count', $count)->with('ok', $r->input('do') === 'submit' ? 'Submitted for approval.' : 'Counts saved.');
        });
    }

    public function countAct(Request $r, StockCount $count, string $action)
    {
        return $this->guard(function () use ($r, $count, $action) {
            $this->svc->countAction($r->user(), $count, $action, $r->input('reason'));

            return redirect()->route('stockctl.count', $count)->with('ok', 'Done.');
        });
    }

    // transfers
    public function transfers(Request $r)
    {
        $dr = \App\Support\DateRange::parse($r->all());
        $q = StockTransfer::orderByDesc('id')->limit(200);
        $dr->apply($q, 'created_at');
        if (($ids = $r->user()->siteIds()) !== null) {
            $q->where(fn ($w) => $w->whereIn('from_site_id', $ids)->orWhereIn('to_site_id', $ids));
        }

        return view('stockctl.transfers', ['dr' => $dr, 'rows' => $q->get(), 'siteNames' => Site::pluck('name', 'id'), 'can' => $r->user()->allows('stock.transfer')]);
    }

    public function transferForm(Request $r, ?StockTransfer $transfer = null)
    {
        if ($transfer) {
            abort_unless($r->user()->canSeeSite($transfer->from_site_id) && $transfer->status === 'draft', 403);
        }

        return view('stockctl.transfer-form', ['t' => $transfer?->load('lines'), 'from' => Site::visibleTo($r->user())->orderBy('name')->get(), 'to' => Site::where('is_active', true)->orderBy('name')->get(), 'items' => StockItem::where('is_active', true)->orderBy('name')->get()]);
    }

    public function saveTransfer(Request $r, ?StockTransfer $transfer = null)
    {
        return $this->guard(function () use ($r, $transfer) {
            $t = $this->svc->saveTransfer($r->user(), $transfer, (int) $r->input('from_site_id'), (int) $r->input('to_site_id'), array_values(array_map(fn ($l) => (array) $l, (array) $r->input('lines', []))), $r->input('notes'));

            return redirect()->route('stockctl.transfer', $t)->with('ok', 'Saved as a draft. Stock only moves when you send it.');
        });
    }

    public function transfer(Request $r, StockTransfer $transfer)
    {
        abort_unless($r->user()->canSeeSite($transfer->from_site_id) || $r->user()->canSeeSite($transfer->to_site_id), 403);

        return view('stockctl.transfer', ['t' => $transfer->load('lines.item'), 'siteNames' => Site::pluck('name', 'id'), 'history' => $this->history('stock_transfer', $transfer->id), 'u' => $r->user()]);
    }

    public function transferAct(Request $r, StockTransfer $transfer, string $action)
    {
        return $this->guard(function () use ($r, $transfer, $action) {
            if ($action === 'receive') {
                $this->svc->receiveTransfer($r->user(), $transfer, (array) $r->input('qty', []), $r->input('reason'));
            } else {
                $this->svc->sendOrCancel($r->user(), $transfer, $action, $r->input('reason'));
            }

            return redirect()->route('stockctl.transfer', $transfer)->with('ok', 'Done.');
        });
    }

    public function dispose(Request $r, StockCount $count)
    {
        return $this->guard(function () use ($r, $count) {
            app(\App\Services\StockReconciliationService::class)->dispose($r->user(), $count, (string) $r->input('kind'), $r->only(['amount', 'reason', 'account_id', 'supplier_id', 'employee_ids', 'penalty']));

            return redirect()->route('stockctl.count', $count)->with('ok', 'Saved.');
        });
    }

    public function disposition(Request $r, StockCount $count, int $disposition, string $action)
    {
        return $this->guard(function () use ($r, $count, $disposition, $action) {
            $d = \App\Models\VarianceDisposition::findOrFail($disposition);
            abort_unless(\App\Models\StockReconciliation::where('id', $d->stock_reconciliation_id)->where('stock_count_id', $count->id)->exists(), 404);
            $svc = app(\App\Services\StockReconciliationService::class);
            match ($action) {
                'approve' => $svc->approve($r->user(), $d),
                'acknowledge' => $svc->acknowledge($r->user(), $d),
                'settle' => $svc->settle($r->user(), $d, (string) $r->input('method'), $r->input('reference')),
                'dispute' => $svc->dispute($r->user(), $d, (string) $r->input('note')),
                'release' => $svc->release($r->user(), $d),
                'cancel' => $svc->cancel($r->user(), $d, (string) $r->input('reason')),
            };

            return redirect()->route('stockctl.count', $count)->with('ok', 'Done.');
        });
    }
}
