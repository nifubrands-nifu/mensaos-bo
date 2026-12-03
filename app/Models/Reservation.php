<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $table = 'reservations';
    protected $guarded = [];

    /** Every table held for this reservation (one, or several pushed together). */
    public function tables()
    {
        return $this->belongsToMany(VenueTable::class, 'reservation_tables', 'reservation_id', 'venue_table_id');
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'seated_at' => 'datetime', 'arrived_at' => 'datetime', 'deposit_due_at' => 'datetime', 'notify' => 'array', 'deposit_terms' => 'array'];
    }
}
