<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaitlistEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['notified_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
