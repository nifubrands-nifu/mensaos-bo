<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketTemplate extends Model
{
    protected $fillable = ['site_id', 'name', 'layout', 'accent', 'show_logo', 'tagline', 'footer', 'is_default'];

    protected function casts(): array
    {
        return ['show_logo' => 'boolean', 'is_default' => 'boolean'];
    }
}
