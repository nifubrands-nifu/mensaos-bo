<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventInvoice extends Model
{
    protected $table = 'event_invoices';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['lines' => 'array', 'invoice_date' => 'date:Y-m-d'];
    }
}
