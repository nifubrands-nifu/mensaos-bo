<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyRule extends Model
{
    protected $table = 'loyalty_rules';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['tiers' => 'array', 'exclude_methods' => 'array', 'effective_from' => 'date:Y-m-d'];
    }
}
