<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewSentiment extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['confidence' => 'decimal:4', 'consented_at' => 'datetime', 'analyzed_at' => 'datetime'];
    }
}
