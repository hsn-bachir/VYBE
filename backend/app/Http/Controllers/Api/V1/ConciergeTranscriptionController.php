<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ConciergeTranscriptionRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

class ConciergeTranscriptionController
{
    public function __invoke(ConciergeTranscriptionRequest $request): JsonResponse
    {
        $endpoint = config('concierge.endpoint');
        $key = config('concierge.key');
        if (! config('concierge-transcription.enabled') || ! is_string($key) || trim($key) === ''
            || ! is_string($endpoint) || parse_url($endpoint, PHP_URL_SCHEME) !== 'https'
            || strtolower((string) parse_url($endpoint, PHP_URL_HOST)) !== 'api.groq.com') {
            return $this->error(503, 'TRANSCRIPTION_UNCONFIGURED', 'Voice dictation is unavailable. You can still type your request.');
        }

        $file = $request->validated('audio');
        $extension = $request->extension($file);
        $stream = fopen($file->getPathname(), 'rb');
        if ($stream === false) {
            return $this->error(422, 'TRANSCRIPTION_INVALID_AUDIO', 'The recording could not be read.');
        }

        try {
            $response = Http::acceptJson()->withToken($key)->withoutRedirecting()->connectTimeout(3)->timeout(15)
                ->attach('file', $stream, 'recording.'.$extension)
                ->post('https://api.groq.com/openai/v1/audio/transcriptions', [
                    'model' => config('concierge-transcription.model'),
                    'response_format' => 'verbose_json',
                ]);
        } catch (ConnectionException) {
            return $this->error(503, 'TRANSCRIPTION_UNAVAILABLE', 'Transcription timed out. Try again or type your request.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($response->status() === 429) {
            $retryAfter = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3600]]);

            return $this->error(429, 'TRANSCRIPTION_RATE_LIMITED', 'Voice dictation is busy. Wait a moment or type your request.')
                ->header('Retry-After', $retryAfter ?: 60);
        }
        if (in_array($response->status(), [400, 413, 415, 422], true)) {
            return $this->error(422, 'TRANSCRIPTION_INVALID_AUDIO', 'This recording could not be transcribed. Try recording again.');
        }
        if (! $response->successful()) {
            return $this->error(503, 'TRANSCRIPTION_UNAVAILABLE', 'The transcription service is unavailable. You can still type your request.');
        }

        $duration = $response->json('duration');
        $text = $response->json('text');
        if (! is_numeric($duration) || (float) $duration <= 0 || (float) $duration > 30.5 || ! is_string($text) || trim($text) === '') {
            return $this->error(422, 'TRANSCRIPTION_INVALID_AUDIO', 'Record a clear movie request lasting up to 30 seconds.');
        }

        return response()->json(['data' => ['text' => mb_substr(trim($text), 0, 400)]])->header('Cache-Control', 'no-store, private');
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(compact('code', 'message'), $status)->header('Cache-Control', 'no-store, private');
    }
}
