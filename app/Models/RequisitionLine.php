<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RequisitionLine extends Model
{
    protected $table = 'requisition_lines';
    public $timestamps = false;
    protected $guarded = [];

    protected function casts(): array
    {
        return ['qty_requested' => 'float', 'qty_approved' => 'float'];
    }
}
