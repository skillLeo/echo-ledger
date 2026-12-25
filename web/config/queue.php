<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    /*
    | Shared hosting has no long-running processes, so the scheduler starts a worker every minute (routes/console.php).
    | On a VPS a supervisor runs the workers instead: QUEUE_VIA_SCHEDULER=false (docs/DEPLOY_VPS.md).
    */
    'via_scheduler' => (bool) env('QUEUE_VIA_SCHEDULER', true),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "failover", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

        // Since v1.9 (L7): Live Assist's reports on their own queue. One run waits up to 300 s for the model and the job
        // up to 420 s (MakeAssistReportJob::$timeout), longer than the other queues' retry_after: this one gives the
        // job back only after 480 s, so a report still being made is never started twice. Same driver as the default
        // connection; its own worker (web/DEPLOY.md, docs/DEPLOY_VPS.md).
        'assist-reports' => [
            ...match (env('QUEUE_CONNECTION', 'database')) {
                'redis' => ['driver' => 'redis', 'connection' => env('REDIS_QUEUE_CONNECTION', 'default'), 'block_for' => null],
                'sync' => ['driver' => 'sync'],
                default => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs')],
            },
            'queue' => 'assist-reports',
            'retry_after' => 480,
            'after_commit' => false,
        ],

        // Since 1.9.0-t (V23-14): Get ready (reading prep files and building the preparation) on its own queue, so a
        // prep is ready in seconds even while the default worker runs a 900 s job. Every job on it takes at most 180 s
        // (a build, or one part of a long PDF: one model call each), so this connection gives a job back only after
        // 240 s, never while it still runs; a model read is tried once (a retry would pay for it twice). Its own worker
        // (routes/console.php); on a VPS its own Supervisor program (docs/DEPLOY_VPS.md).
        'assist-prep' => [
            ...match (env('QUEUE_CONNECTION', 'database')) {
                'redis' => ['driver' => 'redis', 'connection' => env('REDIS_QUEUE_CONNECTION', 'default'), 'block_for' => null],
                'sync' => ['driver' => 'sync'],
                default => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs')],
            },
            'queue' => 'assist-prep',
            'retry_after' => 240,
            'after_commit' => false,
        ],

        // Since 2.1 (AIX-01): For AI exports of large recordings on their own queue, so a long PDF never holds up
        // transcription. A job may take up to 900 s (MakeAiExportJob::$timeout): this connection gives it back only after
        // 960 s, so one is never made twice. Same driver as the default connection; its own worker (web/DEPLOY.md).
        'ai-exports' => [
            ...match (env('QUEUE_CONNECTION', 'database')) {
                'redis' => ['driver' => 'redis', 'connection' => env('REDIS_QUEUE_CONNECTION', 'default'), 'block_for' => null],
                'sync' => ['driver' => 'sync'],
                default => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs')],
            },
            'queue' => 'ai-exports',
            'retry_after' => 960,
            'after_commit' => false,
        ],

        // Since launch (2.3): a transcript's Roman Urdu and English views (MakeTranscriptViewsJob) on their own queue. A
        // job may take up to 1800 s: this connection gives it back only after 1860 s, so one is never taken over mid-run
        // (on the default connection, 960 s, it was). Same driver as the default connection; its own worker
        // (routes/console.php, web/DEPLOY.md, docs/DEPLOY_VPS.md).
        'transcript-views' => [
            ...match (env('QUEUE_CONNECTION', 'database')) {
                'redis' => ['driver' => 'redis', 'connection' => env('REDIS_QUEUE_CONNECTION', 'default'), 'block_for' => null],
                'sync' => ['driver' => 'sync'],
                default => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs')],
            },
            'queue' => 'transcript-views',
            'retry_after' => 1860,
            'after_commit' => false,
        ],

        // Madad: finished calls read for facts (ReadForFactsJob), one part of a call for each job. A question to the model may
        // take 300 s and the job 420 s, so this connection gives one back only after 480 s: it is never asked, and paid, twice.
        // Same driver as the default connection; its own worker, which runs only while Madad is open (routes/console.php).
        'madad-reading' => [
            ...match (env('QUEUE_CONNECTION', 'database')) {
                'redis' => ['driver' => 'redis', 'connection' => env('REDIS_QUEUE_CONNECTION', 'default'), 'block_for' => null],
                'sync' => ['driver' => 'sync'],
                default => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => env('DB_QUEUE_TABLE', 'jobs')],
            },
            'queue' => 'madad-reading',
            'retry_after' => 480,
            'after_commit' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
