<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $fillable = ['name', 'email', 'password', 'role', 'all_sites', 'is_active', 'username', 'bo_access', 'pos_access', 'pos_login', 'pos_pin_hash', 'pos_pin_lookup', 'pos_role_template_id', 'department_id'];

    protected $hidden = ['password', 'remember_token', 'pos_pin_hash', 'pos_pin_lookup'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'all_sites' => 'boolean', 'is_active' => 'boolean', 'bo_access' => 'boolean', 'pos_access' => 'boolean', 'pos_login' => 'boolean'];
    }

    public function extraDesignations()
    {
        return $this->hasMany(UserDesignation::class);
    }

    public function isOwner(): bool
    {
        return (bool) \App\Services\Access\AccessEngine::resolve($this)['owner'];
    }

    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class);
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return \App\Services\Access\AccessEngine::effective($this);
    }

    /** Does the access system let this person do it (optionally at one site)? See AccessEngine for the order of rules. */
    public function allows(string $permission, ?int $siteId = null): bool
    {
        return \App\Services\Access\AccessEngine::allows($this, $permission, $siteId);
    }

    /** @return list<int>|null null = every site */
    public function siteIds(): ?array
    {
        return $this->all_sites || $this->isOwner() ? null : $this->sites()->pluck('sites.id')->map(fn ($i) => (int) $i)->all();
    }

    public function canSeeSite(int $siteId): bool
    {
        $ids = $this->siteIds();

        return $ids === null || in_array($siteId, $ids, true);
    }
}
