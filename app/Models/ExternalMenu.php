<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalMenu extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['auto' => 'boolean', 'is_active' => 'boolean', 'items' => 'array'];
    }
}
