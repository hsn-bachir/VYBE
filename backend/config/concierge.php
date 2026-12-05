<?php

$endpoint = env('CONCIERGE_ENDPOINT', 'https://api.openai.com/v1/chat/completions');
$groq = strtolower((string) parse_url((string) $endpoint, PHP_URL_HOST)) === 'api.groq.com';

return [
    'key' => env('CONCIERGE_API_KEY') ?: ($groq ? null : env('OPENAI_API_KEY')),
    'endpoint' => $endpoint,
    'model' => env('CONCIERGE_MODEL') ?: ($groq ? 'openai/gpt-oss-20b' : 'gpt-4.1-mini'),
];
