<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalePayment extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'pos_payment_id', 'pos_order_id', 'method', 'tender_label', 'amount_cents', 'refunded_cents', 'pos_shift_id', 'paid_at', 'reference'];

    protected function casts(): array
    {
        return ['paid_at' => 'datetime'];
    }
}
