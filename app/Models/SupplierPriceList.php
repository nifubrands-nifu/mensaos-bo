<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierPriceList extends Model
{
    protected $table = 'supplier_price_lists';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'approved_at' => 'datetime'];
    }

    public function lines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SupplierPriceListLine::class, 'supplier_price_list_id');
    }
}
