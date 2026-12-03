<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatchOverhead extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'prod_batch_overheads';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
