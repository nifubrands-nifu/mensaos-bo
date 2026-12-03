<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveLedger extends Model
{
    protected $table = 'leave_ledger';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['days' => 'float', 'effective_on' => 'date:Y-m-d'];
    }
}
