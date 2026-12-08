<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['sales_start' => 'datetime', 'sales_end' => 'datetime', 'used_at' => 'datetime', 'refunded_at' => 'datetime', 'is_active' => 'boolean', 'voucher_used_at' => 'datetime'];
    }

    /** A ticket of a voucher type is worth that voucher's value the moment it is made. */
    protected static function booted(): void
    {
        static::creating(function (Ticket $t) {
            if (! isset($t->attributes['voucher_cents']) && ($type = TicketType::find($t->ticket_type_id)) && $type->kind === 'voucher') {
                $t->voucher_cents = (int) $type->voucher_cents;
            }
        });
    }
}
