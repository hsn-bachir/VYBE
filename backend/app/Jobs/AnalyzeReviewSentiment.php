<?php

namespace App\Jobs;

use App\Exceptions\UnsupportedReviewSentiment;
use App\Models\Review;
use App\Models\ReviewSentiment;
use App\Services\AzureReviewSentiment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class AnalyzeReviewSentiment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 12;

    public function __construct(public int $reviewId, public string $bodySha256, public string $requestId, public string $language)
    {
        $this->onConnection('database')->onQueue('sentiment');
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(AzureReviewSentiment $azure): void
    {
        $review = Review::query()->whereKey($this->reviewId)->where('visibility', 'visible')->first();
        $claimable = $this->attempts() > 1 ? ['pending', 'analyzing'] : ['pending'];
        $row = ReviewSentiment::query()->where('review_id', $this->reviewId)->where('body_sha256', $this->bodySha256)
            ->where('request_id', $this->requestId)
            ->whereIn('status', $claimable)->first();
        if (! $review || ! $row || ! hash_equals($this->bodySha256, hash('sha256', $review->body))) {
            return;
        }
        $claimed = ReviewSentiment::query()->whereKey($row->id)->where('request_id', $this->requestId)
            ->whereIn('status', $claimable)->update(['status' => 'analyzing']);
        if ($claimed !== 1) {
            return;
        }
        $review = Review::query()->whereKey($this->reviewId)->where('visibility', 'visible')->first();
        if (! $review || ! hash_equals($this->bodySha256, hash('sha256', $review->body))) {
            return;
        }
        try {
            $result = $azure->analyze($review->body, $this->language);
        } catch (UnsupportedReviewSentiment) {
            ReviewSentiment::query()->where('review_id', $this->reviewId)->where('body_sha256', $this->bodySha256)
                ->where('request_id', $this->requestId)
                ->where('status', 'analyzing')->update(['status' => 'unsupported', 'provider' => 'azure_language',
                    'api_version' => config('services.azure_language.api_version')]);

            return;
        } catch (Throwable $exception) {
            ReviewSentiment::query()->where('review_id', $this->reviewId)->where('request_id', $this->requestId)
                ->where('status', 'analyzing')->update(['status' => 'pending']);

            throw $exception;
        }
        DB::transaction(function () use ($result): void {
            $review = Review::query()->whereKey($this->reviewId)->lockForUpdate()->first();
            if (! $review || $review->visibility !== 'visible' || ! hash_equals($this->bodySha256, hash('sha256', $review->body))) {
                return;
            }
            ReviewSentiment::query()->where('review_id', $this->reviewId)->where('body_sha256', $this->bodySha256)
                ->where('request_id', $this->requestId)
                ->where('status', 'analyzing')->update($result + ['analyzed_at' => now()]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        ReviewSentiment::query()->where('review_id', $this->reviewId)->where('body_sha256', $this->bodySha256)
            ->where('request_id', $this->requestId)
            ->whereIn('status', ['pending', 'analyzing'])->update(['status' => 'failed']);
    }
}
