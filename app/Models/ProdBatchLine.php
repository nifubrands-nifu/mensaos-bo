<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatchLine extends Model
{
    public $timestamps = false;

    protected $table = 'prod_batch_lines';

    protected $guarded = [];

    protected function casts(): array
    {
        return [];
    }
}
