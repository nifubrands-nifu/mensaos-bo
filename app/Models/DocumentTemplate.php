<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['config' => 'array', 'is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
