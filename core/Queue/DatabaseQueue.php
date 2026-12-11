<?php

declare(strict_types=1);

namespace CodeVault\Queue;

use CodeVault\Database;
use Throwable;

/**
 * Queue on the SQL database — the shared-hosting answer when Redis isn't
 * available and inline (sync) sending burns web-request workers. Web
 * requests only INSERT a serialised job (sub-millisecond, no network);
 * the ONE system cron (bin/cron.php, overlap-locked) drains the table
 * afterwards, so slow SMTP servers can never hold a page open again.
 *
 * Single consumer by design: the cron's flock guarantees one drain at a
 * time, so pop() claims with a plain SELECT + DELETE inside a transaction
 * instead of SKIP LOCKED machinery. A serialised job that fails to
 * unserialize (class renamed across releases, like the SendEmailJob
 * comment warns) is dropped rather than wedging the queue head forever.
 */
final class DatabaseQueue implements QueueInterface
{
    public function __construct(
        private readonly Database $db
    ) {
    }

    public function push(Job $job): void
    {
        $now = time();

        $this->db->insert(
            'INSERT INTO queue_jobs (queue, payload, attempts, available_at, created_at) VALUES (?, ?, 0, ?, ?)',
            [$job->queue(), serialize($job), $now, $now]
        );
    }

    public function pop(string $queue = 'default'): ?Job
    {
        $row = null;

        // The cron's overlap lock serialises consumers; the transaction just
        // keeps the read-then-delete pair atomic against a stray second drain.
        $this->db->transaction(static function (Database $db) use ($queue, &$row): void {
            $row = $db->selectOne(
                'SELECT id, payload FROM queue_jobs WHERE queue = ? AND available_at <= ? ORDER BY id ASC LIMIT 1',
                [$queue, time()]
            );

            if ($row === null) {
                return;
            }

            $db->delete('DELETE FROM queue_jobs WHERE id = ?', [(int) $row['id']]);
        });

        if ($row === null) {
            return null;
        }

        try {
            $job = unserialize((string) $row['payload'], ['allowed_classes' => true]);
        } catch (Throwable) {
            return null;
        }

        return $job instanceof Job ? $job : null;
    }

    public function size(string $queue = 'default'): int
    {
        $row = $this->db->selectOne('SELECT COUNT(*) AS n FROM queue_jobs WHERE queue = ?', [$queue]);

        return (int) ($row['n'] ?? 0);
    }
}
