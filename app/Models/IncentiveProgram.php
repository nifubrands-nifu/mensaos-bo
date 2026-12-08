<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncentiveProgram extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'once' => 'boolean', 'progressive' => 'boolean', 'restrictions' => 'array', 'tiers' => 'array', 'rules' => 'array', 'designations' => 'array', 'employees' => 'array',
            'starts_on' => 'date', 'ends_on' => 'date', 'fixed_percent' => 'float'];
    }
}
