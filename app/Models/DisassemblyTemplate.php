<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DisassemblyTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function lines()
    {
        return $this->hasMany(DisassemblyTemplateLine::class)->orderBy('id');
    }
}
