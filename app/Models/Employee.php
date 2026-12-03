<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    protected $guarded = [];

    protected $hidden = ['pin_hash', 'pin_lookup'];

    protected function casts(): array
    {
        return ['start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'pin_set_at' => 'datetime'];
    }

    public function department(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeAssignment::class)->orderByDesc('starts_on');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class)->whereNull('removed_at')->orderBy('expires_on');
    }
}
