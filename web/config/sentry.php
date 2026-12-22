<?php

use App\Support\SentryScrubber;

/*
 * Error reports to Sentry (docs/runbooks/MONITORING.md). Off until SENTRY_LARAVEL_DSN is set in .env; the DSN is never
 * written in a file of the repository. Only errors go out: no performance data, logs or metrics, and nothing anyone
 * typed, uploaded, recorded or said. SentryScrubber cleans every event before it leaves the server.
 */
return [

    'dsn' => env('SENTRY_LARAVEL_DSN'),

    // The deployed commit, so a new error can be tied to a release.
    'release' => env('SENTRY_RELEASE'),

    'environment' => env('SENTRY_ENVIRONMENT', env('APP_ENV', 'production')),

    'sample_rate' => 1.0,

    // No performance data at launch: no request traces, no profiles.
    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,

    'enable_logs' => false,
    'enable_metrics' => false,

    // No cookies, headers that name the user, IP addresses or user names and emails.
    'send_default_pii' => false,

    // Nothing anyone typed or uploaded.
    'max_request_body_size' => 'never',

    'before_send' => [SentryScrubber::class, 'beforeSend'],

    'breadcrumbs' => [
        // Log lines, cache keys, component data, commands, outside calls and notifications can carry names, links and
        // text: none of them is kept. SQL statements are kept without their values.
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        'sql_bindings' => false,
        'queue_info' => true,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    'crons' => [
        'monitor_scheduled_tasks' => false,
    ],

    'tracing' => [
        'sql_bindings' => false,
        'gen_ai' => false,
        'default_integrations' => false,
    ],

];
