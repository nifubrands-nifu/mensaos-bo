<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Site extends Model
{
    protected $fillable = ['code', 'name', 'timezone', 'currency', 'company_id', 'is_active', 'token_hash', 'token_hint', 'last_seen_at', 'active_version', 'app_version', 'primary_epoch', 'force_sync_requested_at', 'chain_id', 'latitude', 'longitude'];

    protected $hidden = ['token_hash'];

    protected static function booted(): void
    {
        // A new site gets the storages sales deduct from, so stock moves from its first sale.
        static::created(function (self $site) {
            \App\Services\SiteStorages::ensure($site);
            if (config('backoffice.demo_stock')) {
                try {
                    $o = \App\Models\User::where('role', 'owner')->orderBy('id')->first();
                    $o && app(\Database\Seeders\StarterInventorySeeder::class)->stockSite($o, $site);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'last_seen_at' => 'datetime', 'force_sync_requested_at' => 'datetime'];
    }

    public function terminals(): HasMany
    {
        return $this->hasMany(Terminal::class);
    }

    /** Only the sites this user may see. */
    public function scopeVisibleTo(Builder $q, User $u): Builder
    {
        $ids = $u->siteIds();

        return $ids === null ? $q : $q->whereIn('sites.id', $ids);
    }

    /** Makes a new token, stores its hash, returns the token (shown once, never stored). */
    public function issueToken(): string
    {
        $token = 'bo_'.Str::random(40);
        $this->forceFill(['token_hash' => hash('sha256', $token), 'token_hint' => substr($token, -4)])->save();

        return $token;
    }

    public static function byToken(string $token): ?self
    {
        return self::where('token_hash', hash('sha256', $token))->first();
    }

    public function isStale(): bool
    {
        return ! $this->last_seen_at || $this->last_seen_at->lt(now()->subMinutes((int) config('backoffice.stale_after_minutes', 15)));
    }
}
