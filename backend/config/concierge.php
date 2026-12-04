<?php

return [
    'key' => env('CONCIERGE_API_KEY') ?: env('OPENAI_API_KEY'),
    'endpoint' => env('CONCIERGE_ENDPOINT', 'https://api.openai.com/v1/chat/completions'),
    'model' => env('CONCIERGE_MODEL', 'gpt-4.1-mini'),
];
