<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Site;
use App\Models\LedgerStockReconciliation;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock records against the inventory accounts, as at a date, for each site. The stock records are the stock ledger (every movement with its cost);
 * the accounts are every inventory-class account in the general ledger. The difference is split into movements not yet posted, manual and other postings
 * to inventory accounts, and cost corrections; whatever is left is unexplained and must be looked into before the reconciliation is signed.
 * Money is in cents.
 */
class StockReconService
{
    public const GROUP = ['inventory_recon' => 'Inventory to ledger'];

    public const TYPES = [
        'stock_ledger_reconciliation' => ['Stock to ledger reconciliation', 'Stock records against the inventory accounts for each site, with the difference explained.', ['site', 'to'], 'accounting.view', 'inventory_recon'],
        'stock_recon_exceptions' => ['Stock to ledger exceptions', 'The stock movements not yet posted, the movements with no cost, and the manual postings to inventory accounts.', ['site', 'to'], 'accounting.view', 'inventory_recon'],
        'stock_recon_history' => ['Signed reconciliations', 'Every reconciliation that was signed off, with its difference and explanation.', ['site', 'from', 'to'], 'accounting.view', 'inventory_recon'],
    ];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public function tolerance(): int
    {
        $t = Setting::get('stock_recon_tolerance_cents');

        return $t === null || $t === '' ? 100 : max(0, (int) $t);
    }

    /** The stock ledger's value of a movement, in SQL: a revaluation carries its own value, others are quantity times cost. */
    private const VALUE = "case when stock_ledger.type = 'revaluation' then coalesce(stock_ledger.value_delta_cents, 0) else round(stock_ledger.qty * coalesce(stock_ledger.unit_cost_cents, 0)) end";

    private function end(string $asAt): string
    {
        return $asAt.' 23:59:59';
    }

    /** @return list<int|null> */
    private function scope(User $u, ?int $site): ?array
    {
        if ($site) {
            abort_unless($u->canSeeSite($site), 403, 'That site is not available to you.');

            return [$site];
        }

        return $u->siteIds();
    }

    /**
     * @return array{as_at: string, rows: list<array>, total: array, tolerance: int}
     */
    public function reconcile(User $u, string $asAt, ?int $site = null): array
    {
        if (! $u->allows('accounting.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $asAt = AccountingService::parseDate($asAt, 'to');
        $sites = $this->scope($u, $site);
        $names = Site::pluck('name', 'id');
        $inv = DB::table('gl_accounts')->where('class', 'inventory')->pluck('id')->all();

        $gl = [];                                                                 // site => [posted stock, corrections, other]
        foreach (DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')->whereIn('journal_lines.gl_account_id', $inv ?: [0])
            ->whereDate('journal_entries.entry_date', '<=', $asAt)->when($sites !== null, fn ($q) => $q->whereIn('journal_lines.site_id', $sites))
            ->groupBy('journal_lines.site_id', 'bucket')->selectRaw("coalesce(journal_lines.site_id, 0) as sid, case when journal_entries.source_type = 'stock_ledger' then 'stock' when journal_entries.source_type = 'cost_correction' then 'corr' else 'other' end as bucket, sum(journal_lines.debit_cents) - sum(journal_lines.credit_cents) as n")->get() as $r) {
            $gl[(int) $r->sid][$r->bucket] = (int) $r->n;
        }
        $rec = [];
        foreach (DB::table('stock_ledger')->whereRaw('stock_ledger.created_at <= ?', [$this->end($asAt)])->when($sites !== null, fn ($q) => $q->whereIn('stock_ledger.site_id', $sites))->groupBy('stock_ledger.site_id')->selectRaw('stock_ledger.site_id as sid, sum('.self::VALUE.') as v, sum(case when stock_ledger.unit_cost_cents is null and stock_ledger.qty != 0 and stock_ledger.type != \'revaluation\' then 1 else 0 end) as unvalued')->get() as $r) {
            $rec[(int) $r->sid] = ['v' => (int) $r->v, 'unvalued' => (int) $r->unvalued];
        }
        $unposted = [];
        foreach ($this->unpostedQuery($asAt, $sites)->groupBy('stock_ledger.site_id')->selectRaw('stock_ledger.site_id as sid, sum('.self::VALUE.') as v, count(*) as c')->get() as $r) {
            $unposted[(int) $r->sid] = ['v' => (int) $r->v, 'c' => (int) $r->c];
        }
        $bal = [];
        if ($asAt >= now()->toDateString()) {                                       // running balances only describe today
            foreach (DB::table('stock_balances')->join('storages', 'storages.id', '=', 'stock_balances.storage_id')->when($sites !== null, fn ($q) => $q->whereIn('storages.site_id', $sites))->get(['storages.site_id as sid', 'stock_balances.qty', 'stock_balances.avg_cost']) as $b) {
                $bal[(int) $b->sid] = ($bal[(int) $b->sid] ?? 0) + (int) round((float) $b->qty * (float) $b->avg_cost);
            }
        }
        $ids = array_unique(array_merge(array_keys($gl), array_keys($rec), array_keys($unposted)));
        sort($ids);
        $rows = [];
        $tol = $this->tolerance();
        foreach ($ids as $sid) {
            $g = $gl[$sid] ?? [];
            $glTotal = array_sum($g);
            $records = $rec[$sid]['v'] ?? 0;
            $unp = $unposted[$sid]['v'] ?? 0;
            $corr = $g['corr'] ?? 0;
            $other = $g['other'] ?? 0;
            $diff = $records - $glTotal;
            $unexplained = $diff - $unp + $corr + $other;
            $rows[] = ['site_id' => $sid ?: null, 'site' => $sid ? ($names[$sid] ?? 'Site '.$sid) : 'No site', 'ledger' => $glTotal, 'records' => $records, 'diff' => $diff, 'unposted' => $unp, 'unposted_count' => $unposted[$sid]['c'] ?? 0, 'corrections' => $corr, 'other' => $other,
                'unexplained' => $unexplained, 'unvalued' => $rec[$sid]['unvalued'] ?? 0, 'balance' => $bal[$sid] ?? null, 'agrees' => abs($unexplained) <= $tol];
        }
        $tot = ['ledger' => 0, 'records' => 0, 'diff' => 0, 'unposted' => 0, 'corrections' => 0, 'other' => 0, 'unexplained' => 0, 'unvalued' => 0];
        foreach ($rows as $r) {
            foreach ($tot as $k => $_) {
                $tot[$k] += $r[$k];
            }
        }
        $tot['agrees'] = abs($tot['unexplained']) <= $tol;

        return ['as_at' => $asAt, 'rows' => $rows, 'total' => $tot, 'tolerance' => $tol];
    }

    private function unpostedQuery(string $asAt, ?array $sites)
    {
        return DB::table('stock_ledger')->whereRaw('stock_ledger.created_at <= ?', [$this->end($asAt)])->when($sites !== null, fn ($q) => $q->whereIn('stock_ledger.site_id', $sites))
            ->whereRaw('('.self::VALUE.') != 0')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entries')->whereColumn('journal_entries.source_id', 'stock_ledger.id')->where('journal_entries.source_type', 'stock_ledger')->where('journal_entries.source_event', 'move')->where('journal_entries.status', 'posted'));
    }

    /** Sign off a reconciliation. A difference beyond the tolerance needs an explanation. Several sign-offs for one date are all kept. */
    public function signOff(User $by, string $asAt, ?int $site, ?string $explanation): LedgerStockReconciliation
    {
        if (! $by->allows('accounting.post')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $asAt = AccountingService::parseDate($asAt, 'to');
        if ($asAt > now()->toDateString()) {
            $this->fail('to', 'The date cannot be in the future.');
        }
        $res = $this->reconcile($by, $asAt, $site);
        if ($site === null && $by->siteIds() !== null) {
            throw new ApiError('Signing off every site needs access to all sites.', 'FORBIDDEN', 403);
        }
        $t = $res['total'];
        $why = trim((string) $explanation);
        if (! $t['agrees'] && $why === '') {
            $this->fail('explanation', 'The stock records and the inventory accounts do not agree. Say why, or post the missing movements first.');
        }
        $rec = LedgerStockReconciliation::create(['as_at' => $asAt, 'site_id' => $site, 'ledger_cents' => $t['ledger'], 'stock_cents' => $t['records'], 'difference_cents' => $t['diff'], 'explanation' => $why !== '' ? mb_substr($why, 0, 500) : null, 'signed_by' => $by->id]);
        Audit::record('stock_recon.sign', 'stock_reconciliation', $rec->id, null, ['as_at' => $asAt, 'difference' => $t['diff'], 'unexplained' => $t['unexplained']], $why ?: null, $site);

        return $rec;
    }

    /** Whether the month-end has a signed reconciliation for every site on or after its last day. */
    public function signedFor(string $asAt): bool
    {
        return LedgerStockReconciliation::whereNull('site_id')->whereDate('as_at', '>=', $asAt)->exists();
    }

    // ---------------------------------------------------------------- reports

    public function run(User $u, string $type, array $p): array
    {
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['to'] ?? '')) ? $p['to'] : now()->toDateString();
        $site = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;

        return match ($type) {
            'stock_ledger_reconciliation' => $this->table($u, $to, $site),
            'stock_recon_exceptions' => $this->exceptions($u, $to, $site),
            'stock_recon_history' => $this->history($u, $p, $site),
        };
    }

    private function table(User $u, string $to, ?int $site): array
    {
        $x = $this->reconcile($u, $to, $site);
        $rows = array_map(fn ($r) => ['site' => $r['site'], 'records' => $r['records'], 'ledger' => $r['ledger'], 'diff' => $r['diff'], 'unposted' => $r['unposted'], 'other' => $r['other'], 'corrections' => $r['corrections'], 'unexplained' => $r['unexplained'], 'balance' => $r['balance'], 'status' => $r['agrees'] ? 'Agrees' : 'Look into'], $x['rows']);
        $t = $x['total'];
        $rows[] = ['site' => 'All sites', 'records' => $t['records'], 'ledger' => $t['ledger'], 'diff' => $t['diff'], 'unposted' => $t['unposted'], 'other' => $t['other'], 'corrections' => $t['corrections'], 'unexplained' => $t['unexplained'], 'balance' => null, 'status' => $t['agrees'] ? 'Agrees' : 'Look into'];

        return ['columns' => ['site' => ['Site', 'text'], 'records' => ['Stock records', 'money'], 'ledger' => ['Inventory accounts', 'money'], 'diff' => ['Difference', 'money'], 'unposted' => ['Movements not posted', 'money'], 'other' => ['Manual and other postings', 'money'], 'corrections' => ['Cost corrections', 'money'], 'unexplained' => ['Unexplained', 'money'], 'balance' => ['Quantity x average cost (today)', 'money'], 'status' => ['Status', 'text']], 'rows' => $rows,
            'note' => 'Stock records are every stock movement with its cost up to '.$to.'. The difference to the accounts is explained by movements not yet posted, manual or other postings to inventory accounts, and cost corrections. A difference within '.number_format($x['tolerance'] / 100, 2).' counts as agreeing (rounding).'];
    }

    private function exceptions(User $u, string $to, ?int $site): array
    {
        if (! $u->allows('accounting.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $sites = $this->scope($u, $site);
        $rows = [];
        foreach ($this->unpostedQuery($to, $sites)->join('stock_items', 'stock_items.id', '=', 'stock_ledger.stock_item_id')->leftJoin('sites', 'sites.id', '=', 'stock_ledger.site_id')->orderBy('stock_ledger.id')->limit(500)->selectRaw('stock_ledger.id, stock_ledger.created_at, sites.name as site, stock_items.name as item, stock_ledger.type, ('.self::VALUE.') as v')->get() as $r) {
            $rows[] = ['kind' => 'Not posted', 'date' => substr((string) $r->created_at, 0, 10), 'site' => $r->site ?? '', 'what' => $r->item.' ('.$r->type.' #'.$r->id.')', 'amount' => (int) $r->v];
        }
        foreach (DB::table('stock_ledger')->join('stock_items', 'stock_items.id', '=', 'stock_ledger.stock_item_id')->leftJoin('sites', 'sites.id', '=', 'stock_ledger.site_id')->whereNull('stock_ledger.unit_cost_cents')->where('stock_ledger.qty', '!=', 0)->where('stock_ledger.type', '!=', 'revaluation')->whereRaw('stock_ledger.created_at <= ?', [$this->end($to)])
            ->when($sites !== null, fn ($q) => $q->whereIn('stock_ledger.site_id', $sites))->orderBy('stock_ledger.id')->limit(500)->get(['stock_ledger.id', 'stock_ledger.created_at', 'sites.name as site', 'stock_items.name as item', 'stock_ledger.type', 'stock_ledger.qty']) as $r) {
            $rows[] = ['kind' => 'No cost', 'date' => substr((string) $r->created_at, 0, 10), 'site' => $r->site ?? '', 'what' => $r->item.' ('.$r->type.' #'.$r->id.', qty '.rtrim(rtrim((string) $r->qty, '0'), '.').')', 'amount' => 0];
        }
        $inv = DB::table('gl_accounts')->where('class', 'inventory')->pluck('id')->all();
        foreach (DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->leftJoin('sites', 'sites.id', '=', 'journal_lines.site_id')->where('journal_entries.status', 'posted')->whereIn('journal_lines.gl_account_id', $inv ?: [0])
            ->where(fn ($q) => $q->whereNull('journal_entries.source_type')->orWhereNotIn('journal_entries.source_type', ['stock_ledger', 'cost_correction']))->whereDate('journal_entries.entry_date', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('journal_lines.site_id', $sites))
            ->orderBy('journal_entries.entry_date')->limit(500)->get(['journal_entries.entry_date', 'journal_entries.number', 'journal_entries.description', 'sites.name as site', 'journal_lines.debit_cents', 'journal_lines.credit_cents']) as $r) {
            $rows[] = ['kind' => 'Other posting', 'date' => substr((string) $r->entry_date, 0, 10), 'site' => $r->site ?? '', 'what' => trim(($r->number ?? '').' '.$r->description), 'amount' => (int) $r->debit_cents - (int) $r->credit_cents];
        }

        return ['columns' => ['kind' => ['What', 'text'], 'date' => ['Date', 'date'], 'site' => ['Site', 'text'], 'what' => ['Detail', 'text'], 'amount' => ['Value (debit positive)', 'money']], 'rows' => $rows, 'note' => 'Movements not posted are picked up by "Post to ledger". Movements with no cost cannot be valued: give the item a cost and revalue.'];
    }

    private function history(User $u, array $p, ?int $site): array
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['from'] ?? '')) ? $p['from'] : now()->subYear()->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['to'] ?? '')) ? $p['to'] : now()->toDateString();
        $sites = $this->scope($u, $site);
        $names = Site::pluck('name', 'id');
        $by = User::pluck('name', 'id');
        $rows = [];
        foreach (LedgerStockReconciliation::whereDate('as_at', '>=', $from)->whereDate('as_at', '<=', $to)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->orderByDesc('as_at')->orderByDesc('id')->limit(500)->get() as $r) {
            $rows[] = ['as_at' => $r->as_at->toDateString(), 'site' => $r->site_id ? ($names[$r->site_id] ?? '') : 'All sites', 'records' => (int) $r->stock_cents, 'ledger' => (int) $r->ledger_cents, 'diff' => (int) $r->difference_cents, 'by' => $by[$r->signed_by] ?? '', 'why' => $r->explanation ?? ''];
        }

        return ['columns' => ['as_at' => ['As at', 'date'], 'site' => ['Site', 'text'], 'records' => ['Stock records', 'money'], 'ledger' => ['Inventory accounts', 'money'], 'diff' => ['Difference', 'money'], 'by' => ['Signed by', 'text'], 'why' => ['Explanation', 'text']], 'rows' => $rows, 'note' => ''];
    }
}
