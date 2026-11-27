<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SocialActivity extends Model
{
    public const PRIVACY_SETTINGS = ['review' => 'share_reviews', 'rating' => 'share_ratings', 'collection' => 'share_collections'];

    public $timestamps = false;

    protected $fillable = ['kind', 'source_id', 'occurred_at'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'source_id' => 'integer', 'occurred_at' => 'datetime'];
    }
}
