<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEvidence extends Model
{
    protected $table = 'audit_evidence';
    protected $guarded = [];
    public $timestamps = false;
}
