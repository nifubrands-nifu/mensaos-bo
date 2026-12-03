<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TagGroup extends Model
{
    protected $table = 'tag_groups';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['multiple' => 'boolean'];
    }
}
