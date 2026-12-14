<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ForecastSnapshot extends Model
{
    protected $guarded = [];

    protected $casts = ['weather_pct' => 'float', 'learn_sales_pct' => 'float', 'learn_covers_pct' => 'float'];

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
