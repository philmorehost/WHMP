<?php

declare(strict_types=1);

// Durable queue for QUEUE_DRIVER=database — the shared-hosting option for
// hosts without Redis. Jobs (SendEmailJob, AcceptOrderJob, ...) are
// serialised here by web requests and drained inside the ONE system cron
// (bin/cron.php, overlap-locked) instead of inline in the request that
// queued them, so a slow SMTP server can no longer hold PHP workers
// hostage. `available_at` lets a failed drain be retried after a delay.
//
// Single-consumer by design: the cron's flock lock means one drain at a
// time, so pop() claims a row with a plain SELECT + DELETE inside a
// transaction rather than SKIP LOCKED machinery.

return [
    'up' => [
        <<<'SQL'
        CREATE TABLE IF NOT EXISTS queue_jobs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            queue VARCHAR(50) NOT NULL DEFAULT 'default',
            payload LONGTEXT NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            available_at INT UNSIGNED NOT NULL,
            created_at INT UNSIGNED NOT NULL,
            INDEX idx_pop (queue, available_at, id)
        )
        SQL,
    ],
    'down' => [
        'DROP TABLE IF EXISTS queue_jobs',
    ],
];
