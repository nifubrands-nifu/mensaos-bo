<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WaiterTeamMember extends Model
{
    protected $fillable = ['team_id', 'employee_id'];
}
