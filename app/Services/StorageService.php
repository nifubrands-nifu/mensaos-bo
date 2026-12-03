<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\StockBalance;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Storages: where stock is kept and accounted. Every site has a default one; stock lives in a storage, not just at a site. */
class StorageService
{
    public const KINDS = ['store' => 'Store', 'kitchen' => 'Kitchen', 'bar' => 'Bar', 'other' => 'Other'];
    public const PURPOSES = ['cost' => 'Cost centre (purchases and transfers, no sales)', 'revenue' => 'Revenue centre (sells)'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, int $siteId): void
    {
        if (! $u->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    public function save(User $by, ?Storage $s, array $in): Storage
    {
        $siteId = $s?->site_id ?? (int) ($in['site_id'] ?? 0);
        \App\Models\Site::whereKey($siteId)->exists() || $this->fail('site_id', 'Choose a site.');
        $this->need($by, $siteId);
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9_-]{1,20}$/', $code)) {
            $this->fail('code', 'The code is letters, digits, - or _ (up to 20).');
        }
        if (Storage::where('site_id', $siteId)->where('code', $code)->when($s, fn ($q) => $q->where('id', '!=', $s->id))->exists()) {
            $this->fail('code', 'That code is already used at this site.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->fail('name', 'Enter a name.');
        }
        if (! isset(self::KINDS[$in['kind'] ?? ''])) {
            $this->fail('kind', 'Choose a kind.');
        }
        $purpose = (string) ($in['purpose'] ?? ($s?->purpose ?? 'cost'));
        if (! isset(self::PURPOSES[$purpose])) {
            $this->fail('purpose', 'Choose cost centre or revenue centre.');
        }
        $terms = collect(explode(',', (string) ($in['sale_terminals'] ?? '')))->map(fn ($c) => trim($c))->filter()->unique()->implode(', ');
        $cats = collect(explode(',', (string) ($in['production_places'] ?? '')))->map(fn ($c) => trim($c))->filter()->unique()->implode(', ');
        $active = ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN);
        $default = filter_var($in['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($purpose === 'revenue' && $default) {
            $this->fail('is_default', 'The default storage receives purchases, so it must be a cost centre.');
        }

        return DB::transaction(function () use ($by, $s, $siteId, $code, $name, $in, $active, $default, $purpose, $cats, $terms) {
            if ($s) {
                $s = Storage::lockForUpdate()->findOrFail($s->id);
                if ($purpose === 'revenue' && $s->is_default && ! $default) {
                    $this->fail('purpose', 'The default storage receives purchases, so it must be a cost centre. Make another storage the default first.');
                }
                if ($purpose !== $s->purpose && StockBalance::where('storage_id', $s->id)->where('qty', '!=', 0)->exists()) {
                    throw new ApiError('This storage holds stock. Move or count it out before changing between cost and revenue.', 'HAS_STOCK', 409);
                }
                if (! $active && $s->is_default) {
                    $this->fail('is_active', 'The default storage cannot be switched off. Make another one the default first.');
                }
                if (! $active && StockBalance::where('storage_id', $s->id)->where('qty', '!=', 0)->exists()) {
                    throw new ApiError('This storage still holds stock. Move it out first.', 'HAS_STOCK', 409);
                }
            }
            $data = ['site_id' => $siteId, 'code' => $code, 'name' => $name, 'kind' => $in['kind'], 'purpose' => $purpose, 'production_places' => $purpose === 'revenue' && $cats !== '' ? mb_substr($cats, 0, 500) : null, 'sale_terminals' => $purpose === 'revenue' && $terms !== '' ? mb_substr($terms, 0, 500) : null, 'is_active' => $active, 'description' => trim((string) ($in['description'] ?? '')) ?: null];
            if ($default && $active) {
                Storage::where('site_id', $siteId)->update(['is_default' => false]);
                $data['is_default'] = true;
            } elseif (! $s && ! Storage::where('site_id', $siteId)->where('is_default', true)->exists()) {
                $data['is_default'] = true;
            }
            $before = $s?->only(array_keys($data));
            $s = $s ? tap($s)->update($data) : Storage::create($data);
            Audit::record($before ? 'storage.update' : 'storage.create', 'storage', $s->id, $before, $data, null, $siteId);

            return $s;
        });
    }

    public function addResponsible(User $by, Storage $s, int $employeeId): void
    {
        $this->need($by, $s->site_id);
        Employee::whereKey($employeeId)->exists() || $this->fail('employee_id', 'Choose an employee.');
        DB::table('storage_responsibles')->updateOrInsert(['storage_id' => $s->id, 'employee_id' => $employeeId], []);
        Audit::record('storage.responsible_add', 'storage', $s->id, null, ['employee' => $employeeId], null, $s->site_id);
    }

    public function removeResponsible(User $by, Storage $s, int $employeeId): void
    {
        $this->need($by, $s->site_id);
        DB::table('storage_responsibles')->where('storage_id', $s->id)->where('employee_id', $employeeId)->delete();
        Audit::record('storage.responsible_remove', 'storage', $s->id, null, ['employee' => $employeeId], null, $s->site_id);
    }
}
