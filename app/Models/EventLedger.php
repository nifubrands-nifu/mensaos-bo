<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventLedger extends Model
{
    protected $table = 'event_ledger';
    protected $guarded = [];
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [];
    }
}
