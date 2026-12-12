<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountEntryDocument extends Model
{
    protected $fillable = ['account_entry_id', 'original_name', 'path', 'mime', 'size_bytes', 'sha256', 'user_id'];
}
