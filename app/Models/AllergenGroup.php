<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllergenGroup extends Model
{
    protected $table = 'allergen_groups';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $g) {   // a group made from just a name gets a short unique code
            if (blank($g->code)) {
                $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $g->name), 0, 8)) ?: 'ALG';
                $code = $base;
                for ($i = 2; static::where('code', $code)->exists(); $i++) {
                    $code = substr($base, 0, 10).$i;
                }
                $g->code = $code;
            }
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
