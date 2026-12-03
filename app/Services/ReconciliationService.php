<?php

namespace App\Services;

use App\Models\ProviderTransaction;
use App\Models\SalePayment;
use App\Models\SettlementImport;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matches what a payment provider settled (an imported statement) against the payments the POS recorded.
 *
 * A statement row is matched by the provider reference the POS kept when it has one, otherwise by the same POS payment type, the same amount
 * and a payment time close to the authorisation (or just before the settlement date). Exactly one candidate is a match; none or several is an
 * exception for a person to decide. Chargebacks and refunds always need a look. Sale time, authorisation time and settlement date are kept
 * apart. Re-importing a statement is safe: a row already imported (same provider, reference and kind) is skipped, and one that came back with
 * different figures is reported, never overwritten.
 */
class ReconciliationService
{
    public const KINDS = ['sale', 'refund', 'chargeback'];
    public const MAX_ROWS = 2000;
    public const AUTH_WINDOW_HOURS = 36;      // POS payment time vs authorisation time
    public const SETTLE_WINDOW_DAYS = 5;      // with no authorisation time: paid up to this many days before the settlement date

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

    private function site(User $u, int $siteId): Site
    {
        $s = Site::find($siteId);
        if (! $s || ! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }

        return $s;
    }

    /**
     * Read a pasted or uploaded CSV statement (header row required). Columns, in any order: provider_ref, kind (sale/refund/chargeback, default
     * sale), gross, fee, settled_on, authorized_at, pos_reference, currency.
     *
     * @return array{rows: list<array<string, mixed>>, errors: list<array{line: int, message: string}>}
     */
    public function parse(string $text, string $defaultCurrency): array
    {
        $lines = array_values(array_filter(preg_split('/\R/', trim($text)), fn ($l) => trim($l) !== ''));
        if (count($lines) < 2) {
            $this->fail('statement', 'Paste the statement with its header row and at least one line.');
        }
        if (count($lines) - 1 > self::MAX_ROWS) {
            $this->fail('statement', 'Import at most '.self::MAX_ROWS.' lines at a time.');
        }
        $alias = ['provider_ref' => 'provider_ref', 'reference' => 'provider_ref', 'transaction_id' => 'provider_ref', 'kind' => 'kind', 'type' => 'kind', 'gross' => 'gross', 'amount' => 'gross', 'fee' => 'fee', 'fees' => 'fee',
            'settled_on' => 'settled_on', 'settlement_date' => 'settled_on', 'authorized_at' => 'authorized_at', 'date' => 'authorized_at', 'pos_reference' => 'pos_reference', 'merchant_ref' => 'pos_reference', 'currency' => 'currency'];
        $head = array_map(fn ($h) => $alias[strtolower(trim($h))] ?? null, str_getcsv(array_shift($lines)));
        if (! in_array('provider_ref', $head, true) || ! in_array('gross', $head, true)) {
            $this->fail('statement', 'The header row needs at least provider_ref and gross.');
        }
        $rows = [];
        $errors = [];
        $seen = [];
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
            $ref = $r['provider_ref'] ?? '';
            $kind = strtolower($r['kind'] ?? '') ?: 'sale';
            if ($ref === '' || mb_strlen($ref) > 80) {
                $err('The provider reference is missing or too long.');
                continue;
            }
            if (! in_array($kind, self::KINDS, true)) {
                $err("Unknown kind \"$kind\" (use sale, refund or chargeback).");
                continue;
            }
            if (! is_numeric($r['gross'] ?? null) || (float) $r['gross'] <= 0 || (float) $r['gross'] > 1000000000) {
                $err('The gross amount must be a number above zero (reversals are positive too; the kind says what they are).');
                continue;
            }
            $fee = ($r['fee'] ?? '') === '' ? 0.0 : $r['fee'];
            if (! is_numeric($fee) || (float) $fee < 0 || (float) $fee > (float) $r['gross']) {
                $err('The fee must be a number from zero up to the gross amount.');
                continue;
            }
            $settled = ($r['settled_on'] ?? '') === '' ? null : $r['settled_on'];
            if ($settled && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $settled) || ! checkdate((int) substr($settled, 5, 2), (int) substr($settled, 8, 2), (int) substr($settled, 0, 4)))) {
                $err('The settlement date must look like 2026-12-31.');
                continue;
            }
            $auth = null;
            if (($r['authorized_at'] ?? '') !== '') {
                try {
                    $auth = Carbon::parse($r['authorized_at'])->utc();
                } catch (\Throwable) {
                    $err('The authorisation date and time could not be read.');
                    continue;
                }
            }
            $cur = strtoupper($r['currency'] ?? '') ?: $defaultCurrency;
            if (! preg_match('/^[A-Z]{3}$/', $cur)) {
                $err('The currency must be 3 letters.');
                continue;
            }
            if (isset($seen["$ref|$kind"])) {
                $err("\"$ref\" ($kind) appears twice in this file (first on line {$seen["$ref|$kind"]}).");
                continue;
            }
            $seen["$ref|$kind"] = $n;
            $g = (int) round((float) $r['gross'] * 100);
            $f = (int) round((float) $fee * 100);
            $rows[] = ['line' => $n, 'provider_ref' => $ref, 'kind' => $kind, 'gross_cents' => $g, 'fee_cents' => $f, 'net_cents' => $g - $f, 'currency' => $cur, 'authorized_at' => $auth, 'settled_on' => $settled,
                'pos_reference' => ($r['pos_reference'] ?? '') !== '' ? mb_substr($r['pos_reference'], 0, 80) : null];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Check a statement against what is already imported; with $apply, import the new rows and match them.
     *
     * @return array{new: int, duplicates: int, conflicts: list<array{line: int, message: string}>, errors: list<array{line: int, message: string}>, import: ?SettlementImport, matched: int, exceptions: int, preview: list<array<string, mixed>>}
     */
    public function import(User $by, int $siteId, string $provider, string $posTender, string $text, ?string $fileName, bool $apply): array
    {
        $this->need($by, 'finance.manage');
        $site = $this->site($by, $siteId);
        $provider = trim($provider);
        $posTender = trim($posTender);
        if ($provider === '' || mb_strlen($provider) > 60) {
            $this->fail('provider', 'Enter the provider\'s name (up to 60 characters).');
        }
        if ($posTender === '' || mb_strlen($posTender) > 60) {
            $this->fail('pos_tender', 'Enter the POS payment type this provider settles (for example card).');
        }
        $p = $this->parse($text, strtoupper((string) $site->currency));
        $new = [];
        $dups = 0;
        $conf = [];
        foreach ($p['rows'] as $r) {
            $old = ProviderTransaction::where('provider', $provider)->where('provider_ref', $r['provider_ref'])->where('kind', $r['kind'])->first();
            if (! $old) {
                $new[] = $r;
            } elseif ($old->gross_cents === $r['gross_cents'] && $old->fee_cents === $r['fee_cents']) {
                $dups++;
            } else {
                $conf[] = ['line' => $r['line'], 'message' => "\"{$r['provider_ref']}\" ({$r['kind']}) was imported before with different figures (gross ".number_format($old->gross_cents / 100, 2).' then, '.number_format($r['gross_cents'] / 100, 2).' now). It was left as it was.'];
            }
        }
        $out = ['new' => count($new), 'duplicates' => $dups, 'conflicts' => $conf, 'errors' => $p['errors'], 'import' => null, 'matched' => 0, 'exceptions' => 0,
            'preview' => array_map(fn ($r) => ['line' => $r['line'], 'provider_ref' => $r['provider_ref'], 'kind' => $r['kind'], 'gross' => $r['gross_cents'], 'fee' => $r['fee_cents'], 'settled_on' => $r['settled_on']], array_slice($new, 0, 50))];
        if (! $apply) {
            return $out;
        }
        if (! $new) {
            $this->fail('statement', 'There is nothing new to import: every valid line was imported before or has an error.');
        }

        return DB::transaction(function () use ($by, $site, $provider, $posTender, $new, $fileName, $out, $dups, $conf, $p) {
            $imp = SettlementImport::create(['site_id' => $site->id, 'provider' => $provider, 'pos_tender' => $posTender, 'file_name' => $fileName ? mb_substr($fileName, 0, 120) : null, 'rows_imported' => count($new),
                'rows_skipped' => $dups + count($conf) + count($p['errors']), 'created_by' => $by->id]);
            foreach ($new as $r) {
                ProviderTransaction::create(['settlement_import_id' => $imp->id, 'site_id' => $site->id, 'provider' => $provider, 'provider_ref' => $r['provider_ref'], 'kind' => $r['kind'], 'gross_cents' => $r['gross_cents'],
                    'fee_cents' => $r['fee_cents'], 'net_cents' => $r['net_cents'], 'currency' => $r['currency'], 'authorized_at' => $r['authorized_at'], 'settled_on' => $r['settled_on'], 'pos_reference' => $r['pos_reference'], 'status' => 'exception']);
            }
            [$m, $e] = $this->matchAll($imp);
            Audit::record('settlement.import', 'settlement_import', $imp->id, null, ['provider' => $provider, 'imported' => count($new), 'matched' => $m, 'exceptions' => $e, 'skipped' => $imp->rows_skipped], null, $site->id);

            return ['import' => $imp, 'matched' => $m, 'exceptions' => $e] + $out;
        });
    }

    /** @return array{0: int, 1: int} matched, exceptions */
    private function matchAll(SettlementImport $imp): array
    {
        $m = 0;
        $e = 0;
        foreach (ProviderTransaction::where('settlement_import_id', $imp->id)->where('status', 'exception')->orderBy('id')->get() as $t) {
            $this->match($t, $imp) ? $m++ : $e++;
        }

        return [$m, $e];
    }

    /** Try to match one transaction; returns true when matched. Otherwise leaves it as an exception with the reason. */
    private function match(ProviderTransaction $t, SettlementImport $imp): bool
    {
        $taken = ProviderTransaction::whereNotNull('sale_payment_id')->where('id', '!=', $t->id)->where('kind', $t->kind)->pluck('sale_payment_id');
        $base = SalePayment::where('site_id', $t->site_id)->whereNotIn('id', $taken);
        $reason = null;
        $pay = null;
        $basis = null;

        if ($t->pos_reference) {
            $byRef = (clone $base)->where('reference', $t->pos_reference)->get();
            if ($byRef->count() === 1) {
                [$pay, $basis] = [$byRef->first(), 'reference'];
            } elseif ($byRef->count() > 1) {
                $reason = 'Several POS payments carry the reference '.$t->pos_reference.'.';
            }
        }
        if (! $pay && ! $reason && $t->kind === 'sale') {
            $q = (clone $base)->where(fn ($w) => $w->whereRaw('lower(method) = ?', [mb_strtolower($imp->pos_tender)])->orWhereRaw('lower(tender_label) = ?', [mb_strtolower($imp->pos_tender)]))->where('amount_cents', $t->gross_cents);
            if ($t->authorized_at) {
                $q->whereBetween('paid_at', [$t->authorized_at->copy()->subHours(self::AUTH_WINDOW_HOURS), $t->authorized_at->copy()->addHours(self::AUTH_WINDOW_HOURS)]);
            } elseif ($t->settled_on) {
                $q->whereBetween('paid_at', [$t->settled_on->copy()->subDays(self::SETTLE_WINDOW_DAYS)->startOfDay(), $t->settled_on->copy()->endOfDay()]);
            }
            $c = $q->get();
            if ($c->count() === 1) {
                [$pay, $basis] = [$c->first(), 'amount_time'];
            } elseif ($c->count() > 1) {
                $reason = $c->count().' POS payments of the same amount fit; choose the right one.';
            } else {
                $reason = 'No POS payment found with this reference, or of this amount around this time.';
            }
        } elseif (! $pay && ! $reason) {
            $reason = ucfirst($t->kind).' with no matching POS reference: link it by hand.';
        }

        if ($pay) {
            $variance = $t->gross_cents - $pay->amount_cents;
            $why = null;
            if ($t->kind === 'chargeback') {
                $why = 'Chargeback: the customer disputed this payment. Decide how to treat it.';
            } elseif ($t->kind === 'refund') {
                $why = $t->gross_cents > $pay->refunded_cents ? 'Refund of '.number_format($t->gross_cents / 100, 2).' but the POS shows '.number_format($pay->refunded_cents / 100, 2).' refunded.' : null;
            } elseif ($variance !== 0) {
                $why = 'Amount differs: provider '.number_format($t->gross_cents / 100, 2).', POS '.number_format($pay->amount_cents / 100, 2).'.';
            }
            $t->update(['sale_payment_id' => $pay->id, 'match_basis' => $basis, 'variance_cents' => $t->kind === 'sale' ? $variance : 0, 'status' => $why ? 'exception' : 'matched', 'exception_reason' => $why]);

            return $why === null;
        }
        $t->update(['sale_payment_id' => null, 'match_basis' => null, 'status' => 'exception', 'exception_reason' => $reason]);

        return false;
    }

    /** Run the matching again for the open exceptions of an import, for example after late POS data arrived. */
    public function rematch(User $by, SettlementImport $imp): array
    {
        $this->need($by, 'finance.manage');
        $this->site($by, $imp->site_id);

        return DB::transaction(function () use ($by, $imp) {
            [$m, $e] = $this->matchAll($imp);
            Audit::record('settlement.rematch', 'settlement_import', $imp->id, null, ['matched' => $m, 'still_open' => $e], null, $imp->site_id);

            return ['matched' => $m, 'still_open' => $e];
        });
    }

    /** Link an exception to a specific POS payment of the same site. The difference, if any, stays visible as the variance. */
    public function linkManually(User $by, ProviderTransaction $t, int $salePaymentId): ProviderTransaction
    {
        $this->need($by, 'finance.manage');
        $this->site($by, $t->site_id);

        return DB::transaction(function () use ($by, $t, $salePaymentId) {
            $t = ProviderTransaction::lockForUpdate()->findOrFail($t->id);
            if ($t->status === 'accepted') {
                throw new ApiError('That line was already accepted.', 'BAD_STATE', 409);
            }
            $pay = SalePayment::where('site_id', $t->site_id)->find($salePaymentId);
            if (! $pay) {
                $this->fail('payment', 'No payment with that number at this site.');
            }
            if (ProviderTransaction::where('sale_payment_id', $pay->id)->where('kind', $t->kind)->where('id', '!=', $t->id)->exists()) {
                throw new ApiError('That POS payment is already matched to another statement line.', 'ALREADY_MATCHED', 409);
            }
            $variance = $t->kind === 'sale' ? $t->gross_cents - $pay->amount_cents : 0;
            $t->update(['sale_payment_id' => $pay->id, 'match_basis' => 'manual', 'variance_cents' => $variance, 'status' => $variance !== 0 || $t->kind === 'chargeback' ? 'exception' : 'matched',
                'exception_reason' => $variance !== 0 ? 'Amount differs: provider '.number_format($t->gross_cents / 100, 2).', POS '.number_format($pay->amount_cents / 100, 2).'.' : ($t->kind === 'chargeback' ? 'Chargeback: decide how to treat it.' : null)]);
            Audit::record('settlement.link', 'provider_transaction', $t->id, null, ['payment' => $pay->id, 'variance_cents' => $variance], null, $t->site_id);

            return $t;
        });
    }

    /** Accept an exception as it is (a fee difference, a chargeback written off…) with a note; needs `finance.approve`. */
    public function accept(User $by, ProviderTransaction $t, string $note): ProviderTransaction
    {
        $this->need($by, 'finance.approve');
        $this->site($by, $t->site_id);
        if (trim($note) === '') {
            $this->fail('note', 'Say why this is accepted.');
        }

        return DB::transaction(function () use ($by, $t, $note) {
            $t = ProviderTransaction::lockForUpdate()->findOrFail($t->id);
            if ($t->status !== 'exception') {
                throw new ApiError('Only an open exception can be accepted.', 'BAD_STATE', 409);
            }
            $before = ['status' => $t->status, 'reason' => $t->exception_reason];
            $t->update(['status' => 'accepted', 'resolution_note' => mb_substr(trim($note), 0, 255), 'resolved_by' => $by->id]);
            Audit::record('settlement.accept', 'provider_transaction', $t->id, $before, ['status' => 'accepted'], $note, $t->site_id);

            return $t;
        });
    }

    /** Totals for an import. @return array<string, int> */
    public function totals(SettlementImport $imp): array
    {
        $r = ProviderTransaction::where('settlement_import_id', $imp->id)->selectRaw("status, kind, count(*) n, sum(gross_cents) g, sum(fee_cents) f, sum(net_cents) nn")->groupBy('status', 'kind')->get();
        $sale = $r->where('kind', 'sale');
        $rev = $r->where('kind', '!=', 'sale');

        return ['matched' => (int) $r->where('status', 'matched')->sum('n'), 'exceptions' => (int) $r->where('status', 'exception')->sum('n'), 'accepted' => (int) $r->where('status', 'accepted')->sum('n'),
            'gross' => (int) $sale->sum('g') - (int) $rev->sum('g'), 'fees' => (int) $r->sum('f'), 'net' => (int) $sale->sum('nn') - (int) $rev->sum('nn')];
    }

    /**
     * POS payments of one payment type, in a period, that no statement line accounts for: money the POS took that the provider has not
     * (yet) reported. @return list<array<string, mixed>>
     */
    public function missingFromProvider(User $by, int $siteId, string $tender, string $from, string $to): array
    {
        $this->site($by, $siteId);
        $matched = ProviderTransaction::whereNotNull('sale_payment_id')->where('kind', 'sale')->pluck('sale_payment_id');

        return SalePayment::where('site_id', $siteId)->whereNotIn('id', $matched)->where(fn ($w) => $w->whereRaw('lower(method) = ?', [mb_strtolower($tender)])->orWhereRaw('lower(tender_label) = ?', [mb_strtolower($tender)]))
            ->whereDate('paid_at', '>=', $from)->whereDate('paid_at', '<=', $to)->orderBy('paid_at')->limit(500)->get()
            ->map(fn ($p) => ['id' => $p->id, 'order' => $p->pos_order_id, 'paid_at' => $p->paid_at?->format('Y-m-d H:i'), 'amount_cents' => (int) $p->amount_cents, 'reference' => $p->reference])->all();
    }
}
