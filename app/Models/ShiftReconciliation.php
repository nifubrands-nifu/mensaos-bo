<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShiftReconciliation extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'till_reverse' => 'boolean'];
    }
}
