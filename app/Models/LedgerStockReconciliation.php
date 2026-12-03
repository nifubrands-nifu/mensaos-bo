<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A signed comparison of the stock records with the inventory accounts of the ledger. */
class LedgerStockReconciliation extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['as_at' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }
}
