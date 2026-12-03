<?php

declare(strict_types=1);

namespace CodeVault;

use PDO;
use PDOStatement;

/**
 * Thin PDO wrapper: lazy connection, prepared-statement helpers, and a
 * transaction closure. Every query goes through prepared statements —
 * no raw string interpolation anywhere in the core.
 */
class Database
{
    private ?PDO $pdo = null;

    public function __construct(
        private readonly string $host,
        private readonly string $port,
        private readonly string $database,
        private readonly string $username,
        private readonly string $password,
        private readonly string $charset = 'utf8mb4'
    ) {
    }

    public function connection(): PDO
    {
        if ($this->pdo === null) {
            $dsn = "mysql:host={$this->host};port={$this->port};dbname={$this->database};charset={$this->charset}";

            // MySQL restarts / brief outages should not instantly fatal the
            // whole request (that produced repeated "Can't connect to local
            // MySQL server through socket ... (111)" outages). Retry a couple
            // of times with short backoff; a genuine outage still surfaces as
            // a PDOException (logged), just after a ~600ms grace period.
            $attempts = 0;

            while ($this->pdo === null) {
                try {
                    $this->pdo = new PDO($dsn, $this->username, $this->password, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]);
                } catch (\PDOException $e) {
                    $attempts++;

                    if ($attempts >= 3) {
                        // Log connection details for debugging
                        error_log("Database connection failed: host={$this->host}, port={$this->port}, database={$this->database}, user={$this->username}");
                        throw $e;
                    }

                    usleep(200000 * $attempts);
                }
            }
        }

        return $this->pdo;
    }

    public function statement(string $sql, array $bindings = []): PDOStatement
    {
        $stmt = $this->connection()->prepare($sql);

        try {
            $stmt->execute($bindings);
        } catch (\PDOException $e) {
            throw self::explained($e, $sql);
        }

        return $stmt;
    }

    /**
     * Re-throws a PDOException with the two failure classes that otherwise
     * reach the error log as bare "SQLSTATE[HY000]: General error" lines and
     * send whoever reads it in circles:
     *
     *  - error 1881: the MySQL server was STARTED with innodb_force_recovery
     *    > 0 (nearly always after a crash/corruption scare), which refuses
     *    every InnoDB write. No application change can lift it — the server
     *    must finish recovery and be restarted normally. The enriched
     *    message says exactly that, so the log entry is a runbook pointer
     *    instead of a mystery. (Live case: every client-registration OTP
     *    write fatalling with "General error: 1881" for days.)
     *  - SQLSTATE 2006/2013: the server connection died mid-statement
     *    (restart, crash, timeout) — a restart hint saves the first
     *    diagnostic round.
     *
     * The exception class is preserved (PDOException, same SQLSTATE code) so
     * every existing catch site keeps working unchanged.
     */
    private static function explained(\PDOException $e, string $sql): \PDOException
    {
        $info = $e->errorInfo ?? [];
        $driverCode = (int) ($info[1] ?? 0);
        $message = (string) $e->getMessage();

        if ($driverCode === 1881 || str_contains($message, 'innodb_force_recovery')) {
            return new \PDOException(
                'Database write refused: the MySQL server is running in InnoDB forced-recovery mode'
                . ' (innodb_force_recovery > 0), which rejects every write — the application cannot lift this.'
                . ' Complete the InnoDB recovery, then restart MySQL WITHOUT innodb_force_recovery (or set it to 0).'
                . ' Original error: ' . $message,
                (int) $e->getCode()
            );
        }

        $sqlstate = (string) ($info[0] ?? $e->getCode());
        if ($sqlstate === '2006' || $sqlstate === '2013' || str_contains($message, 'MySQL server has gone away')) {
            return new \PDOException(
                'Database connection lost during the query (the MySQL server likely restarted, crashed, or timed out).'
                . ' Original error: ' . $message,
                (int) $e->getCode()
            );
        }

        return $e;
    }

    public function select(string $sql, array $bindings = []): array
    {
        return $this->statement($sql, $bindings)->fetchAll();
    }

    public function selectOne(string $sql, array $bindings = []): ?array
    {
        $row = $this->statement($sql, $bindings)->fetch();

        return $row === false ? null : $row;
    }

    public function insert(string $sql, array $bindings = []): string
    {
        $this->statement($sql, $bindings);

        return $this->connection()->lastInsertId();
    }

    public function update(string $sql, array $bindings = []): int
    {
        return $this->statement($sql, $bindings)->rowCount();
    }

    public function delete(string $sql, array $bindings = []): int
    {
        return $this->statement($sql, $bindings)->rowCount();
    }

    public function transaction(callable $callback): mixed
    {
        $pdo = $this->connection();
        $pdo->beginTransaction();

        try {
            $result = $callback($this);
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }
}
