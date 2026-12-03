<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustodyPeriod extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
