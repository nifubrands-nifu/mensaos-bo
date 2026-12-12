<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Website extends Model
{
    protected $guarded = [];

    public const MODES = ['qr_menu' => 'QR menu (browse only)', 'delivery' => 'Delivery / Collection', 'dine_in' => 'Dine-in order (from the table)'];
    public const PAYMENTS = ['cash' => 'Cash (pay the driver, at the counter or the waiter)', 'card_on_delivery' => 'Card to the driver / at the counter', 'mpesa' => 'M-Pesa online (STK push)', 'card' => 'Card online (Pesapal)'];
    public const FIELDS = ['name' => 'Name', 'phone' => 'Phone', 'email' => 'Email', 'notes' => 'Order notes'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'design' => 'array', 'marketing' => 'array', 'payments' => 'array', 'user_fields' => 'array', 'rules' => 'array', 'site_pages' => 'array', 'features' => 'array'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function menu()
    {
        return $this->belongsTo(ExternalMenu::class, 'menu_id');
    }

    public function url(): string
    {
        return url('/w/'.$this->slug);
    }

    /** The settings with their defaults filled in. */
    public function rule(string $k, mixed $default = null): mixed
    {
        return ($this->rules ?? [])[$k] ?? $default;
    }
}
