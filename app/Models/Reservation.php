<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $table = 'reservations';
    protected $guarded = [];

    /** A booking belongs to the guest who owns its phone number, so it shows up in their app and counts toward their visits. */
    protected static function booted(): void
    {
        static::saving(function (Reservation $r) {
            if ($r->customer_id === null && filled($r->phone)) {
                try {
                    $r->customer_id = app(\App\Services\CustomerService::class)->findByPhone($r->phone)?->id;
                } catch (\Throwable $e) {
                    report($e);   // linking is a convenience; it never stops a booking
                }
            }
        });
    }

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
