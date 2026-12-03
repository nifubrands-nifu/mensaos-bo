<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of a reservation's deposit ledger. Append-only: the model refuses update and delete. */
class DepositEntry extends Model
{
    protected $table = 'reservation_deposit_ledger';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('The deposit ledger is append-only.'));
        static::deleting(fn () => throw new \LogicException('The deposit ledger is append-only.'));
    }
}
