<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\FinancialAccount;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matches a bank's statement lines to the entries on a bank account in the books.
 *
 * A line matches an entry of the same signed amount posted within a few days of the statement date; when a reference is on both it must agree.
 * Exactly one candidate is a match, none or several is left for a person. A line the books never recorded (a bank fee, interest, a deposit nobody
 * logged) can be posted as a new entry from the line itself. Nothing is ever edited: an unmatched line is resolved by linking, posting or ignoring
 * it with a reason, and a wrong match is undone with a reason. Re-importing a statement is safe, and an entry answers only one line.
 */
class BankReconciliationService
{
    public const MAX_ROWS = 2000;
    public const WINDOW_DAYS = 5;

    public function __construct(private readonly FinanceService $finance) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** A bank account the user may see. */
    public function account(User $u, int $id): FinancialAccount
    {
        $a = FinancialAccount::find($id);
        if (! $a || ! $this->finance->canSee($u, $a)) {
            throw new ApiError('That account is not available to you.', 'FORBIDDEN', 403);
        }
        if ($a->kind !== 'bank') {
            throw new ApiError('Only bank accounts have statements.', 'BAD_STATE', 409);
        }

        return $a;
    }

    private function cents(string $v): ?int
    {
        $v = str_replace([',', ' '], '', trim($v));

        return is_numeric($v) && abs((float) $v) <= 1000000000 ? (int) round((float) $v * 100) : null;
    }

    /**
     * CSV with a header row. Columns in any order: date, description, reference, and either amount (money in positive) or credit and debit, plus an
     * optional balance.
     *
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}
     */
    public function parse(string $text): array
    {
        $lines = array_values(array_filter(preg_split('/\R/', trim($text)), fn ($l) => trim($l) !== ''));
        if (count($lines) < 2) {
            $this->fail('statement', 'Paste the statement with its header row and at least one line.');
        }
        if (count($lines) - 1 > self::MAX_ROWS) {
            $this->fail('statement', 'Import at most '.self::MAX_ROWS.' lines at a time.');
        }
        $alias = ['date' => 'date', 'posted_on' => 'date', 'value_date' => 'date', 'description' => 'description', 'details' => 'description', 'narrative' => 'description', 'reference' => 'reference', 'ref' => 'reference',
            'amount' => 'amount', 'credit' => 'credit', 'money_in' => 'credit', 'debit' => 'debit', 'money_out' => 'debit', 'balance' => 'balance'];
        $head = array_map(fn ($h) => $alias[strtolower(trim($h))] ?? null, str_getcsv(array_shift($lines)));
        if (! in_array('date', $head, true) || (! in_array('amount', $head, true) && ! (in_array('credit', $head, true) && in_array('debit', $head, true)))) {
            $this->fail('statement', 'The header row needs date and amount (or credit and debit).');
        }
        $rows = [];
        $errors = [];
        $count = [];
        foreach ($lines as $i => $line) {
            $n = $i + 2;
            $c = str_getcsv($line);
            $r = [];
            foreach ($head as $k => $name) {
                if ($name) {
                    $r[$name] = trim((string) ($c[$k] ?? ''));
                }
            }
            $err = function (string $m) use (&$errors, $n): void {
                $errors[] = ['line' => $n, 'message' => $m];
            };
            $d = $r['date'] ?? '';
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || ! checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
                $err('The date must look like 2026-12-31.');
                continue;
            }
            if (array_key_exists('amount', $r)) {
                $amt = $this->cents($r['amount']);
            } else {
                $in = ($r['credit'] ?? '') === '' ? 0 : $this->cents($r['credit']);
                $out = ($r['debit'] ?? '') === '' ? 0 : $this->cents($r['debit']);
                $amt = ($in === null || $out === null || $in < 0 || $out < 0 || ($in > 0 && $out > 0)) ? null : $in - $out;
            }
            if ($amt === null || $amt === 0) {
                $err('The amount must be a number other than zero (one of credit or debit when both columns are used).');
                continue;
            }
            $bal = null;
            if (($r['balance'] ?? '') !== '') {
                $bal = $this->cents($r['balance']);
                if ($bal === null) {
                    $err('The balance must be a number.');
                    continue;
                }
            }
            $desc = ($r['description'] ?? '') !== '' ? mb_substr($r['description'], 0, 255) : null;
            $ref = ($r['reference'] ?? '') !== '' ? mb_substr($r['reference'], 0, 80) : null;
            $base = sha1("$d|".mb_strtolower((string) $ref)."|$amt|".mb_strtolower((string) $desc));
            $count[$base] = ($count[$base] ?? 0) + 1;      // two identical lines in one file are both real
            $rows[] = ['line' => $n, 'line_key' => $base.'#'.$count[$base], 'posted_on' => $d, 'description' => $desc, 'reference' => $ref, 'amount_cents' => $amt, 'balance_cents' => $bal];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /** @return array{new: int, duplicates: int, errors: list<array>, preview: list<array>, statement: ?int, matched: int} */
    public function import(User $by, int $accountId, string $text, ?string $fileName, bool $apply): array
    {
        $this->need($by, 'finance.manage');
        $a = $this->account($by, $accountId);
        $p = $this->parse($text);
        $keys = array_column($p['rows'], 'line_key');
        $have = $keys ? BankStatementLine::where('financial_account_id', $a->id)->whereIn('line_key', $keys)->pluck('line_key')->all() : [];
        $new = array_values(array_filter($p['rows'], fn ($r) => ! in_array($r['line_key'], $have, true)));
        $res = ['new' => count($new), 'duplicates' => count($p['rows']) - count($new), 'errors' => $p['errors'], 'preview' => array_slice($new, 0, 50), 'statement' => null, 'matched' => 0];
        if (! $apply) {
            return $res;
        }
        if ($p['errors']) {
            $this->fail('statement', 'Fix the lines with errors first, or remove them; nothing was imported.');
        }
        if (! $new) {
            $this->fail('statement', 'Every line in that statement is already imported.');
        }

        return DB::transaction(function () use ($by, $a, $new, $fileName, $res) {
            $s = BankStatement::create(['financial_account_id' => $a->id, 'file_name' => $fileName ? mb_substr($fileName, 0, 190) : null, 'rows_imported' => count($new), 'imported_by' => $by->id]);
            foreach ($new as $r) {
                BankStatementLine::create(['bank_statement_id' => $s->id, 'financial_account_id' => $a->id] + collect($r)->only(['line_key', 'posted_on', 'description', 'reference', 'amount_cents', 'balance_cents'])->all());
            }
            Audit::record('bank.import', 'bank_statement', $s->id, null, ['account' => $a->id, 'lines' => count($new)], null, $a->site_id);
            $res['statement'] = $s->id;
            $res['matched'] = $this->matchAccount($a, $by);

            return $res;
        });
    }

    /** Entries in the books not yet answering a statement line (an entry and its reversal cancel out and are left out). */
    public function unlisted(FinancialAccount $a)
    {
        return AccountEntry::where('financial_account_id', $a->id)->where('type', '!=', 'opening')
            ->whereNotIn('id', BankStatementLine::where('financial_account_id', $a->id)->whereNotNull('account_entry_id')->select('account_entry_id'))
            ->whereNull('reverses_id')
            ->whereNotIn('id', AccountEntry::where('financial_account_id', $a->id)->whereNotNull('reverses_id')->select('reverses_id'));
    }

    private function candidates(FinancialAccount $a, BankStatementLine $l)
    {
        $from = Carbon::parse($l->posted_on)->subDays(self::WINDOW_DAYS)->startOfDay();
        $to = Carbon::parse($l->posted_on)->addDays(self::WINDOW_DAYS)->endOfDay();
        $c = $this->unlisted($a)->where('amount_cents', $l->amount_cents)->whereBetween('created_at', [$from, $to])->orderBy('id')->get();
        if ($l->reference !== null && $c->count() > 1) {
            $same = $c->filter(fn ($e) => $e->reference !== null && strcasecmp($e->reference, $l->reference) === 0);
            if ($same->count() === 1) {
                return $same;
            }
        }
        if ($l->reference !== null && $c->count() === 1 && $c->first()->reference !== null && strcasecmp($c->first()->reference, $l->reference) !== 0) {
            return collect();   // both carry a reference and they differ: a person decides
        }

        return $c;
    }

    /** Match every open line of an account that has exactly one candidate entry. Returns how many were matched. */
    public function matchAccount(FinancialAccount $a, User $by): int
    {
        $n = 0;
        foreach (BankStatementLine::where('financial_account_id', $a->id)->where('status', 'unmatched')->orderBy('posted_on')->orderBy('id')->get() as $l) {
            $c = $this->candidates($a, $l);
            if ($c->count() === 1) {
                $l->update(['status' => 'matched', 'account_entry_id' => $c->first()->id, 'resolved_by' => $by->id, 'resolved_at' => now(), 'note' => 'Matched automatically']);
                $n++;
            }
        }
        if ($n) {
            Audit::record('bank.match', 'financial_account', $a->id, null, ['matched' => $n], null, $a->site_id);
        }

        return $n;
    }

    public function matchAll(User $by, int $accountId): int
    {
        $this->need($by, 'finance.manage');
        $a = $this->account($by, $accountId);

        return DB::transaction(fn () => $this->matchAccount($a, $by));
    }

    private function lockLine(User $by, int $lineId): array
    {
        $l = BankStatementLine::lockForUpdate()->findOrFail($lineId);

        return [$l, $this->account($by, $l->financial_account_id)];
    }

    /** A person pairs a line with an entry: same account, same amount, not already used. */
    public function link(User $by, int $lineId, int $entryId): BankStatementLine
    {
        $this->need($by, 'finance.manage');

        return DB::transaction(function () use ($by, $lineId, $entryId) {
            [$l, $a] = $this->lockLine($by, $lineId);
            if ($l->status !== 'unmatched') {
                throw new ApiError('That line is already resolved.', 'BAD_STATE', 409);
            }
            $e = AccountEntry::lockForUpdate()->find($entryId);
            if (! $e || $e->financial_account_id !== $a->id) {
                throw new ApiError('Choose an entry from the same account.', 'BAD_STATE', 409);
            }
            if ((int) $e->amount_cents !== (int) $l->amount_cents) {
                throw new ApiError('The entry and the statement line have different amounts.', 'AMOUNT_DIFFERS', 422);
            }
            if (BankStatementLine::where('account_entry_id', $e->id)->exists()) {
                throw new ApiError('That entry already answers another statement line.', 'ALREADY_MATCHED', 409);
            }
            $l->update(['status' => 'matched', 'account_entry_id' => $e->id, 'resolved_by' => $by->id, 'resolved_at' => now(), 'note' => 'Matched by hand']);
            Audit::record('bank.link', 'bank_statement_line', $l->id, null, ['entry' => $e->id], null, $a->site_id);

            return $l;
        });
    }

    /** Post the line as a new entry in the books (bank fee, interest, an unlogged deposit) and pair them. */
    public function post(User $by, int $lineId, string $reason): BankStatementLine
    {
        $this->need($by, 'finance.manage');
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Say what this line is (for example "bank charges").');
        }

        return DB::transaction(function () use ($by, $lineId, $reason) {
            [$l, $a] = $this->lockLine($by, $lineId);
            if ($l->status !== 'unmatched') {
                throw new ApiError('That line is already resolved.', 'BAD_STATE', 409);
            }
            $acct = $this->finance->lockAccountFor($by, $a->id);
            $cents = (int) $l->amount_cents;
            $e = $this->finance->postEntry($acct, $cents, $cents > 0 ? 'deposit' : 'withdrawal', $by, ['ref_type' => 'bank_line', 'ref_id' => $l->id, 'reference' => $l->reference, 'reason' => mb_substr($reason, 0, 255)]);
            $l->update(['status' => 'created', 'account_entry_id' => $e->id, 'note' => mb_substr($reason, 0, 255), 'resolved_by' => $by->id, 'resolved_at' => now()]);
            Audit::record('bank.post', 'bank_statement_line', $l->id, null, ['entry' => $e->id, 'amount_cents' => $cents], $reason, $a->site_id);

            return $l;
        });
    }

    /** Set a line aside as not belonging in the books. Needs approval rights and a reason. */
    public function ignore(User $by, int $lineId, string $reason): BankStatementLine
    {
        $this->need($by, 'finance.approve');
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Give a reason for ignoring this line.');
        }

        return DB::transaction(function () use ($by, $lineId, $reason) {
            [$l, $a] = $this->lockLine($by, $lineId);
            if ($l->status !== 'unmatched') {
                throw new ApiError('That line is already resolved.', 'BAD_STATE', 409);
            }
            $l->update(['status' => 'ignored', 'note' => mb_substr($reason, 0, 255), 'resolved_by' => $by->id, 'resolved_at' => now()]);
            Audit::record('bank.ignore', 'bank_statement_line', $l->id, ['status' => 'unmatched'], ['status' => 'ignored'], $reason, $a->site_id);

            return $l;
        });
    }

    /** Undo a match or an ignore, with a reason. A line that created an entry is undone by reversing that entry in the account instead. */
    public function reopen(User $by, int $lineId, string $reason): BankStatementLine
    {
        $this->need($by, 'finance.approve');
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Give a reason for undoing this.');
        }

        return DB::transaction(function () use ($by, $lineId, $reason) {
            [$l, $a] = $this->lockLine($by, $lineId);
            if (! in_array($l->status, ['matched', 'ignored'], true)) {
                throw new ApiError($l->status === 'created' ? 'This line created an entry; reverse that entry in the account instead.' : 'That line is not resolved.', 'BAD_STATE', 409);
            }
            $before = ['status' => $l->status, 'entry' => $l->account_entry_id];
            $l->update(['status' => 'unmatched', 'account_entry_id' => null, 'note' => null, 'resolved_by' => null, 'resolved_at' => null]);
            Audit::record('bank.reopen', 'bank_statement_line', $l->id, $before, ['status' => 'unmatched'], $reason, $a->site_id);

            return $l;
        });
    }

    /** @return array<string, int|null> */
    public function summary(FinancialAccount $a): array
    {
        $lines = BankStatementLine::where('financial_account_id', $a->id);
        $by = (clone $lines)->selectRaw('status, count(*) c, sum(amount_cents) s')->groupBy('status')->get()->keyBy('status');
        $n = fn ($s) => (int) ($by[$s]->c ?? 0);
        $sum = fn ($s) => (int) ($by[$s]->s ?? 0);
        $last = (clone $lines)->whereNotNull('balance_cents')->orderByDesc('posted_on')->orderByDesc('id')->first();
        $unlisted = (int) $this->unlisted($a)->sum('amount_cents');
        $notInBooks = $sum('unmatched') + $sum('ignored');
        $book = $a->balanceCents();
        $bank = $last?->balance_cents;

        return ['matched' => $n('matched') + $n('created'), 'unmatched' => $n('unmatched'), 'ignored' => $n('ignored'), 'book' => $book, 'bank' => $bank, 'bank_on' => $last?->posted_on?->format('Y-m-d'),
            'entries_not_on_statement' => $unlisted, 'lines_not_in_books' => $notInBooks, 'unexplained' => $bank === null ? null : $book - $unlisted + $notInBooks - $bank];
    }
}
