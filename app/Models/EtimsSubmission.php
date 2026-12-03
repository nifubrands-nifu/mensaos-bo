<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EtimsSubmission extends Model
{
    protected $table = 'etims_submissions';
    protected $guarded = [];

    protected function casts(): array
    {
        return ['request' => 'array', 'response' => 'array', 'submitted_at' => 'datetime'];
    }
}
