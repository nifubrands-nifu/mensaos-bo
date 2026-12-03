<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseAdjustmentItem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Categories that are credits from the supplier: whatever sign is typed, they lower what is payable. */
    public const CREDITS = ['discount', 'freight_credit', 'rebate', 'delivery_allowance'];

    public const CATEGORIES = ['discount' => 'Discount', 'freight_credit' => 'Self-pickup freight credit', 'rebate' => 'Supplier rebate', 'delivery_allowance' => 'Delivery allowance', 'charge' => 'Extra charge'];
}
