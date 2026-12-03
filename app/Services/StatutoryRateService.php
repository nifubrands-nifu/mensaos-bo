<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\StatutoryRate;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The dated rate tables for PAYE, NSSF, SHIF and the housing levy.
 *
 * Nothing is built in: you enter each rule with the date it takes effect and where the figures come from, a second person approves it, and from
 * then on that version never changes (a new rule is a new version). A payroll uses the latest approved version in effect on the last day of its
 * period, and each payslip keeps a copy of exactly what it used. Amounts are entered per month in currency units and stored in cents.
 */
class StatutoryRateService
{
    public const KINDS = ['paye' => 'PAYE (income tax)', 'nssf' => 'NSSF (pension)', 'shif' => 'SHIF (health insurance)', 'housing_levy' => 'Affordable housing levy'];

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

    private function cents(mixed $v, string $field, bool $blankOk = false): ?int
    {
        if (($v ?? '') === '') {
            $blankOk || $this->fail($field, 'Enter an amount.');

            return null;
        }
        if (! is_numeric($v) || (float) $v < 0 || (float) $v > 1000000000) {
            $this->fail($field, 'Enter an amount of zero or more.');
        }

        return (int) round((float) $v * 100);
    }

    private function pct(mixed $v, string $field): float
    {
        if (! is_numeric($v) || (float) $v < 0 || (float) $v > 100) {
            $this->fail($field, 'Enter a percentage from 0 to 100.');
        }

        return round((float) $v, 4);
    }

    /** One band per line: "limit,rate" (cumulative monthly limit, percent); the last line has no limit: ",rate". */
    public function parseBands(string $text): array
    {
        $lines = array_values(array_filter(preg_split('/\R/', trim($text)), fn ($l) => trim($l) !== ''));
        if (! $lines) {
            $this->fail('bands', 'Enter at least one band.');
        }
        $bands = [];
        $prev = 0;
        foreach ($lines as $i => $l) {
            [$lim, $rate] = array_pad(array_map('trim', explode(',', $l, 2)), 2, '');
            $last = $i === count($lines) - 1;
            $limit = $lim === '' || strtolower($lim) === 'rest' ? null : $this->cents($lim, 'bands');
            if ($limit === null && ! $last) {
                $this->fail('bands', 'Only the last band can have no limit.');
            }
            if ($limit !== null && $last) {
                $this->fail('bands', 'The last band must have no limit (leave the limit empty).');
            }
            if ($limit !== null && $limit <= $prev) {
                $this->fail('bands', 'Band limits must go up from line to line.');
            }
            $bands[] = ['up_to_cents' => $limit, 'rate_pct' => $this->pct($rate, 'bands')];
            $prev = $limit ?? $prev;
        }

        return $bands;
    }

    public function bandsText(array $bands): string
    {
        return implode("\n", array_map(fn ($b) => ($b['up_to_cents'] === null ? '' : rtrim(rtrim(number_format($b['up_to_cents'] / 100, 2, '.', ''), '0'), '.')).','.$b['rate_pct'], $bands));
    }

    /** @return array<string, mixed> */
    public function build(string $kind, array $in): array
    {
        $bool = fn ($k) => filter_var($in[$k] ?? false, FILTER_VALIDATE_BOOLEAN);

        return match ($kind) {
            'paye' => ['bands' => $this->parseBands((string) ($in['bands'] ?? '')), 'personal_relief_cents' => $this->cents($in['personal_relief'] ?? 0, 'personal_relief'),
                'insurance_relief_rate_pct' => $this->pct($in['insurance_relief_rate_pct'] ?? 0, 'insurance_relief_rate_pct'), 'insurance_relief_cap_cents' => $this->cents($in['insurance_relief_cap'] ?? 0, 'insurance_relief_cap'),
                'deduct_nssf' => $bool('deduct_nssf'), 'deduct_shif' => $bool('deduct_shif'), 'deduct_housing_levy' => $bool('deduct_housing_levy')],
            'nssf' => ['employee_rate_pct' => $this->pct($in['employee_rate_pct'] ?? '', 'employee_rate_pct'), 'employer_rate_pct' => $this->pct($in['employer_rate_pct'] ?? '', 'employer_rate_pct'),
                'upper_limit_cents' => $this->cents($in['upper_limit'] ?? '', 'upper_limit', true)],
            'shif' => ['rate_pct' => $this->pct($in['rate_pct'] ?? '', 'rate_pct'), 'min_cents' => $this->cents($in['min_amount'] ?? 0, 'min_amount'), 'max_cents' => $this->cents($in['max_amount'] ?? '', 'max_amount', true)],
            'housing_levy' => ['employee_rate_pct' => $this->pct($in['employee_rate_pct'] ?? '', 'employee_rate_pct'), 'employer_rate_pct' => $this->pct($in['employer_rate_pct'] ?? '', 'employer_rate_pct'), 'cap_cents' => $this->cents($in['cap_amount'] ?? '', 'cap_amount', true)],
            default => $this->fail('kind', 'Choose a rate table.'),
        };
    }

    public function save(User $by, ?StatutoryRate $r, string $kind, mixed $from, array $in, string $source): StatutoryRate
    {
        $this->need($by, 'payroll.manage');
        $from = trim((string) $from);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4))) {
            $this->fail('effective_from', 'The effective date looks like 2026-07-01.');
        }
        $source = trim($source);
        if ($source === '' || mb_strlen($source) > 255) {
            $this->fail('source', 'Say where these figures come from (act, notice or circular).');
        }
        $params = $this->build($kind, $in);

        return DB::transaction(function () use ($by, $r, $kind, $from, $params, $source) {
            if ($r) {
                $r = StatutoryRate::lockForUpdate()->findOrFail($r->id);
                if ($r->status !== 'draft') {
                    throw new ApiError('An approved rate never changes. Add a new version instead.', 'BAD_STATE', 409);
                }
                $kind = $r->kind;
            }
            $before = $r?->only(['effective_from', 'params', 'source']);
            $data = ['kind' => $kind, 'effective_from' => $from, 'params' => $params, 'source' => $source];
            $r = $r ? tap($r)->update($data) : StatutoryRate::create($data + ['status' => 'draft', 'created_by' => $by->id]);
            Audit::record($before ? 'rate.update' : 'rate.create', 'statutory_rate', $r->id, $before, $data);

            return $r;
        });
    }

    public function deleteDraft(User $by, StatutoryRate $r): void
    {
        $this->need($by, 'payroll.manage');
        DB::transaction(function () use ($by, $r) {
            $r = StatutoryRate::lockForUpdate()->findOrFail($r->id);
            if ($r->status !== 'draft') {
                throw new ApiError('Only a draft can be deleted.', 'BAD_STATE', 409);
            }
            Audit::record('rate.delete', 'statutory_rate', $r->id, ['kind' => $r->kind, 'effective_from' => $r->effective_from->format('Y-m-d')]);
            $r->delete();
        });
    }

    public function approve(User $by, StatutoryRate $r): StatutoryRate
    {
        $this->need($by, 'payroll.approve');

        return DB::transaction(function () use ($by, $r) {
            $r = StatutoryRate::lockForUpdate()->findOrFail($r->id);
            if ($r->status !== 'draft') {
                throw new ApiError('That rate is already approved.', 'BAD_STATE', 409);
            }
            if (Setting::needsSecond($by) && $r->created_by === $by->id) {
                throw new ApiError('Someone else must approve a rate you entered.', 'SELF_APPROVAL', 403);
            }
            if (StatutoryRate::where('kind', $r->kind)->where('status', 'approved')->where('effective_from', $r->effective_from->format('Y-m-d'))->exists()) {
                throw new ApiError('A version for that date is already approved; use a later date for the new one.', 'BAD_STATE', 409);
            }
            $r->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
            Audit::record('rate.approve', 'statutory_rate', $r->id, ['status' => 'draft'], ['status' => 'approved', 'kind' => $r->kind, 'effective_from' => $r->effective_from->format('Y-m-d')]);

            return $r;
        });
    }

    /** The version in force on a date: the latest approved one that started on or before it. */
    public function resolve(string $kind, string $date): ?StatutoryRate
    {
        return StatutoryRate::where('kind', $kind)->where('status', 'approved')->where('effective_from', '<=', $date)->orderByDesc('effective_from')->orderByDesc('id')->first();
    }

    /** @return array<string, StatutoryRate> all four, or an ApiError naming what is missing */
    public function allFor(string $date): array
    {
        $out = [];
        $missing = [];
        foreach (array_keys(self::KINDS) as $k) {
            ($r = $this->resolve($k, $date)) ? $out[$k] = $r : $missing[] = self::KINDS[$k];
        }
        if ($missing) {
            throw new ApiError("No approved rate in force on $date for: ".implode(', ', $missing).'. Add and approve them under Payroll, Statutory rates.', 'RATES_MISSING', 422);
        }

        return $out;
    }
}
