<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WriteOff extends Model
{
    protected $guarded = [];

    public function lines()
    {
        return $this->hasMany(WriteOffLine::class)->orderBy('id');
    }
}
