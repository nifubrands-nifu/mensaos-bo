<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringBill extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_date' => 'date:Y-m-d', 'paid_on' => 'date:Y-m-d'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(RecurringPayment::class, 'recurring_payment_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'due' && $this->due_date->lt(now()->startOfDay());
    }
}
