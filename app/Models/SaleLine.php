<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_id', 'site_id', 'name', 'sku', 'category', 'size', 'qty', 'unit_cents', 'total_cents', 'modifiers', 'production_place', 'chef', 'prep_seconds'];

    protected function casts(): array
    {
        return ['modifiers' => 'array'];
    }
}
