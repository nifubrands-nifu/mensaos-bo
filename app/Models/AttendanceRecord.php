<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceRecord extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['clock_in_at' => 'datetime', 'clock_out_at' => 'datetime', 'orig_in_at' => 'datetime', 'orig_out_at' => 'datetime', 'voided_at' => 'datetime', 'is_corrected' => 'boolean'];
    }
}
