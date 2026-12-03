<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventQuote extends Model
{
    protected $table = 'event_quotes';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['lines' => 'array', 'valid_until' => 'date:Y-m-d', 'accepted_at' => 'datetime'];
    }
}
