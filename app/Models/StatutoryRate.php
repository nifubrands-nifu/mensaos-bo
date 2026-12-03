<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StatutoryRate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['params' => 'array', 'effective_from' => 'date:Y-m-d', 'approved_at' => 'datetime'];
    }
}
