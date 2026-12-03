<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustodyPeriodCustodian extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['from_at' => 'datetime', 'to_at' => 'datetime'];
    }
}
