<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrandLogo extends Model
{
    protected $primaryKey = 'kind';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['kind', 'mime', 'data', 'sha1', 'width', 'height', 'updated_by'];

    protected $hidden = ['data'];

    public function dataUri(): string
    {
        return 'data:'.$this->mime.';base64,'.$this->data;
    }
}
