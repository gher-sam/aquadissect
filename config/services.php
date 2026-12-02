<?php

return [
    'lesson_ai' => [
        'key' => env('LESSON_AI_OPENAI_API_KEY'),
        'model' => env('LESSON_AI_OPENAI_MODEL', 'gpt-4.1-mini'),
    ],
    'google' => [
        'enabled' => env('GOOGLE_AUTH_ENABLED', false),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],
];
