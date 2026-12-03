<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorageRequisition extends Model
{
    protected $guarded = [];

    public function lines()
    {
        return $this->hasMany(StorageRequisitionLine::class)->orderBy('id');
    }
}
