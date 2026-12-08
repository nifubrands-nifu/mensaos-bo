<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncentiveAccrual extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['payable' => 'boolean', 'business_date' => 'date', 'qty' => 'float'];
    }
}
