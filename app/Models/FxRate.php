<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    protected $fillable = ['base', 'quote', 'rate_e8', 'kind', 'source', 'effective_at', 'expires_at', 'status', 'note', 'decision_note', 'created_by', 'approved_by', 'approved_at'];

    protected function casts(): array
    {
        return ['effective_at' => 'datetime', 'expires_at' => 'datetime', 'approved_at' => 'datetime', 'rate_e8' => 'integer'];
    }

    public function text(): string
    {
        return \App\Services\FxService::showRate((int) $this->rate_e8);
    }
}
