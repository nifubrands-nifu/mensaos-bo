<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionWaste extends Model
{
    public $timestamps = false;

    protected $table = 'production_waste';

    protected $guarded = [];
}
