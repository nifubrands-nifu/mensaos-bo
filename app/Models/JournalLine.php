<?php

namespace App\Models;

use App\Support\ApiError;
use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    protected $table = 'journal_lines';
    public $timestamps = false;

    /** The analytical dimensions every line can carry (column => label). */
    public const DIMENSIONS = ['company_id' => 'Company', 'outlet_id' => 'Outlet', 'department_id' => 'Department', 'cost_centre_id' => 'Cost centre', 'revenue_centre_id' => 'Revenue centre',
        'project_id' => 'Project', 'segment_id' => 'Business segment', 'channel_id' => 'Sales channel', 'supplier_id' => 'Supplier', 'employee_id' => 'Employee', 'category' => 'Product category'];

    protected $guarded = [];

    protected static function booted(): void
    {
        $locked = function (self $l) {
            $status = JournalEntry::whereKey($l->journal_entry_id)->value('status');
            if ($status !== null && $status !== 'draft') {
                throw new ApiError('The lines of a journal that has left draft cannot be changed. Reverse it and post a replacement.', 'POSTED_LOCKED', 409);
            }
        };
        static::updating($locked);
        static::deleting($locked);
    }
}
