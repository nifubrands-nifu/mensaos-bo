<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only stock movement. */
class StockLedger extends Model
{
    public const UPDATED_AT = null;

    protected $table = "stock_ledger";

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $row) => \App\Services\CostingService::prepare($row));
        static::created(function (self $row) {
            \App\Services\CostingService::apply($row);
            \App\Services\BatchService::onLedger($row);
            \App\Services\RecipeCostingService::onLedger($row);
        });
    }

    protected function casts(): array
    {
        return ["qty" => "float"];
    }
}
