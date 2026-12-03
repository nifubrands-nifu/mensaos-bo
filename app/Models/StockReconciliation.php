<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The variance case of one stock count (shortage, tolerance, excess). Not the ledger comparison: see LedgerStockReconciliation. */
class StockReconciliation extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    public function dispositions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(VarianceDisposition::class, 'stock_reconciliation_id');
    }
}
