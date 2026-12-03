<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ToleranceRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'effective_from' => 'date:Y-m-d'];
    }
}
