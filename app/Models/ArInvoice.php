<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArInvoice extends Model
{
    protected $table = 'ar_invoices';
    protected $guarded = [];

    public $timestamps = true;

    protected function casts(): array
    {
        return ['issue_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d'];
    }

    public function lines()
    {
        return $this->hasMany(ArInvoiceLine::class);
    }

    public function account()
    {
        return $this->belongsTo(CorporateAccount::class, 'corporate_account_id');
    }

    public function outstanding(): int
    {
        return (int) $this->total_cents - (int) $this->settled_cents;
    }




}
