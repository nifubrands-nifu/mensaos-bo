<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorageTransfer extends Model
{
    protected $guarded = [];

    public function lines()
    {
        return $this->hasMany(StorageTransferLine::class)->orderBy('id');
    }
}
