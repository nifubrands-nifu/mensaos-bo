<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\CfItem;
use App\Models\GlAccount;
use App\Models\GlPeriod;
use App\Models\JournalEntry;
use App\Models\Site;
use App\Services\AccountingService;
use App\Services\ChartService;
use App\Services\DimensionService;
use App\Services\LedgerReportService;
use App\Services\PostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The general ledger: journal, chart of accounts, cash-flow items, periods and the statements. */
class AccountingController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly AccountingService $gl, private readonly ChartService $chart, private readonly PostingService $posting, private readonly LedgerReportService $reports) {}

    /** Entries the user may see: every line on a site they can see (head-office lines belong to all-site users). */
    private function visible(Request $r)
    {
        $mine = $r->user()->siteIds();

        return JournalEntry::query()->when($mine !== null, fn ($q) => $q->whereExists(fn ($s) => $s->select(\DB::raw(1))->from('journal_lines')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id'))
            ->whereNotExists(fn ($s) => $s->select(\DB::raw(1))->from('journal_lines')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')->where(fn ($w) => $w->whereNull('journal_lines.site_id')->orWhereNotIn('journal_lines.site_id', $mine))));
    }

    public function index(Request $r)
    {
        $q = $this->visible($r);
        if (in_array($r->input('status'), ['draft', 'posted', 'pending', 'approved', 'rejected'], true)) {
            $q->where('status', $r->input('status'));
        }
        if ($r->input('source') === 'manual') {
            $q->whereNull('source_type');
        } elseif ($r->filled('source')) {
            $q->where('source_type', (string) $r->input('source'));
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if ($r->filled($k) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input($k))) {
                $q->where('entry_date', $op, $r->input($k));
            }
        }
        if ($r->filled('q')) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $r->input('q')).'%';
            $q->where(fn ($w) => $w->where('description', 'like', $like)->orWhere('number', 'like', $like));
        }
        $totals = \DB::table('journal_lines')->whereIn('journal_entry_id', (clone $q)->select('id'))->selectRaw('coalesce(sum(debit_cents),0) as d')->value('d');

        return view('accounting.index', ['entries' => $q->orderByDesc('entry_date')->orderByDesc('id')->paginate(40)->withQueryString(), 'total' => (int) $totals, 'backlog' => $this->posting->backlog(),
            'pending' => $this->visible($r)->where('status', 'pending')->count(), 'sources' => ['manual' => 'Manual', 'stock_ledger' => 'Stock', 'cost_correction' => 'Cost corrections', 'supplier_invoice' => 'Supplier invoices', 'account_entry' => 'Cash and bank', 'payroll_run' => 'Payroll', 'sales_day' => 'Sales']]);
    }

    public function sync(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = $this->posting->sync($r->user(), $r->input('to') ?: null, $r->input('sales_from') ?: null);
            $msg = "Posted {$res['posted']} entries.".($res['deferred'] ? " {$res['deferred']} were dated in a closed month and went into this month." : '').($res['unvalued'] ? " {$res['unvalued']} stock movements have no cost and were skipped." : '').($res['remaining'] ? " {$res['remaining']} more to go: run it again." : '');
            $back = redirect()->route('accounting.index')->with('ok', $msg);

            return $res['errors'] ? $back->withErrors(['form' => implode(' ', $res['errors'])]) : $back;
        });
    }

    private function formData(Request $r, ?JournalEntry $entry = null, string $mode = 'new'): array
    {
        $dims = [];
        foreach (['company' => 'company', 'outlet' => 'outlet', 'department' => 'department', 'cost_centre' => 'cost_centre', 'revenue_centre' => 'revenue_centre', 'project' => 'project', 'segment' => 'segment', 'channel' => 'channel'] as $field => $kind) {
            $dims[$field] = [\App\Models\JournalLine::DIMENSIONS[$field.'_id'], DimensionService::names($kind)];
        }

        return ['accounts' => GlAccount::where('is_active', true)->orderBy('code')->get(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'dims' => $dims, 'entry' => $entry, 'mode' => $mode];
    }

    public function create(Request $r)
    {
        return view('accounting.journal_new', $this->formData($r));
    }

    /** Edit a draft, or prepare the replacement of a posted journal. */
    public function edit(Request $r, JournalEntry $entry)
    {
        $this->gl->visible($r->user(), $entry);
        $entry->load('lines');
        abort_unless($entry->status === 'draft' || ($entry->status === 'posted' && ! $entry->reverses_id && ! JournalEntry::where('reverses_id', $entry->id)->exists()), 404);

        return view('accounting.journal_new', $this->formData($r, $entry, $entry->status === 'draft' ? 'draft' : 'replace'));
    }

    public function update(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $this->gl->updateDraft($r->user(), $entry, $r->input('date'), (string) $r->input('description', ''), $r->input('reason'), array_values((array) $r->input('lines', [])));
            if ($r->input('then') === 'submit') {
                $e = $this->gl->submit($r->user(), $entry->fresh());

                return redirect()->route('accounting.show', $e)->with('ok', $e->status === 'posted' ? 'Journal posted.' : 'Submitted. It counts once someone else approves it.');
            }

            return redirect()->route('accounting.show', $entry)->with('ok', 'Draft saved.');
        });
    }

    public function submit(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $e = $this->gl->submit($r->user(), $entry);

            return back()->with('ok', $e->status === 'posted' ? 'Journal posted.' : 'Submitted for approval.');
        });
    }

    public function discard(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $this->gl->discard($r->user(), $entry);

            return redirect()->route('accounting.index')->with('ok', 'Draft discarded.');
        });
    }

    public function postApproved(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $this->gl->postApproved($r->user(), $entry);

            return back()->with('ok', 'Posted.');
        });
    }

    public function replace(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $res = $this->gl->replace($r->user(), $entry, $r->input('date'), (string) $r->input('description', ''), $r->input('reason'), array_values((array) $r->input('lines', [])));

            return redirect()->route('accounting.show', $res['replacement'])->with('ok', 'Reversed '.$entry->number.' and entered the replacement.');
        });
    }

    public function dimensions(Request $r)
    {
        return view('accounting.dimensions', ['rows' => \App\Models\Dimension::orderBy('kind')->orderBy('code')->get(), 'kinds' => DimensionService::KINDS, 'sites' => Site::orderBy('name')->get(), 'edit' => $r->filled('edit') ? \App\Models\Dimension::find((int) $r->input('edit')) : null,
            'departments' => \App\Models\Department::orderBy('name')->get()]);
    }

    public function saveDimension(Request $r, DimensionService $dim)
    {
        return $this->guard(function () use ($r, $dim) {
            $d = $dim->save($r->user(), $r->filled('id') ? \App\Models\Dimension::findOrFail((int) $r->input('id')) : null, $r->only(['kind', 'code', 'name', 'site_id']) + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('accounting.dimensions')->with('ok', 'Saved '.$d->code.'.');
        });
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $e = $this->gl->manual($r->user(), $r->input('date'), (string) $r->input('description', ''), $r->input('reason'), array_values((array) $r->input('lines', [])), $r->input('then') === 'draft');

            return redirect()->route('accounting.show', $e)->with('ok', match ($e->status) { 'draft' => 'Draft saved. It does not count until you submit it.', 'pending' => 'Journal submitted. It counts once someone else approves it.', default => 'Journal posted.' });
        });
    }

    public function show(Request $r, JournalEntry $entry)
    {
        $this->gl->visible($r->user(), $entry);
        $entry->load('lines');

        return view('accounting.journal_show', ['dimNames' => ['d' => \App\Models\Department::pluck('name', 'id')->all(), 'x' => \App\Models\Dimension::pluck('name', 'id')->all()], 'e' => $entry, 'accounts' => GlAccount::whereIn('id', $entry->lines->pluck('gl_account_id'))->get()->keyBy('id'), 'sites' => Site::pluck('name', 'id'),
            'reversal' => JournalEntry::where('reverses_id', $entry->id)->first(), 'original' => $entry->reverses_id ? JournalEntry::find($entry->reverses_id) : null,
            'users' => \App\Models\User::whereIn('id', array_filter([$entry->prepared_by, $entry->decided_by]))->pluck('name', 'id')]);
    }

    public function decide(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $this->gl->decide($r->user(), $entry, (string) $r->input('action'), $r->input('reason'));

            return back()->with('ok', 'Done.');
        });
    }

    public function reverse(Request $r, JournalEntry $entry)
    {
        return $this->guard(function () use ($r, $entry) {
            $rev = $this->gl->reverse($r->user(), $entry, (string) $r->input('reason', ''));

            return redirect()->route('accounting.show', $rev)->with('ok', 'Reversed.');
        });
    }

    public function chart(Request $r)
    {
        $accounts = GlAccount::orderBy('code')->get();
        $bal = [];
        foreach ($accounts as $a) {
            $bal[$a->id] = $this->chart->balanceCents($a);
        }

        return view('accounting.chart', ['accounts' => $accounts, 'bal' => $bal, 'cf' => CfItem::orderBy('code')->get(), 'edit' => $r->filled('edit') ? GlAccount::find((int) $r->input('edit')) : null, 'types' => ChartService::TYPES, 'classes' => ChartService::CLASSES]);
    }

    public function saveAccount(Request $r)
    {
        return $this->guard(function () use ($r) {
            $a = $this->chart->save($r->user(), $r->filled('id') ? GlAccount::findOrFail((int) $r->input('id')) : null, $r->only(['code', 'name', 'type', 'class', 'cf_item_id']) + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('accounting.chart')->with('ok', 'Saved '.$a->code.'.');
        });
    }

    public function cf(Request $r)
    {
        return view('accounting.cf', ['items' => CfItem::orderBy('code')->get(), 'edit' => $r->filled('edit') ? CfItem::find((int) $r->input('edit')) : null, 'sections' => ChartService::SECTIONS,
            'used' => GlAccount::whereNotNull('cf_item_id')->selectRaw('cf_item_id, count(*) n')->groupBy('cf_item_id')->pluck('n', 'cf_item_id')]);
    }

    public function saveCf(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->chart->saveCf($r->user(), $r->filled('id') ? CfItem::findOrFail((int) $r->input('id')) : null, $r->only(['code', 'name', 'section']) + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('accounting.cf')->with('ok', 'Saved.');
        });
    }

    public function periods()
    {
        $closed = GlPeriod::orderByDesc('period')->get()->keyBy('period');
        $months = collect(range(1, 18))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m'));

        return view('accounting.periods', ['months' => $months, 'closed' => $closed, 'latest' => GlPeriod::where('status', 'closed')->max('period')]);
    }

    public function closePeriod(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->gl->close($r->user(), (string) $r->input('period'), $r->input('reason'));

            return back()->with('ok', 'Closed '.$r->input('period').'.');
        });
    }

    public function reopenPeriod(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->gl->reopen($r->user(), (string) $r->input('period'), (string) $r->input('reason', ''));

            return back()->with('ok', 'Reopened '.$r->input('period').'.');
        });
    }

    public function report(Request $r, string $type)
    {
        abort_unless(isset(LedgerReportService::TYPES[$type]), 404);
        $u = $r->user();
        $site = $r->filled('site') ? (int) $r->input('site') : null;
        $from = $r->input('from', now()->startOfMonth()->toDateString());
        $to = $r->input('to', now()->toDateString());
        try {
            $res = match ($type) {
                'trial_balance' => $this->reports->trialBalance($u, $to, $site),
                'ledger' => $r->filled('account') ? $this->reports->ledger($u, (int) $r->input('account'), $from, $to, $site) : null,
                'profit_loss' => $this->reports->profitLoss($u, $from, $to, $site),
                'balance_sheet' => $this->reports->balanceSheet($u, $to, $site),
                'cash_flow' => $this->reports->cashFlow($u, $from, $to, $site),
                'checks' => $this->reports->checks($u),
            };
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        }
        if ($res && $r->boolean('csv')) {
            return response($this->reports->csv($res['table']), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.Str::slug(LedgerReportService::TYPES[$type][0]).'.csv"']);
        }

        return view('accounting.report', ['type' => $type, 'meta' => LedgerReportService::TYPES[$type], 'res' => $res, 'from' => $from, 'to' => $to, 'site' => $site, 'account' => $r->input('account'),
            'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'accounts' => GlAccount::orderBy('code')->get()]);
    }
}
