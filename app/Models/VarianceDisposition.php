<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VarianceDisposition extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'acknowledged_at' => 'datetime', 'dispute_until' => 'date:Y-m-d'];
    }
}
