<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Service submission request throttling
    |--------------------------------------------------------------------------
    |
    | The named rate limiter on POST /api/services/{service}/submissions uses
    | the authenticated user id when present and falls back to the client IP.
    | This is per-endpoint request throttling, not a storage quota.
    |
    */

    'rate_limit' => [
        'max_attempts' => (int) env('SERVICE_SUBMISSION_RATE_LIMIT_ATTEMPTS', 10),
        'decay_minutes' => (int) env('SERVICE_SUBMISSION_RATE_LIMIT_DECAY_MINUTES', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Weekly submission quota per user
    |--------------------------------------------------------------------------
    |
    | Maximum successfully persisted submissions per authenticated user in one
    | calendar week (Monday 00:00:00 through the following Monday 00:00:00,
    | exclusive) in the application timezone. This quota is global across all
    | services and is separate from the per-minute request throttle above.
    |
    */

    'weekly_limit' => (int) env('SERVICE_SUBMISSION_WEEKLY_LIMIT', 30),

    /*
    |--------------------------------------------------------------------------
    | Per-request file count caps
    |--------------------------------------------------------------------------
    |
    | These caps bound how many uploaded files one field and one submission
    | may contain. They are not a total disk/storage quota and do not replace
    | retention or monitoring of stored submissions.
    |
    */

    'limits' => [
        'max_files_per_field' => (int) env('SERVICE_SUBMISSION_MAX_FILES_PER_FIELD', 20),
        'max_files_per_submission' => (int) env('SERVICE_SUBMISSION_MAX_FILES_PER_SUBMISSION', 50),
    ],

];
