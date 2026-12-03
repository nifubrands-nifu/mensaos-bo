<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArRecurring extends Model
{
    protected $table = 'ar_recurring';
    protected $guarded = [];





    protected function casts(): array
    {
        return ['lines' => 'array', 'next_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d'];
    }
}
