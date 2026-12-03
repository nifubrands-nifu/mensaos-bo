<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['steps' => 'array', 'work_date' => 'date:Y-m-d', 'due_at' => 'datetime', 'started_at' => 'datetime', 'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'escalated_at' => 'datetime'];
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true) && $this->due_at->isPast();
    }

    /** The word people see: overdue wins over open or in progress. */
    public function label(): string
    {
        return $this->isOverdue() ? 'overdue' : str_replace('_', ' ', $this->status);
    }
}
