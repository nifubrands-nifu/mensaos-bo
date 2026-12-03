<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only log of a sale moved to another till shift. The sale's amounts never change; only which shift it counts in. */
class SaleReprocessing extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['site_id', 'pos_order_id', 'from_shift_id', 'to_shift_id', 'batch_key', 'reason', 'user_id'];
}
