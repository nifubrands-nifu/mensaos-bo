<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyCampaign extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['definition' => 'array', 'site_ids' => 'array', 'exclusive' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }
}
