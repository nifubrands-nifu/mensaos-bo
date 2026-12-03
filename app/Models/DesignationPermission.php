<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DesignationPermission extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['conditions' => 'array'];
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }
}
