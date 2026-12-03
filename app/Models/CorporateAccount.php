<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CorporateAccount extends Model
{
    protected $table = 'corporate_accounts';
    protected $guarded = [];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    protected function casts(): array
    {
        return ['over_limit' => 'boolean'];
    }
}
