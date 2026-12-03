<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Storage;
use App\Models\ToleranceAck;
use App\Models\ToleranceRule;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * How much loss a storage may have before it is a problem. A rule allows a percentage of what was used, a percentage of what was bought, or a fixed
 * amount, for a month. The allowance is cumulative: small losses count against it all month. Loss beyond it is amber up to a multiple of the allowance and red beyond that.
 */
class ToleranceService
{
    public const BASES = ['usage_pct' => '% of usage', 'purchase_pct' => '% of purchases', 'value_cap' => 'Fixed amount per month'];

    private function need(User $u, int $siteId): void
    {
        if (! $u->allows('stock.tolerance') || ! $u->canSeeSite($siteId)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    public function save(User $by, ?ToleranceRule $r, array $in): ToleranceRule
    {
        $siteId = (int) ($r?->site_id ?? $in['site_id'] ?? 0);
        $this->need($by, $siteId);
        $scope = (string) ($in['scope'] ?? 'site');
        in_array($scope, ['site', 'storage'], true) || $this->fail('scope', 'Choose a storage or the whole site.');
        $storageId = $scope === 'storage' ? (int) ($in['storage_id'] ?? 0) : null;
        if ($scope === 'storage' && ! Storage::where('id', $storageId)->where('site_id', $siteId)->exists()) {
            $this->fail('storage_id', 'Choose a storage of this site.');
        }
        $basis = (string) ($in['basis'] ?? '');
        isset(self::BASES[$basis]) || $this->fail('basis', 'Choose how the allowance is worked out.');
        $allowed = $in['allowed'] ?? '';
        (is_numeric($allowed) && (float) $allowed >= 0) || $this->fail('allowed', 'Enter the allowance.');
        $multiple = is_numeric($in['amber_multiple'] ?? null) ? max(1, (float) $in['amber_multiple']) : 2;
        $from = (string) ($in['effective_from'] ?? now()->toDateString());
        strtotime($from) !== false || $this->fail('effective_from', 'Enter a date.');
        $name = trim((string) ($in['name'] ?? ''));
        $name !== '' || $this->fail('name', 'Name the rule.');
        $data = ['name' => mb_substr($name, 0, 80), 'scope' => $scope, 'site_id' => $siteId, 'storage_id' => $storageId, 'basis' => $basis, 'allowed' => round((float) $allowed, 3), 'amber_multiple' => $multiple, 'effective_from' => $from, 'is_active' => ! array_key_exists('is_active', $in) || (bool) $in['is_active'], 'approved_by' => $by->id];

        return DB::transaction(function () use ($by, $r, $data) {
            $r ? $r->update($data) : $r = ToleranceRule::create($data);
            Audit::record($r->wasRecentlyCreated ? 'tolerance.create' : 'tolerance.update', 'tolerance_rule', $r->id, null, $data, null, $r->site_id);

            return $r;
        });
    }

    /** Record that a person has been told the rule. A charge-back to someone who has not is refused. */
    public function acknowledge(User $by, ToleranceRule $r, int $employeeId): ToleranceAck
    {
        $this->need($by, $r->site_id);
        Employee::findOrFail($employeeId);

        return ToleranceAck::updateOrCreate(['tolerance_rule_id' => $r->id, 'employee_id' => $employeeId], ['acknowledged_at' => now(), 'recorded_by' => $by->id]);
    }

    public function acknowledged(ToleranceRule $r, int $employeeId): bool
    {
        return ToleranceAck::where('tolerance_rule_id', $r->id)->where('employee_id', $employeeId)->exists();
    }

    /** The rule that applies to a storage on a date: its own, else the site's. */
    public function ruleFor(int $siteId, ?int $storageId, string $date): ?ToleranceRule
    {
        $q = ToleranceRule::where('site_id', $siteId)->where('is_active', true)->where('effective_from', '<=', $date)->orderByDesc('effective_from')->orderByDesc('id');

        return (clone $q)->where('scope', 'storage')->where('storage_id', $storageId)->first() ?? (clone $q)->where('scope', 'site')->first();
    }

    /**
     * What the rule allows for the month of $date, what has already been used by earlier approved counts, and what is left.
     *
     * @return array{limit: int, used: int, room: int}
     */
    public function allowance(ToleranceRule $r, int $storageId, string $date, ?int $exceptCountId = null): array
    {
        $from = date('Y-m-01', strtotime($date));
        $to = date('Y-m-d 23:59:59', strtotime($date));
        $value = fn ($q) => (int) round((float) $q->selectRaw('coalesce(sum(abs(qty) * coalesce(unit_cost_cents, 0)), 0) as v')->value('v'));
        $ledger = fn () => DB::table('stock_ledger')->where('storage_id', $storageId)->where('created_at', '>=', $from)->where('created_at', '<=', $to);
        $limit = match ($r->basis) {
            'usage_pct' => (int) round($value($ledger()->where('qty', '<', 0)->where(fn ($w) => $w->whereIn('type', ['sale', 'waste'])->orWhere('type', 'like', 'production%'))) * (float) $r->allowed / 100),
            'purchase_pct' => (int) round($value($ledger()->where('qty', '>', 0)->whereIn('type', ['receipt', 'transfer_in'])) * (float) $r->allowed / 100),
            default => (int) round((float) $r->allowed * 100),
        };
        $used = (int) DB::table('stock_reconciliations as x')->join('stock_counts as c', 'c.id', '=', 'x.stock_count_id')->where('x.storage_id', $storageId)->where('c.status', 'approved')
            ->where('x.created_at', '>=', $from)->where('x.created_at', '<=', $to)->when($exceptCountId, fn ($q) => $q->where('x.stock_count_id', '!=', $exceptCountId))->sum('x.allowed_cents');

        return ['limit' => $limit, 'used' => $used, 'room' => max(0, $limit - $used)];
    }

    /** green: within the allowance; amber: over it by up to the multiple; red: beyond. */
    public function band(?ToleranceRule $r, int $loss, int $limit, int $excess): string
    {
        if ($excess <= 0) {
            return 'green';
        }
        if (! $r || $limit <= 0) {
            return $r ? 'red' : 'amber';
        }

        return $loss <= $limit * (float) $r->amber_multiple ? 'amber' : 'red';
    }
}
