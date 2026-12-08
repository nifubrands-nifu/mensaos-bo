<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackResponse extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['ratings' => 'array', 'may_contact' => 'boolean', 'handled_at' => 'datetime'];
    }

    public function form()
    {
        return $this->belongsTo(FeedbackForm::class, 'form_id');
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
