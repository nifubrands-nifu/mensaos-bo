<?php

namespace App\Models;

use App\Services\RosterService;
use Illuminate\Database\Eloquent\Model;

/** A named, reusable shift for the rota (not a till shift). */
class ShiftType extends Model
{
    protected $fillable = ['site_id', 'name', 'start_time', 'end_time', 'break_minutes', 'color', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    /** Paid working hours: the length minus the break. */
    public function hours(): float
    {
        return round(max(0, RosterService::minutes($this->start_time, $this->end_time) - $this->break_minutes) / 60, 2);
    }

    /** Whole length, break included. */
    public function lengthHours(): float
    {
        return round(RosterService::minutes($this->start_time, $this->end_time) / 60, 2);
    }
}
