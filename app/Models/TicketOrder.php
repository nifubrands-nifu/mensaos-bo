<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['sales_start' => 'datetime', 'sales_end' => 'datetime', 'used_at' => 'datetime', 'refunded_at' => 'datetime', 'expires_at' => 'datetime', 'paid_at' => 'datetime', 'is_active' => 'boolean'];
    }
}
