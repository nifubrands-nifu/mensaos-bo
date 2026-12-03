<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatchLabour extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'prod_batch_labour';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
