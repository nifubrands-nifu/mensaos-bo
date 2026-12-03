<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HouseEntry extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'pos_entry_id', 'type', 'account_code', 'account_name', 'kind', 'employee', 'amount_cents', 'pos_order_id', 'method', 'note', 'pos_shift_id', 'occurred_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
