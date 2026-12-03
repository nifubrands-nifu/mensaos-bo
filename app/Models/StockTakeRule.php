<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class StockTakeRule extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'takes' => 'integer'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'stock_take_rule_users');
    }

    /** @return list<int> weekdays, 1 Monday .. 7 Sunday */
    public function dayList(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $this->days)), fn ($d) => $d >= 1 && $d <= 7));
    }
}
