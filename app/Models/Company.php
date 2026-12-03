<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Company extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_home' => 'boolean', 'is_active' => 'boolean'];
    }
}
