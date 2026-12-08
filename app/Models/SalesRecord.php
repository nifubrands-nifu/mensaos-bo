<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesRecord extends Model
{
    protected $table = 'sales_records';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['lines' => 'array', 'record_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'posted_at' => 'datetime'];
    }

    public function receipts()
    {
        return $this->hasMany(SalesReceipt::class)->orderBy('id');
    }

    public function balance(): int
    {
        return max(0, (int) $this->total_cents - (int) $this->paid_cents);
    }
}
