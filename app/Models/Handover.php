<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Handover extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['outgoing_ids' => 'array', 'incoming_ids' => 'array', 'signed_at' => 'datetime'];
    }
}
