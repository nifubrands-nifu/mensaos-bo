<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaitlistEntry extends Model
{
    protected $guarded = [];

    /** A place in the line belongs to the guest who owns the phone number given. */
    protected static function booted(): void
    {
        static::saving(function (WaitlistEntry $w) {
            if ($w->customer_id === null && filled($w->phone)) {
                try {
                    $w->customer_id = app(\App\Services\CustomerService::class)->findByPhone($w->phone)?->id;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    protected function casts(): array
    {
        return ['notified_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
