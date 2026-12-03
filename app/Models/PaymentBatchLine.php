<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentBatchLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }
}
