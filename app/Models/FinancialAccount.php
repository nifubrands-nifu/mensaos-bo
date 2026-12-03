<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinancialAccount extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function balanceCents(): int
    {
        return (int) AccountEntry::where('financial_account_id', $this->id)->sum('amount_cents');
    }
}
