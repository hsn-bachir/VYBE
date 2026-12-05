<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityPrivacySetting extends Model
{
    protected $table = 'user_activity_settings';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['share_reviews', 'share_ratings', 'share_collections'];

    protected $attributes = ['share_reviews' => false, 'share_ratings' => false, 'share_collections' => false];

    protected function casts(): array
    {
        return ['share_reviews' => 'boolean', 'share_ratings' => 'boolean', 'share_collections' => 'boolean'];
    }
}
