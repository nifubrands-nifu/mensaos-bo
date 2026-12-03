<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserDesignation extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['site_ids' => 'array', 'valid_from' => 'date:Y-m-d', 'valid_to' => 'date:Y-m-d'];
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isCurrent(?\DateTimeInterface $at = null): bool
    {
        $d = \Illuminate\Support\Carbon::instance($at ?? now())->startOfDay();

        return (! $this->valid_from || $this->valid_from->lte($d)) && (! $this->valid_to || $this->valid_to->gte($d));
    }
}
