<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Requisition extends Model
{
    protected $table = 'requisitions';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['needed_by' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function lines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(RequisitionLine::class);
    }
}
