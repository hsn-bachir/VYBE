<?php

namespace App\Services;

use App\Exceptions\UnsupportedReviewSentiment;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AzureReviewSentiment
{
    public function analyze(string $body, string $language): array
    {
        $endpoint = config('services.azure_language.endpoint');
        $key = config('services.azure_language.key');
        $version = config('services.azure_language.api_version');
        if (! is_string($endpoint) || ! preg_match('~^https://[a-z0-9.-]+\.cognitiveservices\.azure\.com/?$~i', $endpoint)
            || ! is_string($key) || $key === '' || ! in_array($version, ['2025-11-01'], true)) {
            throw new RuntimeException('Sentiment provider is unavailable.');
        }
        if (! in_array($language, ['en', 'fr', 'ar', 'es'], true) || trim($body) === '' || mb_strlen($body) > 5000 || strlen($body) > 20000) {
            throw new UnsupportedReviewSentiment('Review is outside sentiment limits.');
        }

        $response = Http::connectTimeout(2)->timeout(6)->withHeaders(['Ocp-Apim-Subscription-Key' => $key])
            ->acceptJson()->post(rtrim($endpoint, '/').'/language/:analyze-text?api-version='.$version, [
                'kind' => 'SentimentAnalysis',
                'parameters' => ['modelVersion' => 'latest'],
                'analysisInput' => ['documents' => [['id' => '1', 'language' => $language, 'text' => $body]]],
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('Sentiment provider request failed.');
        }
        $payload = $response->json();
        $document = data_get($payload, 'results.documents.0');
        if (is_array($payload) && data_get($payload, 'results.errors.0')) {
            $error = data_get($payload, 'results.errors.0.error');
            $code = is_array($error) ? ($error['innererror']['code'] ?? $error['code'] ?? null) : null;
            if ($code === 'UnsupportedLanguageCode') {
                throw new UnsupportedReviewSentiment('Sentiment provider does not support the selected language.');
            }

            throw new RuntimeException('Sentiment provider returned a document error.');
        }
        if (! is_array($payload) || data_get($payload, 'kind') !== 'SentimentAnalysisResults'
            || ! is_array($document) || ($document['id'] ?? null) !== '1'
            || data_get($payload, 'results.errors') !== [] || ! empty($document['isDocumentTruncated'])) {
            throw new RuntimeException('Sentiment provider response was invalid.');
        }
        $raw = strtolower((string) ($document['sentiment'] ?? ''));
        $scores = $document['confidenceScores'] ?? null;
        if (! in_array($raw, ['positive', 'neutral', 'negative', 'mixed'], true) || ! is_array($scores)) {
            throw new RuntimeException('Sentiment provider response was invalid.');
        }
        foreach (['positive', 'neutral', 'negative'] as $name) {
            if (! isset($scores[$name]) || ! is_numeric($scores[$name]) || $scores[$name] < 0 || $scores[$name] > 1) {
                throw new RuntimeException('Sentiment provider response was invalid.');
            }
        }
        $confidence = $raw === 'mixed' ? max($scores) : (float) $scores[$raw];
        $status = $raw === 'mixed' ? 'mixed' : ($confidence < 0.65
            || $confidence - max(array_diff_key($scores, [$raw => true])) < 0.15 ? 'low_confidence' : 'analyzed');
        $model = data_get($payload, 'results.modelVersion');

        return ['status' => $status, 'label' => $status === 'analyzed' ? $raw : null,
            'confidence' => round($confidence, 4), 'provider' => 'azure_language',
            'api_version' => $version,
            'model_version' => is_string($model) ? substr($model, 0, 64) : 'unknown'];
    }
}
