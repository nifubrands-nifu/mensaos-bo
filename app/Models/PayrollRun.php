<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'issues' => 'array', 'calculated_at' => 'datetime', 'approved_at' => 'datetime', 'paid_at' => 'datetime'];
    }
}
