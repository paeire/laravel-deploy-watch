<?php

use Paeire\LaravelDeployWatch\Checks\ExpectedDeployment;
use Paeire\LaravelDeployWatch\Checks\ExpectedWorkers;
use Paeire\LaravelDeployWatch\Checks\OpenDeployments;
use Paeire\LaravelDeployWatch\Checks\WorkerVersions;

return [
    'enabled' => (bool) env('DEPLOY_WATCH_ENABLED', true),

    'app' => env('DEPLOY_WATCH_APP', env('APP_NAME', 'laravel')),

    'server' => env('DEPLOY_WATCH_SERVER'),

    'connection' => env('DEPLOY_WATCH_CONNECTION'),

    'version' => env('DEPLOY_WATCH_VERSION'),

    'version_file' => env('DEPLOY_WATCH_VERSION_FILE'),

    'version_resolver' => null,

    'heartbeat_seconds' => (int) env('DEPLOY_WATCH_HEARTBEAT', 15),

    'write_timeout_seconds' => (int) env('DEPLOY_WATCH_WRITE_TIMEOUT', 2),

    'silent_after_seconds' => (int) env('DEPLOY_WATCH_SILENT_AFTER', 60),

    'grace_seconds' => (int) env('DEPLOY_WATCH_GRACE', 300),

    'busy_tolerance_seconds' => [
        'default' => (int) env('DEPLOY_WATCH_BUSY_TOLERANCE', 3600),
        'queues' => [],
    ],

    'deployment_timeout_seconds' => (int) env('DEPLOY_WATCH_DEPLOYMENT_TIMEOUT', 3600),

    'join_window_seconds' => (int) env('DEPLOY_WATCH_JOIN_WINDOW', 900),

    'forget_processes_after_seconds' => (int) env('DEPLOY_WATCH_FORGET_AFTER', 604800),

    'ignored_jobs' => [],

    'checks' => [
        ExpectedWorkers::class,
        WorkerVersions::class,
        ExpectedDeployment::class,
        OpenDeployments::class,
    ],
];
