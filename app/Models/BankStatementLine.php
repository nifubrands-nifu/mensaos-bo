<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankStatementLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['posted_on' => 'date:Y-m-d', 'resolved_at' => 'datetime'];
    }
}
