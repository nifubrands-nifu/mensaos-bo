<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SettlementImport extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    public function transactions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProviderTransaction::class);
    }
}
