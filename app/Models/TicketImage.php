<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketImage extends Model
{
    protected $fillable = ['owner_type', 'owner_id', 'role', 'data', 'width', 'height', 'sha1'];

    protected $hidden = ['data'];

    public function bytes(): string
    {
        return (string) base64_decode($this->data, true);
    }
}
