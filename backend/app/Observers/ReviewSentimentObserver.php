<?php

namespace App\Observers;

use App\Models\Review;
use App\Models\ReviewSentiment;

class ReviewSentimentObserver
{
    public function updated(Review $review): void
    {
        if ($review->wasChanged('body') || ($review->wasChanged('visibility') && $review->visibility === 'hidden')) {
            ReviewSentiment::query()->where('review_id', $review->id)->delete();
        }
    }
}
