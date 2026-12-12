<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaiterTeam extends Model
{
    protected $fillable = ['site_id', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(WaiterTeamMember::class, 'team_id');
    }

    /** The code the till knows the team by. */
    public function code(): string
    {
        return 'TM-'.$this->id;
    }
}
