<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Exception\ConnectionException;

/**
 * What the server did with the transaction of a session, whatever the
 * connection counted: a deadlock or a lost session ends it, DDL on MySQL
 * commits it, and PostgreSQL turns the COMMIT of a failed one into a
 * rollback without an error.
 *
 * Preconditions: ask after a statement of a transaction that this package
 * opened. A driver whose native handle is not a \PDO is believed unless the
 * session was lost.
 *
 * Thread-safety: as safe as the session.
 *
 * Side effects: runs "DO 0" on MySQL and MariaDB after a failed statement,
 * since an error packet does not say whether the transaction is still open.
 *
 * Example:
 *
 *     $over = $serverTransaction->isOver($deadlock);   // true on MySQL, false on PostgreSQL
 *
 * References: ADR-005 (nested transactions); SPEC-001 §4.5.
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html
 * @since 5.2.0
 *
 * @internal
 */
final readonly class ServerTransaction
{
    private const int DEADLOCK = 6035;

    /** MySQL rolls back the whole transaction on a deadlock, and on a lock timeout when it is configured to. */
    private const array MYSQL_ROLLBACKS = [self::DEADLOCK, 6036];

    public function __construct(
        private DriverConnection $driverConnection,
        private Platform $platform,
    ) {}

    /** @param ?\Throwable $failure what the last statement threw, or null when it succeeded */
    public function isOver(?\Throwable $failure): bool
    {
        if ($failure instanceof ConnectionException || $this->isMySql() && $failure?->getCode() === self::DEADLOCK) {
            return true;
        }

        // On a success the handle knows; only MySQL has to be asked, since its error packet carries no status.
        if ($this->isMySql() && ($failure !== null || $this->isClosedOnTheHandle())) {
            return $this->isClosedAfterAnAnswer();
        }

        return $this->isClosedOnTheHandle();
    }

    /**
     * Leaves no transaction on a session whose transaction is over.
     *
     * @return bool whether nothing of it is stored: a statement of its own, such as DDL on MySQL, may have committed it
     */
    public function clear(?\Throwable $failure): bool
    {
        if (!$this->isClosedOnTheHandle() && $this->rollBack()) {
            return true;
        }

        return $failure !== null
            && (!$this->isMySql() || $failure instanceof ConnectionException || in_array($failure->getCode(), self::MYSQL_ROLLBACKS, true));
    }

    /** Whether PostgreSQL would answer COMMIT with a rollback: after an error it refuses every statement. */
    public function refusesToCommit(): bool
    {
        if (!$this->platform->version->isPostgreSql()) {
            return false;
        }

        try {
            $this->driverConnection->exec('SELECT 1');

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return bool whether the rollback was done */
    public function rollBack(): bool
    {
        try {
            $this->driverConnection->rollBack();

            return true;
        } catch (\Throwable) {
            return false; // the caller has the failure that led here
        }
    }

    private function isClosedOnTheHandle(): bool
    {
        $native = $this->driverConnection->nativeConnection();

        return $native instanceof \PDO && !$native->inTransaction();
    }

    /** Any answer without an error brings the status that the handle reads. */
    private function isClosedAfterAnAnswer(): bool
    {
        try {
            $this->driverConnection->exec('DO 0');

            return $this->isClosedOnTheHandle();
        } catch (ConnectionException) {
            return true;
        } catch (\Throwable) {
            return false; // an unbuffered result is still open, so the transaction is too
        }
    }

    private function isMySql(): bool
    {
        return $this->platform->version->isMySQL() || $this->platform->version->isMariaDb();
    }
}
