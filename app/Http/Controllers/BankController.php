<?php

namespace App\Http\Controllers;

use App\Models\AccountEntry;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\FinancialAccount;
use App\Services\BankReconciliationService;
use App\Services\FinanceService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Bank statements and their reconciliation against a bank account's entries. */
class BankController extends Controller
{
    public function __construct(private readonly BankReconciliationService $svc, private readonly FinanceService $finance) {}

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

    public function index(Request $r)
    {
        $u = $r->user();
        $accounts = FinancialAccount::where('kind', 'bank')->orderBy('name')->get()->filter(fn ($a) => $this->finance->canSee($u, $a))->values();

        return view('bank.index', ['accounts' => $accounts, 'sum' => $accounts->mapWithKeys(fn ($a) => [$a->id => $this->svc->summary($a)])]);
    }

    public function show(Request $r, FinancialAccount $account)
    {
        $u = $r->user();
        $this->svc->account($u, $account->id);
        $status = $r->input('status', 'unmatched');
        $lines = BankStatementLine::where('financial_account_id', $account->id)->when($status !== 'all', fn ($q) => $q->where('status', $status))->orderByDesc('posted_on')->orderByDesc('id')->limit(300)->get();
        $unlisted = $this->svc->unlisted($account)->orderByDesc('id')->limit(200)->get();
        $entries = AccountEntry::whereIn('id', $lines->pluck('account_entry_id')->filter())->get()->keyBy('id');

        return view('bank.show', ['a' => $account, 'lines' => $lines, 'unlisted' => $unlisted, 'entries' => $entries, 'sum' => $this->svc->summary($account), 'status' => $status, 'u' => $u,
            'statements' => BankStatement::where('financial_account_id', $account->id)->orderByDesc('id')->limit(10)->get(), 'result' => session('import_result')]);
    }

    public function import(Request $r, FinancialAccount $account)
    {
        return $this->guard(function () use ($r, $account) {
            $text = (string) $r->input('statement', '');
            $name = null;
            if ($r->hasFile('file') && $r->file('file')->isValid()) {
                abort_if($r->file('file')->getSize() > 2_000_000, 413, 'That file is too large.');
                $text = (string) file_get_contents($r->file('file')->getRealPath());
                $name = $r->file('file')->getClientOriginalName();
            }
            $apply = $r->input('do') === 'import';
            $res = $this->svc->import($r->user(), $account->id, $text, $name, $apply);
            if ($apply) {
                return redirect()->route('bank.show', $account)->with('ok', "Imported {$res['new']} line(s): {$res['matched']} matched.".($res['duplicates'] ? " {$res['duplicates']} already imported." : ''));
            }

            return redirect()->route('bank.show', $account)->withInput(['statement' => $text])->with('import_result', $res);
        });
    }

    public function match(Request $r, FinancialAccount $account)
    {
        return $this->guard(fn () => back()->with('ok', $this->svc->matchAll($r->user(), $account->id).' line(s) matched.'));
    }

    public function link(Request $r, BankStatementLine $line)
    {
        return $this->guard(function () use ($r, $line) {
            $this->svc->link($r->user(), $line->id, (int) $r->input('entry'));

            return back()->with('ok', 'Matched.');
        });
    }

    public function post(Request $r, BankStatementLine $line)
    {
        return $this->guard(function () use ($r, $line) {
            $this->svc->post($r->user(), $line->id, (string) $r->input('reason'));

            return back()->with('ok', 'Posted to the account and matched.');
        });
    }

    public function ignore(Request $r, BankStatementLine $line)
    {
        return $this->guard(function () use ($r, $line) {
            $this->svc->ignore($r->user(), $line->id, (string) $r->input('reason'));

            return back()->with('ok', 'Line ignored.');
        });
    }

    public function reopen(Request $r, BankStatementLine $line)
    {
        return $this->guard(function () use ($r, $line) {
            $this->svc->reopen($r->user(), $line->id, (string) $r->input('reason'));

            return back()->with('ok', 'Line reopened.');
        });
    }
}
