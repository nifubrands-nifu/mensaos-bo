<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MenuImage extends Model
{
    protected $primaryKey = 'sha1';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['sha1', 'mime', 'data', 'width', 'height', 'bytes', 'created_by'];

    protected $hidden = ['data'];

    public function dataUri(): string
    {
        return 'data:'.$this->mime.';base64,'.$this->data;
    }
}
