<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    protected $fillable = ['site_id', 'pos_shift_id', 'cashier', 'cashier_code', 'status', 'opened_at', 'closed_at', 'opening_cents', 'expected_cents', 'counted_cents', 'variance_cents', 'open_note', 'close_note',
        'count_result', 'count_attempts', 'counts', 'shortage_cents', 'surplus_cents', 'transfer_difference_cents', 'review_status', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'reviewed_at' => 'datetime', 'counts' => 'array'];
    }
}
