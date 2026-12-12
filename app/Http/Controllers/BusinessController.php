<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\SupplierInvoice;
use App\Services\PerformanceService;
use App\Services\RosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Business menu: key indicators with the previous period beside them, the labour picture (planned against worked hours),
 * and the Purchase process board (order, receiving, invoicing, payment). Read-only: every number links to the screen that owns it.
 */
class BusinessController extends Controller
{
    private function scope(Request $r): array
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $id = (int) $r->query('site') ?: null;
        $ids = $id && $sites->contains('id', $id) ? [$id] : $sites->pluck('id')->all();
        $period = in_array($r->query('period'), ['week', 'month', 'quarter'], true) ? $r->query('period') : 'month';

        return [$sites, $id, $ids, $period];
    }

    private static function change(int|float $now, int|float $before): ?float
    {
        return $before > 0 ? round(($now - $before) / $before * 100, 1) : null;
    }

    /** @return array{cents: int, n: int} */
    private function sales(string $from, string $to, array $ids): array
    {
        $r = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->selectRaw('coalesce(sum(total_cents),0) t, count(*) n')->first();

        return ['cents' => (int) $r->t, 'n' => (int) $r->n];
    }

    /** @return array{hours: float, planned: float} */
    private function labourHours(string $from, string $to, array $ids): array
    {
        $perf = app(PerformanceService::class);
        $worked = collect($perf->attendance($from, $to))->sum('hours');
        $planned = RotaShift::where('status', 'published')->whereNotNull('employee_id')->whereIn('site_id', $ids)->whereBetween('work_date', [$from, $to])->get()
            ->sum(fn ($s) => max(0, RosterService::minutes($s->start_time, $s->end_time) - $s->break_minutes)) / 60;

        return ['hours' => round($worked, 1), 'planned' => round($planned, 1)];
    }

    public function indicators(Request $r)
    {
        abort_unless($r->user()->allows('sales.view'), 403);
        [$sites, $siteId, $ids, $period] = $this->scope($r);
        [$from, $to, $pFrom, $pTo] = app(PerformanceService::class)->period($period);
        $now = $this->sales($from, $to, $ids);
        $was = $this->sales($pFrom, $pTo, $ids);
        $lab = $this->labourHours($from, $to, $ids);
        $labWas = $this->labourHours($pFrom, $pTo, $ids);
        $buy = fn (string $a, string $b) => (int) DB::table('supplier_invoices')->whereIn('site_id', $ids)->whereNotIn('status', ['void'])->whereDate('invoice_date', '>=', $a)->whereDate('invoice_date', '<=', $b)->sum('stated_total_cents');
        $avg = fn (array $s) => $s['n'] ? intdiv($s['cents'], $s['n']) : 0;
        $perHour = fn (array $s, array $l) => $l['hours'] > 0 ? (int) round($s['cents'] / $l['hours']) : 0;
        $rows = [
            ['Sales', $now['cents'], $was['cents'], 'money', route('mdash.show', 'sales')],
            ['Orders', $now['n'], $was['n'], 'num', route('sales.index')],
            ['Average order', $avg($now), $avg($was), 'money', null],
            ['Purchases invoiced', $buy($from, $to), $buy($pFrom, $pTo), 'money', route('invoices.index')],
            ['Hours worked', $lab['hours'], $labWas['hours'], 'num', route('business.labour')],
            ['Sales per hour worked', $perHour($now, $lab), $perHour($was, $labWas), 'money', route('business.labour')],
        ];

        return view('business.indicators', ['sites' => $sites, 'siteId' => $siteId, 'period' => $period, 'from' => $from, 'to' => $to, 'pFrom' => $pFrom, 'pTo' => $pTo,
            'rows' => collect($rows)->map(fn ($x) => ['label' => $x[0], 'now' => $x[1], 'was' => $x[2], 'fmt' => $x[3], 'url' => $x[4], 'pct' => self::change($x[1], $x[2])]),
            'cur' => (string) (DB::table('sales')->whereIn('site_id', $ids)->groupBy('currency')->orderByRaw('count(*) desc')->value('currency') ?: '')]);
    }

    public function labour(Request $r)
    {
        abort_unless($r->user()->allows('hr.view'), 403);
        [$sites, $siteId, $ids, $period] = $this->scope($r);
        [$from, $to] = app(PerformanceService::class)->period($period);
        $out = [];
        foreach ($sites->whereIn('id', $ids) as $s) {
            $l = $this->labourHours($from, $to, [$s->id]);
            $sl = $this->sales($from, $to, [$s->id]);
            $out[] = ['site' => $s, 'planned' => $l['planned'], 'worked' => $l['hours'], 'diff' => round($l['hours'] - $l['planned'], 1), 'cents' => $sl['cents'], 'perHour' => $l['hours'] > 0 ? (int) round($sl['cents'] / $l['hours']) : 0];
        }

        return view('business.labour', ['sites' => $sites, 'siteId' => $siteId, 'period' => $period, 'from' => $from, 'to' => $to, 'rows' => collect($out)]);
    }

    /** Purchase order, receiving, invoicing, payment: how many documents wait at each stage. */
    public function purchaseProcess(Request $r)
    {
        abort_unless($r->user()->allows('purchasing.view'), 403);
        [$sites, $siteId, $ids] = $this->scope($r);
        $po = PurchaseOrder::whereIn('site_id', $ids);
        $inv = SupplierInvoice::whereIn('site_id', $ids);
        $stages = [
            ['1', 'Purchase order', 'Drafts and orders awaiting approval or sending', (clone $po)->whereIn('status', ['draft', 'submitted'])->count(), route('purchasing.orders', ['status' => 'submitted']), null],
            ['2', 'Receiving', 'Approved orders still waiting for goods', (clone $po)->whereIn('status', ['approved', 'partially_received'])->count(), route('purchasing.orders', ['status' => 'approved']), null],
            ['3', 'Invoicing', 'Invoices entered and waiting for approval', (clone $inv)->where('status', 'entered')->count(), route('invoices.index'), (clone $inv)->where('status', 'disputed')->count().' disputed'],
            ['4', 'Payment', 'Approved invoices not yet paid', (clone $inv)->where('status', 'approved')->where(fn ($q) => $q->whereNull('payment_batch_id')->orWhereIn('payment_batch_id', DB::table('payment_batches')->whereNotIn('status', ['paid'])->pluck('id')))->count(), route('invoices.index'), null],
            ['5', 'All orders', 'Every order, whatever its stage', (clone $po)->count(), route('purchasing.orders'), null],
        ];

        return view('business.purchase', ['sites' => $sites, 'siteId' => $siteId, 'stages' => $stages,
            'overdue' => (clone $inv)->where('status', 'approved')->whereDate('due_date', '<', now()->toDateString())->count()]);
    }
}
