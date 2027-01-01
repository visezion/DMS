<?php

return [

    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION', null),
            'table' => env('DB_QUEUE_TABLE', 'queue_jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            // Longer than the longest job timeout (package import and imaging hashing: 3600 s). A shorter value hands a
            // running job to a second worker, which then marks it failed ("attempted too many times") while it still works.
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 3900),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            // Longer than the longest job timeout (package import and imaging hashing: 3600 s). A shorter value hands a
            // running job to a second worker, which then marks it failed ("attempted too many times") while it still works.
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 3900),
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
            // Longer than the longest job timeout (package import and imaging hashing: 3600 s). A shorter value hands a
            // running job to a second worker, which then marks it failed ("attempted too many times") while it still works.
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 3900),
            'block_for' => null,
            'after_commit' => false,
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => env('DB_QUEUE_BATCH_TABLE', 'queue_job_batches'),
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => env('DB_QUEUE_FAILED_TABLE', 'queue_failed_jobs'),
    ],

];
