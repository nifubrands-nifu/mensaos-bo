<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Currency;
use App\Models\IcTransaction;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Charges and loans between two group companies. Each company gets its own balanced journal in its own currency (receivable and income on one side,
 * expense and payable on the other), so each company's books stand alone and the group accounts remove the pair when they are put together.
 */
class IntercompanyService
{
    public const KINDS = ['charge' => 'Charge for services or goods', 'loan' => 'Loan'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('accounting.post')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** The amount in the borrower's currency for an amount in the lender's, by the approved rate on that date. */
    public function convert(int $cents, string $from, string $to, string $date): int
    {
        if ($from === $to) {
            return $cents;
        }
        $r = app(FxService::class)->rateAt($from, $to, Carbon::parse($date)->endOfDay());
        $mf = Currency::find($from)?->minor_units;
        $mt = Currency::find($to)?->minor_units;
        if (! $r || $mf === null || $mt === null) {
            throw new ApiError('There is no approved exchange rate between '.$from.' and '.$to.' for '.$date.'. Add one under Exchange Rates, or enter the amount in the other currency.', 'FX_MISSING', 422);
        }

        return FxService::convertCents($cents, (int) $mf, (int) $mt, (int) $r[0]->rate_e8, $r[1]);
    }

    public function create(User $by, array $in): IcTransaction
    {
        $this->need($by);
        $from = Company::find((int) ($in['from_company_id'] ?? 0));
        $to = Company::find((int) ($in['to_company_id'] ?? 0));
        if (! $from || ! $to || $from->id === $to->id) {
            $this->fail('to_company_id', 'Choose two different companies.');
        }
        $kind = (string) ($in['kind'] ?? '');
        isset(self::KINDS[$kind]) || $this->fail('kind', 'Choose a charge or a loan.');
        $date = AccountingService::parseDate($in['tx_date'] ?? now()->toDateString(), 'tx_date');
        if ($date > now()->toDateString()) {
            $this->fail('tx_date', 'The date cannot be in the future.');
        }
        $amt = trim(str_replace(',', '', (string) ($in['amount'] ?? '')));
        if (! preg_match('/^\d{1,12}(\.\d{1,2})?$/', $amt) || (float) $amt <= 0) {
            $this->fail('amount', 'Enter the amount above zero.');
        }
        $fromCents = (int) round((float) $amt * 100);
        $toIn = trim(str_replace(',', '', (string) ($in['to_amount'] ?? '')));
        if ($toIn !== '') {
            (preg_match('/^\d{1,12}(\.\d{1,2})?$/', $toIn) && (float) $toIn > 0) || $this->fail('to_amount', 'Enter the amount in the other currency above zero, or leave it blank.');
            $toCents = (int) round((float) $toIn * 100);
        } else {
            $toCents = $this->convert($fromCents, $from->currency, $to->currency, $date);
        }
        $desc = trim((string) ($in['description'] ?? ''));
        ($desc !== '' && mb_strlen($desc) <= 200) || $this->fail('description', 'Say what the charge or loan is for.');
        $fromSite = CompanyService::postingSite($from);
        $toSite = CompanyService::postingSite($to);

        return DB::transaction(function () use ($by, $from, $to, $kind, $date, $fromCents, $toCents, $desc, $fromSite, $toSite) {
            $t = IcTransaction::create(['number' => 'IC-'.uniqid(), 'from_company_id' => $from->id, 'to_company_id' => $to->id, 'kind' => $kind, 'tx_date' => $date, 'from_cents' => $fromCents, 'to_cents' => $toCents,
                'from_currency' => $from->currency, 'to_currency' => $to->currency, 'description' => $desc, 'created_by' => $by->id]);
            $t->update(['number' => 'IC-'.now()->format('ym').'-'.str_pad((string) $t->id, 4, '0', STR_PAD_LEFT)]);
            $acc = app(AccountingService::class);
            $k = fn (string $key) => ChartService::byKey($key)->id;
            $line = fn (int $a, int $dr, int $cr, int $site) => ['account' => $a, 'debit' => $dr, 'credit' => $cr, 'site' => $site];
            $meta = fn (string $ev, int $site) => ['source_type' => 'ic_txn', 'source_id' => $t->id, 'source_event' => $ev, 'site_id' => $site, 'prepared_by' => $by->id];
            $label = $t->number.' '.$desc;
            $lend = $kind === 'loan' ? $k('bank_main') : $k('ic_income');
            $borrow = $kind === 'loan' ? $k('bank_main') : $k('ic_expense');
            $a = $acc->post($date, $label.' (to '.$to->code.')', [$line($k('ic_receivable'), $fromCents, 0, $fromSite), $line($lend, 0, $fromCents, $fromSite)], $meta('from', $fromSite));
            $b = $acc->post($date, $label.' (from '.$from->code.')', [$line($borrow, $toCents, 0, $toSite), $line($k('ic_payable'), 0, $toCents, $toSite)], $meta('to', $toSite));
            $t->update(['from_entry_id' => $a?->id, 'to_entry_id' => $b?->id]);
            Audit::record('ic.create', 'ic_transaction', $t->id, null, ['from' => $from->code, 'to' => $to->code, 'from_cents' => $fromCents, 'to_cents' => $toCents, 'kind' => $kind]);

            return $t;
        });
    }

    /** The borrower pays the lender: each side clears its receivable or payable against its bank account. */
    public function settle(User $by, IcTransaction $t, mixed $date = null): IcTransaction
    {
        $this->need($by);
        $date = AccountingService::parseDate($date ?: now()->toDateString(), 'date');

        return DB::transaction(function () use ($by, $t, $date) {
            $t = IcTransaction::lockForUpdate()->findOrFail($t->id);
            if ($t->status !== 'open') {
                throw new ApiError('This is already settled.', 'BAD_STATE', 409);
            }
            if ($date < $t->tx_date->toDateString()) {
                $this->fail('date', 'The settlement cannot be before the transaction.');
            }
            $from = Company::findOrFail($t->from_company_id);
            $to = Company::findOrFail($t->to_company_id);
            $fs = CompanyService::postingSite($from);
            $ts = CompanyService::postingSite($to);
            $acc = app(AccountingService::class);
            $k = fn (string $key) => ChartService::byKey($key)->id;
            $line = fn (int $a, int $dr, int $cr, int $site) => ['account' => $a, 'debit' => $dr, 'credit' => $cr, 'site' => $site];
            $a = $acc->post($date, $t->number.' settled by '.$to->code, [$line($k('bank_main'), (int) $t->from_cents, 0, $fs), $line($k('ic_receivable'), 0, (int) $t->from_cents, $fs)], ['source_type' => 'ic_txn', 'source_id' => $t->id, 'source_event' => 'settle_from', 'site_id' => $fs, 'prepared_by' => $by->id]);
            $b = $acc->post($date, $t->number.' settled to '.$from->code, [$line($k('ic_payable'), (int) $t->to_cents, 0, $ts), $line($k('bank_main'), 0, (int) $t->to_cents, $ts)], ['source_type' => 'ic_txn', 'source_id' => $t->id, 'source_event' => 'settle_to', 'site_id' => $ts, 'prepared_by' => $by->id]);
            $t->update(['status' => 'settled', 'settled_on' => $date, 'settle_from_entry_id' => $a?->id, 'settle_to_entry_id' => $b?->id]);
            Audit::record('ic.settle', 'ic_transaction', $t->id, null, ['date' => $date]);

            return $t;
        });
    }
}
