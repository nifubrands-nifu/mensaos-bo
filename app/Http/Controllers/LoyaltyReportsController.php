<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Site;
use App\Services\LoyaltyService;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Loyalty reports. Every figure is a sum over ledger or run rows, so it can be traced to the lines behind it. CSV export with ?csv=1. */
class LoyaltyReportsController extends Controller
{
    public const REPORTS = ['liability' => 'What we owe guests', 'wallet' => 'Wallet movements', 'campaigns' => 'Campaign performance', 'combos' => 'Combo sales', 'offline' => 'Offline payments and exceptions',
        'messages' => 'Messaging', 'guests' => 'Guest activity', 'statement' => 'Guest statement'];

    public function index()
    {
        return view('loyalty.reports', ['reports' => self::REPORTS, 'report' => null, 'data' => null, 'from' => null, 'to' => null]);
    }

    public function show(Request $r, string $report)
    {
        isset(self::REPORTS[$report]) || abort(404);
        $to = $r->filled('to') ? Carbon::parse($r->query('to'))->endOfDay() : now()->endOfDay();
        $from = $r->filled('from') ? Carbon::parse($r->query('from'))->startOfDay() : $to->copy()->subDays(29)->startOfDay();
        $data = $this->{'r_'.$report}($r, $from, $to);
        if ($r->boolean('csv')) {
            $out = fopen('php://temp', 'w+');
            fputcsv($out, $data['columns']);
            foreach ($data['rows'] as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row));   // never let a cell run as a formula
            }
            rewind($out);

            return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="loyalty-'.$report.'-'.now()->format('Ymd').'.csv"']);
        }

        return view('loyalty.reports', ['reports' => self::REPORTS, 'report' => $report, 'data' => $data, 'from' => $from, 'to' => $to]);
    }

    private function m(int|float|string|null $c): string
    {
        return number_format(((int) $c) / 100, 2);
    }

    /** @return array{title: string, kpis: array<string, string|int>, columns: list<string>, rows: list<list<mixed>>, note?: string} */
    private function r_liability(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = [];
        $total = 0;
        foreach (DB::table('wallet_programs')->orderBy('name')->get() as $p) {
            $bal = (int) DB::table('wallet_ledger')->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_ledger.account_id')->where('wallet_accounts.program_id', $p->id)->sum('amount_cents');
            $held = (int) DB::table('wallet_holds')->join('wallet_accounts', 'wallet_accounts.id', '=', 'wallet_holds.account_id')->where('wallet_accounts.program_id', $p->id)->where('state', 'held')->where('expires_at', '>', now())->sum('amount_cents');
            $n = DB::table('wallet_accounts')->where('program_id', $p->id)->count();
            $rows[] = [$p->name, $p->type, $p->currency, $n, $this->m($bal), $this->m($held)];
            $total += $p->type === 'deposit' ? $bal : 0;
        }
        $rule = app(LoyaltyService::class)->ruleOn(now()->toDateString());
        $pts = (int) DB::table('loyalty_ledger')->sum('points');
        $worth = $rule ? $pts * (int) $rule->redeem_value_cents : 0;

        return ['title' => 'What we owe guests', 'kpis' => ['Deposit wallets (money held)' => $this->m($total), 'Points outstanding' => number_format($pts), 'Points worth' => $this->m($worth)],
            'columns' => ['Program', 'Kind', 'Currency', 'Accounts', 'Balance', 'Held'], 'rows' => $rows, 'note' => 'Deposit balances are money guests paid in and not yet spent. Allowance balances are not owed money.'];
    }

    private function r_wallet(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('wallet_ledger as l')->join('wallet_accounts as a', 'a.id', '=', 'l.account_id')->join('wallet_programs as p', 'p.id', '=', 'a.program_id')->whereBetween('l.created_at', [$from, $to])
            ->groupBy('p.name', 'l.type')->orderBy('p.name')->selectRaw('p.name, l.type, count(*) n, sum(l.amount_cents) s')->get()->map(fn ($x) => [$x->name, ucfirst($x->type), $x->n, $this->m($x->s)])->all();

        return ['title' => 'Wallet movements', 'kpis' => ['Lines' => array_sum(array_column($rows, 2))], 'columns' => ['Program', 'Kind', 'Lines', 'Amount'], 'rows' => $rows];
    }

    private function r_campaigns(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('loyalty_campaign_runs as r')->join('loyalty_campaigns as c', 'c.id', '=', 'r.campaign_id')->whereBetween('r.applied_at', [$from, $to])->groupBy('c.code', 'c.name')->orderBy('c.code')
            ->selectRaw("c.code, c.name, count(*) n, sum(case when r.status='reversed' then 1 else 0 end) rev, sum(r.discount_cents) d, sum(r.bonus_points) b, count(distinct r.customer_id) g")->get()
            ->map(fn ($x) => [$x->code, $x->name, $x->n, $x->rev, $x->g, $this->m($x->d), $x->b])->all();

        return ['title' => 'Campaign performance', 'kpis' => ['Campaign uses' => array_sum(array_column($rows, 2)), 'Reversed' => array_sum(array_column($rows, 3))], 'columns' => ['Code', 'Campaign', 'Uses', 'Reversed', 'Guests', 'Discount given', 'Bonus points'], 'rows' => $rows];
    }

    private function r_combos(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('combo_allocations as a')->join('combos as c', 'c.id', '=', 'a.combo_id')->whereBetween('a.created_at', [$from, $to])->groupBy('c.code', 'c.name')->orderBy('c.code')
            ->selectRaw("c.code, c.name, sum(case when a.status='applied' then a.times else 0 end) n, sum(case when a.status='applied' then a.package_cents else 0 end) pk, sum(case when a.status='applied' then a.saving_cents else 0 end) sv")->get()
            ->map(fn ($x) => [$x->code, $x->name, (int) $x->n, $this->m($x->pk), $this->m($x->sv)])->all();

        return ['title' => 'Combo sales', 'kpis' => ['Combos sold' => array_sum(array_column($rows, 2))], 'columns' => ['Code', 'Combo', 'Sold', 'Package sales', 'Guest saving'], 'rows' => $rows];
    }

    private function r_offline(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('wallet_ledger as l')->join('wallet_accounts as a', 'a.id', '=', 'l.account_id')->join('customers as c', 'c.id', '=', 'a.customer_id')->where('l.offline', true)->whereBetween('l.created_at', [$from, $to])->orderByDesc('l.id')->limit(500)
            ->get(['l.created_at', 'c.display_name', 'l.amount_cents', 'l.order_ref', 'l.site_id', 'l.id', 'a.id as account'])->map(function ($x) {
                $bal = (int) DB::table('wallet_ledger')->where('account_id', $x->account)->sum('amount_cents');

                return [$x->created_at, $x->display_name, Site::find($x->site_id)?->name, $x->order_ref, $this->m(-$x->amount_cents), $this->m($bal)];
            })->all();
        $open = DB::table('wallet_exceptions')->where('status', 'open')->count();

        return ['title' => 'Offline payments and exceptions', 'kpis' => ['Offline payments' => count($rows), 'Open exceptions' => $open], 'columns' => ['When', 'Guest', 'Store', 'Order', 'Amount', 'Balance now'], 'rows' => $rows];
    }

    private function r_messages(Request $r, Carbon $from, Carbon $to): array
    {
        $rows = DB::table('outbound_messages')->whereBetween('created_at', [$from, $to])->groupBy('channel', 'kind', 'status')->orderBy('channel')->selectRaw('channel, kind, status, count(*) n')->get()->map(fn ($x) => [$x->channel, $x->kind, $x->status, $x->n])->all();
        $sent = (int) DB::table('outbound_messages')->whereBetween('created_at', [$from, $to])->where('status', 'sent')->count();
        $all = (int) DB::table('outbound_messages')->whereBetween('created_at', [$from, $to])->count();

        return ['title' => 'Messaging', 'kpis' => ['Messages' => $all, 'Sent' => $sent, 'Delivery rate' => $all ? round($sent * 100 / $all).'%' : '-'], 'columns' => ['Channel', 'Kind', 'Status', 'Messages'], 'rows' => $rows,
            'note' => '"Sent" means the provider accepted the message. Delivery receipts from the handset are not collected.'];
    }

    private function r_guests(Request $r, Carbon $from, Carbon $to): array
    {
        $new = DB::table('loyalty_accounts')->whereBetween('created_at', [$from, $to])->count();
        $act = DB::table('sales')->whereNotNull('sales.customer_id')->where('sales.status', 'closed')->whereBetween('sales.closed_at', [$from, $to]);
        $active = (clone $act)->distinct('sales.customer_id')->count('sales.customer_id');
        $orders = (clone $act)->count();
        $sum = (int) (clone $act)->sum('total_cents');
        $top = (clone $act)->join('customers', 'customers.id', '=', 'sales.customer_id')->groupBy('customers.display_name', 'customers.number')->orderByDesc(DB::raw('sum(sales.total_cents)'))->limit(25)
            ->selectRaw('customers.display_name, customers.number, count(*) n, sum(sales.total_cents) s')->get()->map(fn ($x) => [$x->display_name, $x->number, $x->n, $this->m($x->s), $this->m($x->n ? intdiv($x->s, $x->n) : 0)])->all();

        return ['title' => 'Guest activity', 'kpis' => ['New members' => $new, 'Active guests' => $active, 'Orders' => $orders, 'Average order' => $this->m($orders ? intdiv($sum, $orders) : 0)], 'columns' => ['Guest', 'Number', 'Orders', 'Spent', 'Average'], 'rows' => $top, 'note' => 'The 25 biggest spenders in the period.'];
    }

    private function r_statement(Request $r, Carbon $from, Carbon $to): array
    {
        $c = $r->filled('guest') ? Customer::where('number', trim((string) $r->query('guest')))->first() : null;
        if (! $c) {
            return ['title' => 'Guest statement', 'kpis' => [], 'columns' => ['When', 'Kind', 'Detail', 'Amount'], 'rows' => [], 'note' => 'Add ?guest=NUMBER to the address, or use the box above.'];
        }
        $rows = [];
        $acct = DB::table('loyalty_accounts')->where('customer_id', $c->id)->first();
        $acct && DB::table('loyalty_ledger')->where('loyalty_account_id', $acct->id)->whereBetween('created_at', [$from, $to])->get()->each(function ($l) use (&$rows) {
            $rows[] = [$l->created_at, 'Points '.$l->type, $l->reason, $l->points.' pts'];
        });
        foreach (DB::table('wallet_ledger as l')->join('wallet_accounts as a', 'a.id', '=', 'l.account_id')->join('wallet_programs as p', 'p.id', '=', 'a.program_id')->where('a.customer_id', $c->id)->whereBetween('l.created_at', [$from, $to])->get(['l.created_at', 'l.type', 'l.reason', 'l.amount_cents', 'p.name', 'l.order_ref']) as $l) {
            $rows[] = [$l->created_at, $l->name.' '.$l->type, trim(($l->reason ?? '').' '.($l->order_ref ? '#'.$l->order_ref : '')), $this->m($l->amount_cents)];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b[0], (string) $a[0]));

        return ['title' => 'Statement: '.$c->display_name, 'kpis' => ['Points' => $acct ? app(LoyaltyService::class)->balance($acct) : 0], 'columns' => ['When', 'Kind', 'Detail', 'Amount'], 'rows' => $rows];
    }
}
