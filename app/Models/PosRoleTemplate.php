<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosRoleTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'denied' => 'array', 'is_active' => 'boolean', 'is_system' => 'boolean'];
    }
}
