<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackForm extends Model
{
    protected $guarded = [];

    /** What a guest can rate one by one, until the venue chooses its own. */
    public const DEFAULT_ASPECTS = [['key' => 'food', 'label' => 'Food'], ['key' => 'drinks', 'label' => 'Drinks'], ['key' => 'service', 'label' => 'Service'], ['key' => 'ambience', 'label' => 'Ambience'], ['key' => 'cleanliness', 'label' => 'Cleanliness'], ['key' => 'value', 'label' => 'Value for money']];

    protected function casts(): array
    {
        return ['aspects' => 'array', 'is_active' => 'boolean', 'ask_comment' => 'boolean', 'ask_contact' => 'boolean', 'ask_recommend' => 'boolean'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function responses()
    {
        return $this->hasMany(FeedbackResponse::class, 'form_id');
    }

    public function url(): string
    {
        return route('fb.show', $this->slug);
    }
}
