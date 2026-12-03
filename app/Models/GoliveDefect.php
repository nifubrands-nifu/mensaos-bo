<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoliveDefect extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }
}
