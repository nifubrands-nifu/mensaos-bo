<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnlineOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['customer' => 'array', 'address' => 'array', 'lines' => 'array', 'loyalty' => 'array', 'as_tab' => 'boolean', 'promised_at' => 'datetime', 'pos_pulled_at' => 'datetime'];
    }

    public function website()
    {
        return $this->belongsTo(Website::class);
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
