<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesReceipt extends Model
{
    protected $table = 'sales_receipts';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d'];
    }
}
