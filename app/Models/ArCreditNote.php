<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArCreditNote extends Model
{
    protected $table = 'ar_credit_notes';
    protected $guarded = [];




    protected function casts(): array
    {
        return ['lines' => 'array', 'issue_date' => 'date:Y-m-d'];
    }

}
