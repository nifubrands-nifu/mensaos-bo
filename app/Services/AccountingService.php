<?php

namespace App\Services;

use App\Models\GlAccount;
use App\Models\GlPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The general ledger. An entry is a set of lines that balance to the cent, dated in an open month. Entries are never edited or deleted: a mistake is
 * reversed by a mirror entry. System postings carry a source key (type, id, event), so posting the same event twice returns the first entry.
 * Manual journals need a reason and, when the second-approver policy is on, someone else's approval before they count.
 */
class AccountingService
{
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

    public static function parseDate(mixed $v, string $field = 'date'): string
    {
        try {
            $s = (string) $v;
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
                throw new \InvalidArgumentException;
            }
            $d = Carbon::createFromFormat('Y-m-d', $s);
            if ($d === false || $d->format('Y-m-d') !== $s) {
                throw new \InvalidArgumentException;
            }

            return $s;
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Enter a valid date.']);
        }
    }

    public static function isClosed(string $date): bool
    {
        return GlPeriod::where('period', substr($date, 0, 7))->where('status', 'closed')->exists();
    }

    /** Money as typed ("12.50") to cents; zero is allowed (a line has one side only). */
    private function cents(mixed $v, string $field): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if ($s === '') {
            return 0;
        }
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $s)) {
            $this->fail($field, 'Enter amounts as numbers with up to two decimals.');
        }

        return (int) round((float) $s * 100);
    }

    /**
     * The one place entries are written. $lines: account (id), debit, credit (cents), site (id|null), memo. Lines with nothing on them are dropped; with
     * nothing left it returns null. $meta: site_id, source_type, source_id, source_event, status, prepared_by, reason, reverses_id.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function post(string $date, string $description, array $lines, array $meta = []): ?JournalEntry
    {
        $source = isset($meta['source_type']) ? [$meta['source_type'], $meta['source_id'] ?? null, $meta['source_event'] ?? null] : null;
        if ($source && ($existing = JournalEntry::where('source_type', $source[0])->where('source_id', $source[1])->where('source_event', $source[2])->first())) {
            return $existing;
        }
        $lines = array_values(array_filter($lines, fn ($l) => (int) ($l['debit'] ?? 0) > 0 || (int) ($l['credit'] ?? 0) > 0));
        if (! $lines) {
            return null;
        }
        $debit = $credit = 0;
        foreach ($lines as $l) {
            $d = (int) ($l['debit'] ?? 0);
            $c = (int) ($l['credit'] ?? 0);
            if ($d < 0 || $c < 0 || ($d > 0 && $c > 0)) {
                throw new ApiError('A line has either a debit or a credit, not both.', 'UNBALANCED', 422);
            }
            $debit += $d;
            $credit += $c;
        }
        if ($debit !== $credit) {
            throw new ApiError('The entry does not balance: debits '.number_format($debit / 100, 2).' against credits '.number_format($credit / 100, 2).'.', 'UNBALANCED', 422);
        }
        if (count($lines) < 2) {
            throw new ApiError('An entry needs at least two lines.', 'UNBALANCED', 422);
        }
        if (self::isClosed($date)) {
            throw new ApiError('The period '.substr($date, 0, 7).' is closed.', 'PERIOD_CLOSED', 409);
        }
        $ids = array_unique(array_map(fn ($l) => (int) $l['account'], $lines));
        if (GlAccount::whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
            throw new ApiError('An account on the entry does not exist or is switched off.', 'BAD_ACCOUNT', 422);
        }
        try {
            $dimSvc = app(DimensionService::class);

            return DB::transaction(function () use ($date, $description, $lines, $meta, $dimSvc) {
                $e = JournalEntry::create(['entry_date' => $date, 'site_id' => $meta['site_id'] ?? null, 'description' => mb_substr($description, 0, 255), 'source_type' => $meta['source_type'] ?? null, 'source_id' => $meta['source_id'] ?? null,
                    'source_event' => $meta['source_event'] ?? null, 'status' => $meta['status'] ?? 'posted', 'reverses_id' => $meta['reverses_id'] ?? null, 'replaces_id' => $meta['replaces_id'] ?? null,
                    'submitted_by' => $meta['submitted_by'] ?? null, 'submitted_at' => isset($meta['submitted_by']) ? now() : null, 'approved_by' => $meta['approved_by'] ?? null, 'approved_at' => isset($meta['approved_by']) ? now() : null,
                    'posted_by' => ($meta['status'] ?? 'posted') === 'posted' ? ($meta['prepared_by'] ?? null) : null, 'posted_at' => ($meta['status'] ?? 'posted') === 'posted' ? now() : null, 'reason' => isset($meta['reason']) ? mb_substr((string) $meta['reason'], 0, 255) : null, 'prepared_by' => $meta['prepared_by'] ?? null]);
                $e->update(['number' => 'JE-'.str_pad((string) $e->id, 6, '0', STR_PAD_LEFT)]);
                foreach ($lines as $l) {
                    $dims = $dimSvc->clean($l) + $dimSvc->defaults(isset($l['site']) ? (int) $l['site'] : null);
                    $e->lines()->create(['gl_account_id' => (int) $l['account'], 'site_id' => $l['site'] ?? null, 'debit_cents' => (int) ($l['debit'] ?? 0), 'credit_cents' => (int) ($l['credit'] ?? 0), 'memo' => isset($l['memo']) ? mb_substr((string) $l['memo'], 0, 160) : null] + $dims);
                }

                return $e;
            });
        } catch (UniqueConstraintViolationException $ex) {
            if ($source && ($existing = JournalEntry::where('source_type', $source[0])->where('source_id', $source[1])->where('source_event', $source[2])->first())) {
                return $existing;   // a parallel run posted it first
            }
            if (isset($meta['reverses_id'])) {
                throw new ApiError('That entry was already reversed.', 'BAD_STATE', 409);
            }
            throw $ex;
        }
    }

    // ------------------------------------------------------------ manual journals

    /** The dimension columns a line carries, for copying onto a mirror or replacement line. @return array<string, mixed> */
    private function dimsOf(object $l): array
    {
        return array_filter(array_intersect_key($l->getAttributes(), JournalLine::DIMENSIONS), fn ($v) => $v !== null);
    }

    /** Check what was typed on the journal form. @return array{0: string, 1: string, 2: string, 3: list<array<string, mixed>>} date, description, reason, lines */
    private function normalize(User $by, mixed $date, string $description, ?string $reason, array $lines): array
    {
        $date = self::parseDate($date);
        if ($date > now()->addDay()->toDateString()) {
            $this->fail('date', 'A journal cannot be dated in the future.');
        }
        $description = trim($description);
        $reason = trim((string) $reason);
        if ($description === '' || mb_strlen($description) > 255) {
            $this->fail('description', 'Describe the journal.');
        }
        if ($reason === '') {
            $this->fail('reason', 'Give the reason for this journal.');
        }
        $mine = $by->siteIds();
        $dim = app(DimensionService::class);
        $clean = [];
        foreach (array_values($lines) as $i => $l) {
            $acct = trim((string) ($l['account'] ?? ''));
            $d = $this->cents($l['debit'] ?? '', 'lines');
            $c = $this->cents($l['credit'] ?? '', 'lines');
            if ($acct === '' && $d === 0 && $c === 0) {
                continue;                                              // an empty row on the form
            }
            $gl = GlAccount::where('code', $acct)->first() ?? (ctype_digit($acct) ? GlAccount::find((int) $acct) : null);
            if (! $gl) {
                $this->fail('lines', 'Line '.($i + 1).': choose an account.');
            }
            if ($d > 0 && $c > 0) {
                $this->fail('lines', 'Line '.($i + 1).': enter a debit or a credit, not both.');
            }
            if ($d === 0 && $c === 0) {
                $this->fail('lines', 'Line '.($i + 1).': enter an amount.');
            }
            $site = ($l['site'] ?? '') === '' ? null : (int) $l['site'];
            if ($mine !== null && ($site === null || ! in_array($site, $mine, true))) {
                throw new ApiError('Choose one of your sites on every line.', 'FORBIDDEN', 403);
            }
            $clean[] = ['account' => $gl->id, 'debit' => $d, 'credit' => $c, 'site' => $site, 'memo' => $l['memo'] ?? null, 'dims' => $dim->clean($l)];
        }
        if (count($clean) < 2) {
            $this->fail('lines', 'Enter at least two lines.');
        }
        $debit = array_sum(array_column($clean, 'debit'));
        $credit = array_sum(array_column($clean, 'credit'));
        if ($debit !== $credit) {
            throw new ApiError('The entry does not balance: debits '.number_format($debit / 100, 2).' against credits '.number_format($credit / 100, 2).'.', 'UNBALANCED', 422);
        }

        return [$date, $description, $reason, $clean];
    }

    /**
     * A manual journal. Saved as a draft when $draft is set (nothing counts, and it can be edited or discarded). Otherwise it is submitted: it posts at once,
     * or waits for a second person when the second-approver policy is on.
     *
     * @param  list<array<string, mixed>>  $lines each: account (code or id), debit, credit (as typed), site, memo, and any dimension (company, outlet, department, cost_centre, revenue_centre, project, segment, channel, supplier, employee, category)
     */
    public function manual(User $by, mixed $date, string $description, ?string $reason, array $lines, bool $draft = false): JournalEntry
    {
        $this->need($by, 'accounting.post');
        [$date, $description, $reason, $clean] = $this->normalize($by, $date, $description, $reason, $lines);
        $pending = (bool) Setting::needsSecond($by);
        $status = $draft ? 'draft' : ($pending ? 'pending' : 'posted');
        $meta = ['status' => $status, 'prepared_by' => $by->id, 'reason' => $reason];
        if (! $draft) {
            app(AuthorityService::class)->check($by, 'journal.post', (int) array_sum(array_column($clean, 'debit')));
            $meta += ['submitted_by' => $by->id] + ($pending ? [] : ['approved_by' => $by->id]);
        }

        return DB::transaction(function () use ($by, $date, $description, $reason, $clean, $meta, $status) {
            $e = $this->post($date, $description, $clean, $meta);
            Audit::record('journal.create', 'journal_entry', $e->id, null, ['number' => $e->number, 'status' => $status, 'lines' => count($clean)], $reason);

            return $e;
        });
    }

    /** Change a draft (its preparer, or a manager). Anything past draft is changed by reversal and replacement only. */
    public function updateDraft(User $by, JournalEntry $e, mixed $date, string $description, ?string $reason, array $lines): JournalEntry
    {
        $this->need($by, 'accounting.post');
        [$date, $description, $reason, $clean] = $this->normalize($by, $date, $description, $reason, $lines);

        return DB::transaction(function () use ($by, $e, $date, $description, $reason, $clean) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->ownDraft($by, $e);
            $e->lines()->delete();
            $e->update(['entry_date' => $date, 'description' => mb_substr($description, 0, 255), 'reason' => mb_substr($reason, 0, 255)]);
            $dim = app(DimensionService::class);
            foreach ($clean as $l) {
                $e->lines()->create(['gl_account_id' => $l['account'], 'site_id' => $l['site'], 'debit_cents' => $l['debit'], 'credit_cents' => $l['credit'], 'memo' => $l['memo'] ? mb_substr((string) $l['memo'], 0, 160) : null] + $l['dims'] + $dim->defaults($l['site']));
            }
            Audit::record('journal.update_draft', 'journal_entry', $e->id, null, ['lines' => count($clean)], $reason);

            return $e;
        });
    }

    private function ownDraft(User $by, JournalEntry $e): void
    {
        if ($e->status !== 'draft') {
            throw new ApiError('Only a draft can be changed. Reverse a posted journal and post a replacement.', 'POSTED_LOCKED', 409);
        }
        if ((int) $e->prepared_by !== $by->id && ! $by->allows('accounting.manage')) {
            throw new ApiError('Only the person who prepared a draft can change it.', 'FORBIDDEN', 403);
        }
        $this->visible($by, $e);
    }

    public function discard(User $by, JournalEntry $e): void
    {
        $this->need($by, 'accounting.post');
        DB::transaction(function () use ($by, $e) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->ownDraft($by, $e);
            Audit::record('journal.discard', 'journal_entry', $e->id, ['number' => $e->number, 'description' => $e->description], null);
            $e->delete();
        });
    }

    /** draft to submitted (posted straight away when no second approver is required). */
    public function submit(User $by, JournalEntry $e): JournalEntry
    {
        $this->need($by, 'accounting.post');

        return DB::transaction(function () use ($by, $e) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->ownDraft($by, $e);
            if (self::isClosed($e->entry_date->toDateString())) {
                throw new ApiError('The period '.$e->entry_date->format('Y-m').' is closed. Change the date first.', 'PERIOD_CLOSED', 409);
            }
            app(AuthorityService::class)->check($by, 'journal.post', (int) $e->lines()->sum('debit_cents'));
            $pending = (bool) Setting::needsSecond($by);
            $to = $pending ? 'pending' : 'posted';
            $e->update(['status' => $to, 'submitted_by' => $by->id, 'submitted_at' => now()] + ($pending ? [] : ['approved_by' => $by->id, 'approved_at' => now(), 'posted_by' => $by->id, 'posted_at' => now()]));
            Audit::record('journal.submit', 'journal_entry', $e->id, ['status' => 'draft'], ['status' => $to]);

            return $e;
        });
    }

    /** approved to posted, when the books keep posting as a separate step. */
    public function postApproved(User $by, JournalEntry $e): JournalEntry
    {
        $this->need($by, 'accounting.post');

        return DB::transaction(function () use ($by, $e) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->visible($by, $e);
            if ($e->status !== 'approved') {
                throw new ApiError("A {$e->status} journal cannot be posted.", 'BAD_STATE', 409);
            }
            if (self::isClosed($e->entry_date->toDateString())) {
                throw new ApiError('The period '.$e->entry_date->format('Y-m').' is closed. Reverse this journal and enter it in an open month.', 'PERIOD_CLOSED', 409);
            }
            $e->update(['status' => 'posted', 'posted_by' => $by->id, 'posted_at' => now()]);
            Audit::record('journal.post', 'journal_entry', $e->id, ['status' => 'approved'], ['status' => 'posted']);

            return $e;
        });
    }

    /**
     * Correct a posted journal the only way allowed: reverse it, then post the corrected version as a new journal linked to the old one.
     *
     * @return array{reversal: JournalEntry, replacement: JournalEntry}
     */
    public function replace(User $by, JournalEntry $e, mixed $date, string $description, ?string $reason, array $lines): array
    {
        $this->need($by, 'accounting.post');
        if ($e->status !== 'posted' || $e->reverses_id) {
            throw new ApiError('Only a posted journal can be replaced.', 'BAD_STATE', 409);
        }
        [$date, $description, $reason, $clean] = $this->normalize($by, $date, $description, $reason, $lines);

        return DB::transaction(function () use ($by, $e, $date, $description, $reason, $clean) {
            $reversal = $this->reverse($by, $e, 'Replaced: '.$reason);
            $new = $this->manual($by, $date, $description, $reason, array_map(fn ($l) => ['account' => $l['account'], 'debit' => number_format($l['debit'] / 100, 2, '.', ''), 'credit' => number_format($l['credit'] / 100, 2, '.', ''), 'site' => $l['site'], 'memo' => $l['memo']] + $l['dims'], $clean));
            $new->update(['replaces_id' => $e->id]);
            Audit::record('journal.replace', 'journal_entry', $e->id, ['number' => $e->number], ['reversal' => $reversal->number, 'replacement' => $new->number], $reason);

            return ['reversal' => $reversal, 'replacement' => $new];
        });
    }

    /** approve | reject a pending manual journal. */
    public function decide(User $by, JournalEntry $e, string $action, ?string $reason = null): JournalEntry
    {
        $this->need($by, 'accounting.post');
        if (! in_array($action, ['approve', 'reject'], true)) {
            throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        }
        $reason = trim((string) $reason);
        if ($action === 'reject' && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $e, $action, $reason) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->visible($by, $e);
            if ($e->status !== 'pending') {
                throw new ApiError("A {$e->status} journal cannot be {$action}d.", 'BAD_STATE', 409);
            }
            if ((int) $e->prepared_by === $by->id) {
                throw new ApiError('You cannot decide on your own journal.', 'SELF_APPROVAL', 403);
            }
            if ($action === 'approve') {
                app(AuthorityService::class)->check($by, 'journal.approve', (int) $e->lines()->sum('debit_cents'));
            }
            if ($action === 'approve' && self::isClosed($e->entry_date->toDateString())) {
                throw new ApiError('The period '.$e->entry_date->format('Y-m').' is closed. Reject this journal and enter it in an open month.', 'PERIOD_CLOSED', 409);
            }
            $to = $action === 'approve' ? (Setting::get('separate_posting_step') ? 'approved' : 'posted') : 'rejected';
            $extra = $action === 'approve' ? ['approved_by' => $by->id, 'approved_at' => now()] + ($to === 'posted' ? ['posted_by' => $by->id, 'posted_at' => now()] : []) : [];
            $e->update(['status' => $to, 'decided_by' => $by->id, 'decided_at' => now(), 'reason' => $action === 'reject' ? mb_substr($reason, 0, 255) : $e->reason] + $extra);
            Audit::record("journal.$action", 'journal_entry', $e->id, ['status' => 'pending'], ['status' => $to], $reason ?: null);

            return $e;
        });
    }

    /** Every site a journal touches must be one the user can see; head-office lines belong to all-site users. */
    public function visible(User $u, JournalEntry $e): void
    {
        $mine = $u->siteIds();
        if ($mine === null) {
            return;
        }
        $sites = $e->lines()->pluck('site_id')->all();
        foreach ($sites as $s) {
            if ($s === null || ! in_array((int) $s, $mine, true)) {
                throw new ApiError('That journal is not available to you.', 'FORBIDDEN', 403);
            }
        }
    }

    /** A mirror entry dated today, once. */
    public function reverse(User $by, JournalEntry $e, string $reason): JournalEntry
    {
        $this->need($by, 'accounting.post');
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $e, $reason) {
            $e = JournalEntry::lockForUpdate()->findOrFail($e->id);
            $this->visible($by, $e);
            if ($e->status !== 'posted') {
                throw new ApiError("A {$e->status} journal cannot be reversed.", 'BAD_STATE', 409);
            }
            if ($e->reverses_id) {
                throw new ApiError('A reversal cannot be reversed. Post a new journal instead.', 'BAD_STATE', 409);
            }
            if (JournalEntry::where('reverses_id', $e->id)->exists()) {
                throw new ApiError('That entry was already reversed.', 'BAD_STATE', 409);
            }
            $lines = $e->lines->map(fn ($l) => ['account' => $l->gl_account_id, 'debit' => $l->credit_cents, 'credit' => $l->debit_cents, 'site' => $l->site_id, 'memo' => $l->memo, 'dims' => $this->dimsOf($l)])->all();
            $r = $this->post(now()->toDateString(), 'Reversal of '.$e->number.': '.$e->description, $lines, ['reverses_id' => $e->id, 'prepared_by' => $by->id, 'reason' => $reason, 'site_id' => $e->site_id]);
            Audit::record('journal.reverse', 'journal_entry', $e->id, ['number' => $e->number], ['reversal' => $r->number], $reason);

            return $r;
        });
    }

    // ------------------------------------------------------------ periods

    /** Close a finished month: nothing more can be posted into it. */
    public function close(User $by, string $period, ?string $reason = null): GlPeriod
    {
        $this->need($by, 'accounting.close');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $this->fail('period', 'Choose a month.');
        }
        if ($period >= now()->format('Y-m')) {
            throw new ApiError('A month can be closed only after it has ended.', 'BAD_STATE', 409);
        }

        return DB::transaction(function () use ($by, $period, $reason) {
            $p = GlPeriod::lockForUpdate()->firstOrCreate(['period' => $period], ['status' => 'open']);
            if ($p->status === 'closed') {
                throw new ApiError("$period is already closed.", 'BAD_STATE', 409);
            }
            $pending = JournalEntry::whereIn('status', ['pending', 'approved', 'draft'])->where('entry_date', 'like', $period.'-%')->count();
            if ($pending > 0) {
                throw new ApiError("$pending journal(s) in $period are waiting for approval. Approve or reject them first.", 'BAD_STATE', 409);
            }
            if (Setting::get('close_requires_checklist')) {
                app(CloseService::class)->assertReady($by, $period);
            }
            $p->update(['status' => 'closed', 'changed_by' => $by->id, 'changed_at' => now(), 'reason' => $reason ? mb_substr(trim($reason), 0, 255) : null]);
            Audit::record('period.close', 'gl_period', $p->id, ['status' => 'open'], ['status' => 'closed', 'period' => $period], $reason);

            return $p;
        });
    }

    /** Only the latest closed month can be reopened, with a reason. */
    public function reopen(User $by, string $period, string $reason): GlPeriod
    {
        $this->need($by, 'accounting.close');
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for reopening.');
        }

        return DB::transaction(function () use ($by, $period, $reason) {
            $p = GlPeriod::lockForUpdate()->where('period', $period)->first();
            if (! $p || $p->status !== 'closed') {
                throw new ApiError("$period is not closed.", 'BAD_STATE', 409);
            }
            if (GlPeriod::where('status', 'closed')->where('period', '>', $period)->exists()) {
                throw new ApiError('Reopen the later months first, newest first.', 'BAD_STATE', 409);
            }
            $p->update(['status' => 'open', 'changed_by' => $by->id, 'changed_at' => now(), 'reason' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('period.reopen', 'gl_period', $p->id, ['status' => 'closed'], ['status' => 'open', 'period' => $period], $reason);

            return $p;
        });
    }
}
