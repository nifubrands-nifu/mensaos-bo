<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WeatherDay extends Model
{
    protected $guarded = [];

    protected $casts = ['temp_max' => 'float', 'temp_min' => 'float', 'rain_mm' => 'float', 'wind_kph' => 'float', 'is_past' => 'boolean', 'fetched_at' => 'datetime'];

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
