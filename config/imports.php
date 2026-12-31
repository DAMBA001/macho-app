<?php

return [

    // Private disk that holds uploaded files until their import finishes.
    'disk' => env('IMPORTS_DISK', 'local'),

    // Most subscriber rows one file may contain. Values below 1,000 are raised to 1,000.
    'max_rows' => (int) env('IMPORTS_MAX_ROWS', 5000),

    // Largest upload in kilobytes.
    'max_kilobytes' => (int) env('IMPORTS_MAX_KILOBYTES', 2048),

    // Minutes an unconfirmed preview and its file are kept.
    'preview_minutes' => (int) env('IMPORTS_PREVIEW_MINUTES', 60),

    // Minutes without progress before a queued or running import is stopped.
    'stall_minutes' => (int) env('IMPORTS_STALL_MINUTES', 30),

    // Days finished import summaries are kept.
    'retention_days' => (int) env('IMPORTS_RETENTION_DAYS', 30),

    // Rows created by one queued job before the next job takes over.
    'chunk_size' => (int) env('IMPORTS_CHUNK_SIZE', 100),

    'uploads_per_minute' => (int) env('IMPORTS_UPLOADS_PER_MINUTE', 10),

    'per_page' => 50,

    'recent' => 10,

    'refresh_seconds' => 2,

];
