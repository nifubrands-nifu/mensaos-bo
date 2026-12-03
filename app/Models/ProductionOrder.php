<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['voided_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(ProductionLine::class)->orderBy('id');
    }

    public function waste()
    {
        return $this->hasMany(ProductionWaste::class)->orderBy('id');
    }

    public function getNumberAttribute(): string
    {
        return 'PRD-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
