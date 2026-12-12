<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShiftCashPlacement extends Model
{
    protected $fillable = ['shift_id', 'financial_account_id', 'kind', 'amount_cents', 'reference', 'note', 'account_entry_id', 'user_id', 'reversed_at'];

    protected $casts = ['reversed_at' => 'datetime'];

    public function account()
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function entry()
    {
        return $this->belongsTo(AccountEntry::class, 'account_entry_id');
    }
}
