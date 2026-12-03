<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatchTransfer extends Model
{
    public const UPDATED_AT = null;
    protected $table = 'prod_batch_transfers';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
