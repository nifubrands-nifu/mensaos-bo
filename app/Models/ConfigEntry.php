<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigEntry extends Model
{
    protected static function booted(): void
    {
        // Anything that goes to the tills is made live by itself (see AutoPublisher).
        static::saved(fn () => \App\Services\AutoPublisher::touch());
        static::deleted(fn () => \App\Services\AutoPublisher::touch());
    }

    protected $fillable = ['entity', 'code', 'name', 'data', 'site_ids', 'is_active', 'effective_from', 'effective_to', 'revision', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['data' => 'array', 'site_ids' => 'array', 'is_active' => 'boolean', 'effective_from' => 'datetime', 'effective_to' => 'datetime'];
    }

    /** The row as it goes into a package. */
    public function snapshot(): array
    {
        return [
            'code' => $this->code, 'name' => $this->name, 'data' => $this->data ?: new \stdClass, 'site_ids' => array_values(array_map('intval', $this->site_ids ?: [])),
            'is_active' => (bool) $this->is_active,
            'effective_from' => $this->effective_from?->utc()->format('Y-m-d\TH:i:s\Z'), 'effective_to' => $this->effective_to?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
