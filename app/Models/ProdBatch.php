<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProdBatch extends Model
{
    protected $table = 'prod_batches';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['planned_for' => 'date:Y-m-d', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(ProdBatchLine::class)->orderBy('id');
    }
    public function labour()
    {
        return $this->hasMany(ProdBatchLabour::class)->orderBy('id');
    }
    public function overheads()
    {
        return $this->hasMany(ProdBatchOverhead::class)->orderBy('id');
    }
    public function waste()
    {
        return $this->hasMany(ProdBatchWaste::class)->orderBy('id');
    }
    public function transfers()
    {
        return $this->hasMany(ProdBatchTransfer::class)->orderBy('id');
    }
}
