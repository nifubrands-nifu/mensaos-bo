<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    protected $fillable = ['event_id', 'site_id', 'pos_order_id', 'order_type', 'status', 'waiter', 'table_label', 'terminal_code', 'pos_shift_id', 'guests', 'opened_at', 'closed_at', 'business_date', 'currency',
        'subtotal_cents', 'discount_cents', 'fee_cents', 'tax_cents', 'total_cents', 'paid_cents', 'refunded_cents', 'config_version', 'void_reason', 'lines', 'customer_id',
        'fx_status', 'fx_from', 'fx_to', 'fx_rate_id', 'fx_rate_e8', 'fx_inverse', 'fx_rounding', 'fx_total_cents', 'fx_tax_cents', 'fx_at', 'fx_note'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'business_date' => 'date:Y-m-d', 'lines' => 'array', 'fx_at' => 'datetime', 'fx_inverse' => 'boolean'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class, 'pos_order_id', 'pos_order_id')->where('sale_payments.site_id', $this->site_id);
    }

    public function scopeVisibleTo(Builder $q, User $u): Builder
    {
        $ids = $u->siteIds();

        return $ids === null ? $q : $q->whereIn('sales.site_id', $ids);
    }
}
