<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only money movement on a financial account. */
class AccountEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];
}
