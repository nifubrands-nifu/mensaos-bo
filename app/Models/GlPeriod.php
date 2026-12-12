<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GlPeriod extends Model
{
    protected $table = 'gl_periods';
    protected $guarded = [];

    protected $casts = ['changed_at' => 'datetime'];
}
