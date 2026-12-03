<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrandImage extends Model
{
    protected $guarded = [];

    protected $hidden = ['data'];

    public function dataUri(): string
    {
        return 'data:'.$this->mime.';base64,'.$this->data;
    }
}
