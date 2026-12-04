<?php

return [

    'base_url' => env('PIXELFORGE_BASE_URL', 'https://pixelforge.promptedit.dev/v1'),

    'api_key' => env('PIXELFORGE_API_KEY'),

    // Signing secret (whsec_…) of the API key above. Each key has its own.
    'webhook_secret' => env('PIXELFORGE_WEBHOOK_SECRET'),

    // Reject signatures older than this many seconds, to stop replays.
    'webhook_tolerance' => 300,

    // Users pay Pixelforge's cost plus this markup.
    'markup_percent' => 25,

    // Give up submitting a generation after this long (rate limits, overloads).
    'submit_timeout_minutes' => 15,

    // Comma separated emails of operators who can see the admin report.
    'admin_emails' => array_filter(array_map('trim', explode(',', (string) env('ADMIN_EMAILS', '')))),

];
