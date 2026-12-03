<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\FxRate;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Currencies and exchange rates, and the rate snapshot taken on every sale.
 *
 * A rate says "1 base = rate quote", is entered as pending, approved by someone else (when a second approver is required) and then holds from its
 * effective time until a newer one or its expiry. Approved rates are never edited, only expired. When a sale reaches the back office its amounts are converted
 * into the reporting currency once, with the rate that held when the sale closed (or the rate the till itself used), and that snapshot is kept on the sale:
 * a later rate never changes it. A sale with no rate is marked missing, listed, and only converted by an explicit, audited action.
 *
 * Arithmetic is exact: rates are stored as integers (x 10^8) and conversion uses decimal-string multiplication and integer division, no floats.
 */
class FxService
{
    public const KINDS = ['reference' => 'Reference', 'buy' => 'Buy', 'sell' => 'Sell'];

    public const ROUNDING = ['half_up' => 'Half up (0.5 goes away from zero)', 'half_even' => 'Half to even (banker\'s rounding)', 'down' => 'Down (drop the fraction)'];

    public const STATUSES = ['pending' => 'Awaiting approval', 'approved' => 'Approved', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'];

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

    private function bad(string $msg): never
    {
        throw new ApiError($msg, 'BAD_STATE', 409);
    }

    // ------------------------------------------------------------------ exact arithmetic

    /** Parse "129.5" into 12950000000 (x 10^8). Between 0.00000001 and 99999.99999999. */
    public static function parseRate(mixed $v, string $field = 'rate'): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match('/^(\d{1,5})(?:\.(\d{1,8}))?$/', $s, $m)) {
            throw ValidationException::withMessages([$field => 'Enter the rate as a number such as 129.50 (up to 8 decimals, below 100,000).']);
        }
        $e8 = (int) $m[1] * 100000000 + (int) str_pad($m[2] ?? '', 8, '0');
        if ($e8 < 1) {
            throw ValidationException::withMessages([$field => 'The rate must be above zero.']);
        }

        return $e8;
    }

    public static function showRate(int $e8): string
    {
        $frac = rtrim(str_pad((string) ($e8 % 100000000), 8, '0', STR_PAD_LEFT), '0');

        return intdiv($e8, 100000000).'.'.str_pad($frac, 2, '0');
    }

    private static function mulDec(string $a, string $b): string
    {
        $la = strlen($a);
        $lb = strlen($b);
        $r = array_fill(0, $la + $lb, 0);
        for ($i = $la - 1; $i >= 0; $i--) {
            for ($j = $lb - 1; $j >= 0; $j--) {
                $p = (int) $a[$i] * (int) $b[$j] + $r[$i + $j + 1];
                $r[$i + $j + 1] = $p % 10;
                $r[$i + $j] += intdiv($p, 10);
            }
        }
        $s = ltrim(implode('', $r), '0');

        return $s === '' ? '0' : $s;
    }

    /** @return array{0: string, 1: int} quotient and remainder of a decimal string divided by a positive integer (below 9e17) */
    private static function divmod(string $n, int $d): array
    {
        $q = '';
        $r = 0;
        for ($i = 0, $l = strlen($n); $i < $l; $i++) {
            $r = $r * 10 + (int) $n[$i];
            $q .= intdiv($r, $d);
            $r %= $d;
        }
        $q = ltrim($q, '0');

        return [$q === '' ? '0' : $q, $r];
    }

    /**
     * Convert minor units of one currency into minor units of another with a stored rate. $inverse means the rate is quoted the other way round
     * (1 target = rate source). One rounding at the end, by the policy in $mode.
     */
    public static function convertCents(int $cents, int $minFrom, int $minTo, int $e8, bool $inverse, string $mode = 'half_up'): int
    {
        $neg = $cents < 0;
        $a = (string) abs($cents);
        if (! $inverse) {
            $num = self::mulDec($a, (string) $e8).str_repeat('0', $minTo);
            $den = 10 ** (8 + $minFrom);
        } else {
            $num = self::mulDec($a, '1'.str_repeat('0', 8 + $minTo));
            $den = $e8 * (10 ** $minFrom);
        }
        [$q, $r] = self::divmod($num, $den);
        if (strlen($q) > 18) {
            throw new ApiError('The converted amount is too large.', 'FX_OVERFLOW', 422);
        }
        $q = (int) $q;
        $twice = $r * 2;
        if ($mode === 'half_up' ? $twice >= $den : ($mode === 'half_even' ? ($twice > $den || ($twice === $den && $q % 2 === 1)) : false)) {
            $q++;
        }

        return $neg ? -$q : $q;
    }

    // ------------------------------------------------------------------ settings and currencies

    public static function reporting(): ?string
    {
        $c = Setting::get('reporting_currency');

        return $c ? strtoupper((string) $c) : null;
    }

    private function tz(): string
    {
        $tz = (string) (Setting::get('fx_timezone') ?: 'UTC');

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'UTC';
    }

    /** A time entered in the rate time zone, as UTC. */
    private function moment(mixed $v, string $field): Carbon
    {
        $s = trim((string) $v);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?$/', $s, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59) {
            $this->fail($field, 'Use a date and time like 2026-12-31 08:30.');
        }

        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), 0, $this->tz())->utc();
    }

    public function saveCurrency(User $by, array $in): Currency
    {
        $this->need($by, 'finance.manage');
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $code)) {
            $this->fail('code', 'Use the three-letter code, such as KES or USD.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        $symbol = trim((string) ($in['symbol'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $this->fail('name', 'Enter the currency name (up to 60 characters).');
        }
        if ($symbol === '' || mb_strlen($symbol) > 6) {
            $this->fail('symbol', 'Enter the symbol (up to 6 characters).');
        }
        $minor = $in['minor_units'] ?? null;
        if (! is_numeric($minor) || (int) $minor != $minor || (int) $minor < 0 || (int) $minor > 4) {
            $this->fail('minor_units', 'Decimal places must be a whole number from 0 to 4.');
        }
        $active = (bool) ($in['is_active'] ?? true);

        return DB::transaction(function () use ($by, $code, $name, $symbol, $minor, $active) {
            $cur = Currency::lockForUpdate()->find($code);
            if ($cur && (int) $cur->minor_units !== (int) $minor && (Sale::where('currency', $code)->exists() || FxRate::where('base', $code)->orWhere('quote', $code)->exists())) {
                $this->bad("$code is already used by sales or rates, so its decimal places cannot change.");
            }
            if ($cur && ! $active && self::reporting() === $code) {
                $this->bad("$code is the reporting currency. Choose another reporting currency first.");
            }
            $before = $cur?->only(['name', 'symbol', 'minor_units', 'is_active']);
            $cur = Currency::updateOrCreate(['code' => $code], ['name' => $name, 'symbol' => $symbol, 'minor_units' => (int) $minor, 'is_active' => $active]);
            Audit::record($before ? 'currency.update' : 'currency.create', 'currency', $code, $before, $cur->only(['name', 'symbol', 'minor_units', 'is_active']));

            return $cur;
        });
    }

    public function setReporting(User $by, string $code, ?string $reason): void
    {
        $this->need($by, 'finance.approve');
        $code = strtoupper(trim($code));
        $cur = Currency::find($code);
        if (! $cur || ! $cur->is_active) {
            $this->fail('code', 'Choose an active currency.');
        }
        $reason = trim((string) $reason);
        if ($reason === '') {
            $this->fail('reason', 'Say why the reporting currency changes. Sales already converted keep the currency they were converted into.');
        }
        $before = self::reporting();
        if ($before === $code) {
            $this->fail('code', "$code is already the reporting currency.");
        }
        Setting::put('reporting_currency', $code);
        Audit::record('fx.reporting_currency', 'setting', 'reporting_currency', ['value' => $before], ['value' => $code], $reason, null, $by->id);
    }

    public function saveSettings(User $by, array $in): void
    {
        $this->need($by, 'finance.approve');
        $mode = (string) ($in['fx_rounding'] ?? '');
        $kind = (string) ($in['fx_rate_kind'] ?? '');
        $pct = $in['fx_max_move_pct'] ?? null;
        $tz = (string) ($in['fx_timezone'] ?? '');
        isset(self::ROUNDING[$mode]) || $this->fail('fx_rounding', 'Choose a rounding rule.');
        isset(self::KINDS[$kind]) || $this->fail('fx_rate_kind', 'Choose which kind of rate sales use.');
        (is_numeric($pct) && (int) $pct == $pct && (int) $pct >= 1 && (int) $pct <= 100) || $this->fail('fx_max_move_pct', 'The largest unexplained move is a whole percentage from 1 to 100.');
        in_array($tz, timezone_identifiers_list(), true) || $this->fail('fx_timezone', 'Choose a time zone such as Africa/Nairobi.');
        $keys = ['fx_rounding' => $mode, 'fx_rate_kind' => $kind, 'fx_max_move_pct' => (int) $pct, 'fx_timezone' => $tz];
        $before = collect($keys)->mapWithKeys(fn ($v, $k) => [$k => Setting::get($k)])->all();
        foreach ($keys as $k => $v) {
            Setting::put($k, $v);
        }
        Audit::record('fx.settings', 'setting', 'fx', $before, $keys, 'Rounding and rate rules apply to sales converted from now on.', null, $by->id);
    }

    // ------------------------------------------------------------------ rates

    public function propose(User $by, string $base, string $quote, mixed $rate, string $kind, mixed $effective, mixed $expires, ?string $note, string $source = 'manual'): FxRate
    {
        $this->need($by, 'finance.manage');
        $base = strtoupper(trim($base));
        $quote = strtoupper(trim($quote));
        foreach (['base' => $base, 'quote' => $quote] as $f => $c) {
            $cur = Currency::find($c);
            if (! $cur || ! $cur->is_active) {
                $this->fail($f, "\"$c\" is not an active currency. Set it up first.");
            }
        }
        $base !== $quote || $this->fail('quote', 'The two currencies must differ.');
        isset(self::KINDS[$kind]) || $this->fail('kind', 'Choose reference, buy or sell.');
        $e8 = self::parseRate($rate);
        $from = $this->moment($effective, 'effective_at');
        if ($from->lt(now()->subDays(7)) || $from->gt(now()->addYear())) {
            $this->fail('effective_at', 'The rate must start within the last 7 days and the next year.');
        }
        $to = null;
        if (trim((string) $expires) !== '') {
            $to = $this->moment($expires, 'expires_at');
            $to->gt($from) || $this->fail('expires_at', 'The expiry must be after the start.');
        }
        $note = trim((string) $note);
        mb_strlen($note) <= 255 || $this->fail('note', 'The note is too long.');

        return DB::transaction(function () use ($by, $base, $quote, $e8, $kind, $from, $to, $note, $source) {
            if (FxRate::where(compact('base', 'quote', 'kind'))->whereIn('status', ['pending', 'approved'])->where('effective_at', $from)->exists()) {
                $this->fail('effective_at', "There is already a $base to $quote $kind rate starting then.");
            }
            $held = $this->rateAt($base, $quote, $from, $kind, true);
            if ($held && $held[0]->base === $base) {
                $old = (int) $held[0]->rate_e8;
                $pct = (int) (Setting::get('fx_max_move_pct') ?: 20);
                if (abs($e8 - $old) * 100 > $old * $pct && $note === '') {
                    $this->fail('note', "This is more than $pct% away from the current ".self::showRate($old).'. Add a note saying why.');
                }
            }
            $r = FxRate::create(['base' => $base, 'quote' => $quote, 'rate_e8' => $e8, 'kind' => $kind, 'source' => $source, 'effective_at' => $from, 'expires_at' => $to, 'status' => 'pending',
                'note' => $note ?: null, 'created_by' => $by->id]);
            Audit::record('fx.propose', 'fx_rate', $r->id, null, ['pair' => "$base/$quote", 'rate' => self::showRate($e8), 'kind' => $kind, 'effective_at' => $from->toIso8601String(), 'source' => $source], $note ?: null, null, $by->id);

            return $r;
        });
    }

    public function act(User $by, FxRate $rate, string $action, ?string $note = null): FxRate
    {
        $note = trim((string) $note);
        $action = in_array($action, ['approve', 'reject', 'withdraw'], true) ? $action : $this->bad('Unknown action.');
        $this->need($by, $action === 'withdraw' ? 'finance.manage' : 'finance.approve');

        return DB::transaction(function () use ($by, $rate, $action, $note) {
            $r = FxRate::lockForUpdate()->findOrFail($rate->id);
            $r->status === 'pending' || $this->bad("A {$r->status} rate cannot be changed.");
            $before = ['status' => $r->status];
            if ($action === 'approve') {
                if (Setting::needsSecond($by) && (int) $r->created_by === $by->id) {
                    throw new ApiError('Another person must approve a rate you entered.', 'SELF_APPROVAL', 403);
                }
                if (FxRate::where(['base' => $r->base, 'quote' => $r->quote, 'kind' => $r->kind, 'status' => 'approved'])->where('effective_at', $r->effective_at)->exists()) {
                    $this->bad('An approved rate for this pair already starts at that time.');
                }
                $r->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'decision_note' => $note ?: null]);
            } elseif ($action === 'reject') {
                $note !== '' || $this->fail('note', 'Say why the rate is rejected.');
                $r->update(['status' => 'rejected', 'decision_note' => mb_substr($note, 0, 255)]);
            } else {
                if ((int) $r->created_by !== $by->id && ! $by->allows('finance.approve')) {
                    throw new ApiError('Only the person who entered a rate, or an approver, can withdraw it.', 'FORBIDDEN', 403);
                }
                $r->update(['status' => 'withdrawn', 'decision_note' => $note ? mb_substr($note, 0, 255) : null]);
            }
            Audit::record('fx.'.$action, 'fx_rate', $r->id, $before, ['status' => $r->status, 'pair' => "{$r->base}/{$r->quote}", 'rate' => self::showRate((int) $r->rate_e8)], $note ?: null, null, $by->id);

            return $r;
        });
    }

    /** End an approved rate now or at a later time. It never reaches back to sales that already have their snapshot. */
    public function expire(User $by, FxRate $rate, mixed $at, ?string $reason): FxRate
    {
        $this->need($by, 'finance.approve');
        $reason = trim((string) $reason);
        $reason !== '' || $this->fail('reason', 'Say why the rate ends.');
        $when = $this->moment($at, 'expires_at');
        $when->gte(now()->startOfMinute()) || $this->fail('expires_at', 'A rate can only be ended from now on.');

        return DB::transaction(function () use ($by, $rate, $when, $reason) {
            $r = FxRate::lockForUpdate()->findOrFail($rate->id);
            $r->status === 'approved' || $this->bad('Only an approved rate can be ended.');
            $when->gt($r->effective_at) || $this->fail('expires_at', 'The end must be after the start.');
            $before = ['expires_at' => $r->expires_at?->toIso8601String()];
            $r->update(['expires_at' => $when]);
            Audit::record('fx.expire', 'fx_rate', $r->id, $before, ['expires_at' => $when->toIso8601String()], $reason);

            return $r;
        });
    }

    /** @return array{0: FxRate, 1: bool}|null the approved rate holding at a moment and whether it is quoted the other way round */
    public function rateAt(string $from, string $to, Carbon $at, ?string $kind = null, bool $directOnly = false): ?array
    {
        $kind ??= (string) (Setting::get('fx_rate_kind') ?: 'reference');
        $t = $at->copy()->utc()->format('Y-m-d H:i:s');
        $found = [];
        foreach ($directOnly ? [[$from, $to, false]] : [[$from, $to, false], [$to, $from, true]] as [$b, $q, $inv]) {
            $r = FxRate::where(['base' => $b, 'quote' => $q, 'kind' => $kind, 'status' => 'approved'])->where('effective_at', '<=', $t)
                ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $t))->orderByDesc('effective_at')->orderByDesc('id')->first();
            if ($r) {
                $found[] = [$r, $inv];
            }
        }
        usort($found, fn ($a, $b) => [$b[0]->effective_at->getTimestamp(), (int) $a[1]] <=> [$a[0]->effective_at->getTimestamp(), (int) $b[1]]);

        return $found[0] ?? null;
    }

    /** CSV: base, quote, rate, effective_at (optional kind, expires_at, note). Every row is checked; if any is wrong nothing is saved. */
    public function import(User $by, string $csv): array
    {
        $this->need($by, 'finance.manage');
        $h = fopen('php://temp', 'r+');
        fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($h);
        $cols = array_flip(array_map(fn ($c) => strtolower(trim((string) $c)), fgetcsv($h, 0, ',', '"', '') ?: []));
        if (! isset($cols['base'], $cols['quote'], $cols['rate'], $cols['effective_at'])) {
            $this->fail('file', 'The first row must name the columns: base, quote, rate, effective_at (and optionally kind, expires_at, note).');
        }
        $get = fn (array $r, string $c) => isset($cols[$c]) ? trim((string) ($r[$cols[$c]] ?? '')) : '';
        $rows = [];
        $errors = [];
        $seen = [];
        $n = 1;
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $n++;
            if (! array_filter($r, fn ($c) => trim((string) $c) !== '')) {
                continue;
            }
            if ($n > 1001) {
                $errors[] = ['row' => $n, 'message' => 'Too many rows (the limit is 1000).'];
                break;
            }
            $row = ['base' => $get($r, 'base'), 'quote' => $get($r, 'quote'), 'rate' => $get($r, 'rate'), 'kind' => $get($r, 'kind') ?: 'reference', 'effective_at' => $get($r, 'effective_at'), 'expires_at' => $get($r, 'expires_at'), 'note' => $get($r, 'note')];
            $key = strtoupper($row['base']).'/'.strtoupper($row['quote']).'/'.$row['kind'].'/'.$row['effective_at'];
            if (isset($seen[$key])) {
                $errors[] = ['row' => $n, 'message' => "Same pair, kind and start as row $seen[$key]."];
                continue;
            }
            $seen[$key] = $n;
            try {
                DB::transaction(function () use ($by, $row) {
                    $this->propose($by, $row['base'], $row['quote'], $row['rate'], $row['kind'], $row['effective_at'], $row['expires_at'], $row['note'], 'imported');
                    throw new FxDryRun;
                });
            } catch (FxDryRun) {
                $rows[] = $row;
            } catch (ValidationException $e) {
                $errors[] = ['row' => $n, 'message' => collect($e->errors())->flatten()->first()];
            }
        }
        fclose($h);
        if ($errors || ! $rows) {
            $errors || $errors[] = ['row' => 1, 'message' => 'The file has no rates.'];

            return ['created' => 0, 'errors' => $errors];
        }
        DB::transaction(function () use ($by, $rows) {
            foreach ($rows as $row) {
                $this->propose($by, $row['base'], $row['quote'], $row['rate'], $row['kind'], $row['effective_at'], $row['expires_at'], $row['note'], 'imported');
            }
        });

        return ['created' => count($rows), 'errors' => []];
    }

    public function csv(?string $base = null, ?string $quote = null): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['base', 'quote', 'rate', 'kind', 'effective_at', 'expires_at', 'status', 'source', 'note'], ',', '"', '');
        $tz = $this->tz();
        foreach (FxRate::when($base, fn ($q) => $q->where('base', $base))->when($quote, fn ($q) => $q->where('quote', $quote))->orderByDesc('effective_at')->limit(5000)->get() as $r) {
            fputcsv($f, [$r->base, $r->quote, self::showRate((int) $r->rate_e8), $r->kind, $r->effective_at->copy()->setTimezone($tz)->format('Y-m-d H:i'), $r->expires_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'), $r->status, $r->source, BookingService::safe($r->note)], ',', '"', '');
        }
        rewind($f);

        return stream_get_contents($f);
    }

    // ------------------------------------------------------------------ the sale snapshot

    private function minor(string $code): ?int
    {
        $c = Currency::find($code);

        return $c ? (int) $c->minor_units : null;
    }

    private function amounts(Sale $sale, int $e8, bool $inverse, string $mode): array
    {
        $a = $this->minor((string) $sale->fx_from);
        $b = $this->minor((string) $sale->fx_to);
        if ($a === null || $b === null) {
            return [null, null];
        }

        return [self::convertCents((int) $sale->total_cents, $a, $b, $e8, $inverse, $mode), self::convertCents((int) $sale->tax_cents, $a, $b, $e8, $inverse, $mode)];
    }

    /**
     * Convert a sale once. $pos is the till's own rate ({from, to, rate}), taken as the fact of the transaction when it matches the sale currency and the
     * reporting currency; otherwise the rate holding at closing time is used. Safe to call again on a repeated event: an existing snapshot is kept.
     */
    public function snapshot(Sale $sale, mixed $pos = null): void
    {
        $rep = self::reporting();
        $cur = strtoupper((string) $sale->currency);
        if (! $rep || $cur === '') {
            return;
        }
        if ($sale->fx_status && $sale->fx_from === $cur) {
            $this->refresh($sale);

            return;
        }
        $this->convertFresh($sale, $rep, $cur, $pos);
    }

    /** A repeated event may bring corrected totals; the stored rate and rounding are applied again, never a new rate. */
    private function refresh(Sale $sale): void
    {
        if ($sale->fx_status === 'same') {
            $sale->fill(['fx_total_cents' => $sale->total_cents, 'fx_tax_cents' => $sale->tax_cents])->save();
        } elseif (in_array($sale->fx_status, ['pos', 'bo'], true) && $sale->fx_rate_e8) {
            [$t, $x] = $this->amounts($sale, (int) $sale->fx_rate_e8, (bool) $sale->fx_inverse, (string) ($sale->fx_rounding ?: 'half_up'));
            $sale->fill(['fx_total_cents' => $t, 'fx_tax_cents' => $x])->save();
        }
    }

    private function convertFresh(Sale $sale, string $rep, string $cur, mixed $pos = null): void
    {
        $mode = (string) (Setting::get('fx_rounding') ?: 'half_up');
        $base = ['fx_from' => $cur, 'fx_to' => $rep, 'fx_rounding' => $mode, 'fx_at' => now(), 'fx_rate_id' => null, 'fx_rate_e8' => null, 'fx_inverse' => false, 'fx_total_cents' => null, 'fx_tax_cents' => null, 'fx_note' => null];
        if ($cur === $rep) {
            $sale->fill(array_merge($base, ['fx_status' => 'same', 'fx_rate_e8' => 100000000, 'fx_total_cents' => $sale->total_cents, 'fx_tax_cents' => $sale->tax_cents]))->save();

            return;
        }
        if ($this->minor($cur) === null || $this->minor($rep) === null) {
            $sale->fill(array_merge($base, ['fx_status' => 'missing', 'fx_note' => 'Currency '.($this->minor($cur) === null ? $cur : $rep).' is not set up.']))->save();

            return;
        }
        $at = $sale->closed_at ?? now();
        $bo = $this->rateAt($cur, $rep, $at);
        $note = null;
        if (is_array($pos) && strtoupper((string) ($pos['from'] ?? '')) === $cur && strtoupper((string) ($pos['to'] ?? '')) === $rep) {
            try {
                $e8 = self::parseRate($pos['rate'] ?? null);
                if ($bo && ! $bo[1] && abs($e8 - (int) $bo[0]->rate_e8) * 100 > (int) $bo[0]->rate_e8 * (int) (Setting::get('fx_max_move_pct') ?: 20)) {
                    $note = 'The till rate '.self::showRate($e8).' is far from the approved '.self::showRate((int) $bo[0]->rate_e8).'.';
                }
                $sale->fill(array_merge($base, ['fx_status' => 'pos', 'fx_rate_e8' => $e8, 'fx_note' => $note]));
                [$sale->fx_total_cents, $sale->fx_tax_cents] = $this->amounts($sale, $e8, false, $mode);
                $sale->save();

                return;
            } catch (ValidationException) {
                $note = 'The till sent a rate that could not be read; the approved rate was used.';
            }
        }
        if (! $bo) {
            $sale->fill(array_merge($base, ['fx_status' => 'missing', 'fx_note' => "No approved $cur to $rep rate at ".$at->copy()->utc()->format('Y-m-d H:i').' UTC.']))->save();

            return;
        }
        $sale->fill(array_merge($base, ['fx_status' => 'bo', 'fx_rate_id' => $bo[0]->id, 'fx_rate_e8' => $bo[0]->rate_e8, 'fx_inverse' => $bo[1], 'fx_note' => $note]));
        [$sale->fx_total_cents, $sale->fx_tax_cents] = $this->amounts($sale, (int) $bo[0]->rate_e8, $bo[1], $mode);
        $sale->save();
    }

    /** Convert sales that have no snapshot (missing a rate, or closed before a reporting currency was set). Explicit, bounded and audited. */
    public function resolveMissing(User $by, mixed $from, mixed $to, ?string $reason): array
    {
        $this->need($by, 'finance.manage');
        $rep = self::reporting() ?? $this->fail('reason', 'Choose the reporting currency first.');
        $reason = trim((string) $reason);
        $reason !== '' || $this->fail('reason', 'Say why these sales are being converted now.');
        $a = $this->day($from, 'from');
        $b = $this->day($to, 'to');
        $b >= $a || $this->fail('to', 'The end date is before the start.');
        Carbon::parse($a)->diffInDays(Carbon::parse($b)) <= 92 || $this->fail('to', 'Convert at most 92 days at a time.');
        $done = 0;
        $left = 0;
        $ids = Sale::visibleTo($by)->where(fn ($q) => $q->whereNull('fx_status')->orWhere('fx_status', 'missing'))->whereDate('business_date', '>=', $a)->whereDate('business_date', '<=', $b)->pluck('sales.id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $rep, &$done, &$left) {
                $s = Sale::lockForUpdate()->find($id);
                if (! $s || ($s->fx_status !== null && $s->fx_status !== 'missing')) {
                    return;
                }
                $this->convertFresh($s, $rep, strtoupper((string) $s->currency));
                $s->fx_status === 'missing' ? $left++ : $done++;
            });
        }
        Audit::record('fx.resolve', 'sale', null, null, ['from' => $a, 'to' => $b, 'converted' => $done, 'still_missing' => $left, 'reporting' => $rep], $reason);

        return ['converted' => $done, 'still_missing' => $left];
    }

    private function day(mixed $v, string $field): string
    {
        $s = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || ! checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))) {
            $this->fail($field, 'Use a date like 2026-12-31.');
        }

        return $s;
    }

    // ------------------------------------------------------------------ reports

    /** Sales without a usable rate, by currency. */
    public function missing(User $by): array
    {
        $q = fn () => Sale::visibleTo($by)->where('sales.status', 'closed');

        return [
            'missing' => $q()->where('fx_status', 'missing')->selectRaw('currency, count(*) n, min(closed_at) first_at, max(closed_at) last_at, sum(total_cents) total')->groupBy('currency')->get()->all(),
            'unconverted' => $q()->whereNull('fx_status')->count(),
        ];
    }

    /** Sales by site and currency with the amount in the reporting currency as snapshotted on each sale. */
    public function report(User $by, mixed $from, mixed $to, ?int $siteId = null): array
    {
        $a = $this->day($from, 'from');
        $b = $this->day($to, 'to');
        $rep = self::reporting();
        $rows = Sale::visibleTo($by)->where('sales.status', 'closed')->whereDate('business_date', '>=', $a)->whereDate('business_date', '<=', $b)->when($siteId, fn ($q) => $q->where('sales.site_id', $siteId))
            ->selectRaw("sales.site_id, currency, count(*) n, sum(total_cents) total, sum(case when fx_status in ('same','pos','bo') and fx_to = ? then fx_total_cents else 0 end) converted,
                sum(case when fx_status in ('same','pos','bo') and fx_to = ? then 1 else 0 end) n_converted, sum(case when fx_status = 'missing' then 1 else 0 end) n_missing,
                sum(case when fx_status is null then 1 else 0 end) n_none, sum(case when fx_status in ('same','pos','bo') and fx_to <> ? then 1 else 0 end) n_other", [(string) $rep, (string) $rep, (string) $rep])
            ->groupBy('sales.site_id', 'currency')->orderBy('sales.site_id')->orderBy('currency')->get();

        return ['reporting' => $rep, 'rows' => $rows, 'converted_total' => (int) $rows->sum('converted'), 'missing' => (int) $rows->sum('n_missing'), 'unconverted' => (int) $rows->sum('n_none')];
    }
}

/** Thrown to roll back a trial run of one imported row. */
final class FxDryRun extends \Exception {}
