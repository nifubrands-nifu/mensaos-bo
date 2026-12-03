<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosEvent extends Model
{
    public const CREATED_AT = 'received_at';

    public const UPDATED_AT = null;

    protected $fillable = ['site_id', 'event_id', 'type', 'terminal_code', 'occurred_at', 'payload', 'status', 'error'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'occurred_at' => 'datetime'];
    }
}
