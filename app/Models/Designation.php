<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Designation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_protected' => 'boolean', 'is_active' => 'boolean'];
    }

    public function grants(): HasMany
    {
        return $this->hasMany(DesignationPermission::class);
    }

    /** People whose main role (users.role) is this designation. */
    public function primaryUsers()
    {
        return User::where('role', $this->code);
    }
}
