<?php

return [

    'search' => [
        /* Results shown for each group on the search page. */
        'limit' => (int) env('EXCHANGE_SEARCH_LIMIT', 10),
        'per_minute' => (int) env('EXCHANGE_SEARCH_PER_MINUTE', 60),
    ],

    'exports' => [
        /* Largest number of rows one CSV file may hold. */
        'max_rows' => (int) env('EXCHANGE_EXPORT_MAX_ROWS', 50_000),
        /* Rows read from the database at a time while streaming. */
        'chunk_size' => (int) env('EXCHANGE_EXPORT_CHUNK_SIZE', 500),
        'per_minute' => (int) env('EXCHANGE_EXPORT_PER_MINUTE', 20),
        /* Subscribers offered in the subscriber pickers on the exports page. */
        'subscriber_options' => 500,
    ],

    'sessions' => [
        /* Days covered when no date range is given. */
        'default_days' => (int) env('EXCHANGE_SESSIONS_DEFAULT_DAYS', 30),
        /* Longest date range one session export may cover. */
        'max_days' => (int) env('EXCHANGE_SESSIONS_MAX_DAYS', 366),
    ],

];
