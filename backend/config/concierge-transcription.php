<?php

return [
    'enabled' => env('CONCIERGE_TRANSCRIPTION_ENABLED', true),
    'model' => env('CONCIERGE_TRANSCRIPTION_MODEL', 'whisper-large-v3-turbo'),
];
