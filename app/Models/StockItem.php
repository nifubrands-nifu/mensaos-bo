<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ["is_active" => "boolean", "reorder_level" => "float", "fixed_price" => "boolean", "sold_by_weight" => "boolean", "allergen_ids" => "array", "tag_ids" => "array", "markup_pct" => "float", "unit_weight_kg" => "float", "density_kg_l" => "float", "cold_loss_pct" => "float", "heat_loss_pct" => "float", "nutrition" => "array"];
    }
}
