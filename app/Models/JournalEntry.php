<?php

namespace App\Models;

use App\Support\ApiError;
use Illuminate\Database\Eloquent\Model;

/**
 * Stored status: draft, pending (shown as "Submitted"), approved, posted, rejected. A posted entry that has been reversed shows as "Reversed"
 * (see state()); it stays posted in the books, because its reversal is a second entry that cancels it. Posted entries are never edited.
 */
class JournalEntry extends Model
{
    protected $table = 'journal_entries';
    public const UPDATED_AT = null;

    /** What the screens call each stored status. */
    public const STATES = ['draft' => 'Draft', 'pending' => 'Submitted', 'approved' => 'Approved', 'posted' => 'Posted', 'reversed' => 'Reversed', 'rejected' => 'Rejected'];
    /** Fields that cannot change once an entry has left draft. */
    private const LOCKED = ['entry_date', 'description', 'site_id', 'source_type', 'source_id', 'source_event', 'reverses_id', 'prepared_by'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $e) {
            $was = $e->getOriginal('status');
            if (in_array($was, ['approved', 'posted'], true) && array_intersect(self::LOCKED, array_keys($e->getDirty()))) {
                throw new ApiError('A journal that has been approved or posted cannot be edited. Reverse it and post a replacement.', 'POSTED_LOCKED', 409);
            }
            if ($was === 'posted' && $e->status !== 'posted') {
                throw new ApiError('A posted journal cannot be taken back, only reversed.', 'POSTED_LOCKED', 409);
            }
        });
        static::deleting(function (self $e) {
            if ($e->status !== 'draft') {
                throw new ApiError('Only a draft journal can be deleted.', 'POSTED_LOCKED', 409);
            }
        });
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }

    /** draft | pending | approved | posted | reversed | rejected, for display. */
    public function state(): string
    {
        if ($this->status === 'posted' && ! $this->reverses_id && self::where('reverses_id', $this->id)->exists()) {
            return 'reversed';
        }

        return (string) $this->status;
    }

    public function stateLabel(): string
    {
        return self::STATES[$this->state()] ?? ucfirst((string) $this->status);
    }
}
