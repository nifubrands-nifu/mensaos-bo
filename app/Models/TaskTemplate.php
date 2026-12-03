<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskTemplate extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'steps' => 'array'];
    }

    /** @return list<int> ISO weekdays */
    public function dayList(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $this->days)), fn ($d) => $d >= 1 && $d <= 7));
    }
}
