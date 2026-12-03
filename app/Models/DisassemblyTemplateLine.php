<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DisassemblyTemplateLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expected_per_unit' => 'float', 'share_pct' => 'float'];
    }
}
