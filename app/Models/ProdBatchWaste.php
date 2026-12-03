<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatchWaste extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'prod_batch_waste';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
