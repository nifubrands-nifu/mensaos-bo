<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreBrand extends Model
{
    protected $guarded = [];

    protected $hidden = ['logo_data', 'hero_data'];

    protected function casts(): array
    {
        return ['published' => 'boolean'];
    }
}
