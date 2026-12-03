<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierPriceListLine extends Model
{
    protected $table = 'supplier_price_list_lines';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['min_qty' => 'float'];
    }
}
