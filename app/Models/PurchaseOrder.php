<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["approved_at" => "datetime", "expected_date" => "date"];
    }

    public function lines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class);
    }

    public function site(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function supplier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function totalCents(): int
    {
        return (int) $this->lines->sum(fn ($l) => $l->standard_unit_cost_cents !== null ? round((float) $l->qty * $l->standard_unit_cost_cents) - (int) $l->discount_cents : round((float) $l->qty * $l->unit_cost_cents));
    }
}
