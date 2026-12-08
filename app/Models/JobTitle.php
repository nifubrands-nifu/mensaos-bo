<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobTitle extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['pos_menu' => 'array', 'is_active' => 'boolean'];
    }
}
