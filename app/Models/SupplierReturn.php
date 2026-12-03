<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierReturn extends Model
{
    protected $guarded = [];

    public function lines()
    {
        return $this->hasMany(SupplierReturnLine::class)->orderBy('id');
    }
}
