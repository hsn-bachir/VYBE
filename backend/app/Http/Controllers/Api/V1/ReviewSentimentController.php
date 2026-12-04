<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeReviewSentiment;
use App\Models\Review;
use App\Models\ReviewSentiment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReviewSentimentController extends Controller
{
    private function movie(string $id): int
    {
        abort_unless(ctype_digit($id) && (int) $id > 0 && (int) $id <= 2147483647, 404);

        return (int) $id;
    }

    public function summary(string $tmdb_id): JsonResponse
    {
        $movie = $this->movie($tmdb_id);
        $rows = Review::query()->where('reviews.tmdb_id', $movie)->where('reviews.visibility', 'visible')
            ->leftJoin('review_sentiments', 'reviews.id', '=', 'review_sentiments.review_id')
            ->selectRaw('review_sentiments.status, review_sentiments.label, count(*) as total')
            ->groupBy('review_sentiments.status', 'review_sentiments.label')->get();
        $counts = ['positive' => 0, 'neutral' => 0, 'negative' => 0, 'uncertain' => 0, 'unavailable' => 0];
        $analyzed = 0;
        foreach ($rows as $row) {
            if ($row->status === 'analyzed' && in_array($row->label, ['positive', 'neutral', 'negative'], true)) {
                $counts[$row->label] += (int) $row->total;
                $analyzed += (int) $row->total;
            } elseif (in_array($row->status, ['mixed', 'low_confidence'], true)) {
                $counts['uncertain'] += (int) $row->total;
                $analyzed += (int) $row->total;
            } else {
                $counts['unavailable'] += (int) $row->total;
            }
        }

        return response()->json(['data' => [
            'counts' => $analyzed >= 3 ? $counts : null,
            'coverage' => ['eligible' => array_sum($counts), 'analyzed' => $analyzed],
        ]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function own(Request $request, string $tmdb_id): JsonResponse
    {
        $movie = $this->movie($tmdb_id);
        $review = Review::query()->where('user_id', $request->user()->id)->where('tmdb_id', $movie)->first();
        $row = $review ? ReviewSentiment::query()->where('review_id', $review->id)
            ->where('body_sha256', hash('sha256', $review->body))->first() : null;

        $unverifiedAttempt = $row?->status === 'unsupported' && $row->provider === null;

        return response()->json(['data' => ['has_review' => (bool) $review, 'visible' => $review?->visibility === 'visible',
            'status' => $unverifiedAttempt ? 'awaiting_consent' : ($row?->status ?? 'awaiting_consent'),
            'body_fingerprint' => $review ? hash('sha256', $review->body) : null,
            'previous_attempt_unverified' => $unverifiedAttempt]])->header('Cache-Control', 'no-store, private');
    }

    public function consent(Request $request, string $tmdb_id): JsonResponse
    {
        $movie = $this->movie($tmdb_id);
        Validator::make($request->all(), [
            'consent' => ['required', 'boolean'],
            'acknowledgement' => ['required', 'in:send-my-current-review-to-azure'],
            'body_fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'language' => ['required', 'in:en,fr,ar,es'],
        ])->validate();
        if ($request->input('consent') !== true || array_diff(array_keys($request->all()), ['consent', 'acknowledgement', 'body_fingerprint', 'language'])) {
            throw ValidationException::withMessages(['consent' => ['Explicit consent for the current review is required.']]);
        }
        $status = DB::transaction(function () use ($request, $movie): string {
            $review = Review::query()->where('user_id', $request->user()->id)->where('tmdb_id', $movie)->lockForUpdate()->firstOrFail();
            abort_unless($review->visibility === 'visible', 409, 'Hidden reviews cannot be analyzed.');
            $fingerprint = hash('sha256', $review->body);
            abort_unless(hash_equals($fingerprint, $request->input('body_fingerprint')), 409, 'Your review changed. Reload it before agreeing.');
            $row = ReviewSentiment::query()->where('review_id', $review->id)->first();
            if ($row && hash_equals($row->body_sha256, $fingerprint)
                && ! in_array($row->status, ['failed', 'unsupported'], true)) {
                return $row->status;
            }
            ReviewSentiment::query()->updateOrCreate(['review_id' => $review->id], [
                'body_sha256' => $fingerprint, 'request_id' => $requestId = (string) Str::uuid(),
                'status' => 'pending', 'label' => null, 'confidence' => null,
                'provider' => null, 'api_version' => null, 'model_version' => null, 'analyzed_at' => null, 'consented_at' => now(),
            ]);
            AnalyzeReviewSentiment::dispatch($review->id, $fingerprint, $requestId, $request->input('language'))->afterCommit();

            return 'pending';
        });

        return response()->json(['data' => ['status' => $status]])->header('Cache-Control', 'no-store, private');
    }

    public function withdraw(Request $request, string $tmdb_id): JsonResponse
    {
        $movie = $this->movie($tmdb_id);
        DB::transaction(function () use ($request, $movie): void {
            $review = Review::query()->where('user_id', $request->user()->id)->where('tmdb_id', $movie)->lockForUpdate()->firstOrFail();
            ReviewSentiment::query()->where('review_id', $review->id)->delete();
        });

        return response()->json(['data' => ['status' => 'awaiting_consent']])->header('Cache-Control', 'no-store, private');
    }
}
