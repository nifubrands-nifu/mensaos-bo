<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveType extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_paid' => 'boolean', 'allow_negative' => 'boolean', 'is_active' => 'boolean', 'annual_days' => 'float'];
    }
}
