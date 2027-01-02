<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Contract\DriverConnection;
use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\LockTimeoutException;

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
 * The connection runs it too, before what follows a statement that may have
 * failed after its answer.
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
    /** What MySQL is asked: it does nothing, and its answer says whether a transaction is open. */
    public const string QUESTION = 'DO 0';

    /**
     * The statements of MySQL that end with their first result, also after a comment and with a ";" between quotes or in
     * a comment. Another one, such as CALL, or two of them may go on after it. A backslash between quotes counts as
     * another one: what it means depends on the sql_mode.
     */
    private const string ONE_RESULT = <<<'REGEX'
        ~\A(?:[\s(]|(?<comment>/\*(?!M?!).*?\*/|(?:\#|--(?=\s))[^\n]*+))*+
        (?:SELECT|WITH|VALUES|TABLE|SHOW|EXPLAIN|INSERT|REPLACE|UPDATE|DELETE|LOAD)\b
        (?:[^;]*+|(?:(?&comment)|[^;'"`\#/-]++|/(?!\*)|-(?!-)|'[^'\\]*+'|"[^"\\]*+"|`[^`]*+`)*+);?\s*+\z~isx
        REGEX;

    public function __construct(
        private DriverConnection $driverConnection,
        private Platform $platform,
    ) {}

    /** @param ?\Throwable $failure what the last statement threw, or null when it succeeded */
    public function isOver(?\Throwable $failure): bool
    {
        if ($failure instanceof ConnectionException || $this->isMySql() && $failure instanceof DeadlockException) {
            return true;
        }

        // On a success the handle knows; only MySQL has to be asked, since its error packet carries no status.
        if ($this->isMySql() && ($failure !== null || $this->isClosedOnTheHandle())) {
            return $this->isClosedAfterAnAnswer();
        }

        return $this->isClosedOnTheHandle();
    }

    /**
     * Whether a statement of MySQL may still fail after its answer: among the rows that PDO leaves on the server
     * until they are read, or in the next result of a procedure. PDO drops that failure when nobody reads so far.
     */
    public function mayFailUnread(string $sql, Result $result): bool
    {
        if (!$this->isMySql()) {
            return false;
        }

        return preg_match(self::ONE_RESULT, $sql) !== 1 || $result->columnCount() > 0 && $this->leavesRowsOnTheServer();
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

        if (!$this->isMySql()) {
            return $failure !== null;
        }

        // MySQL rolls back the whole transaction on a deadlock, and on a lock timeout when it is configured to.
        return $failure instanceof ConnectionException || $failure instanceof DeadlockException || $failure instanceof LockTimeoutException;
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

    /** Whether the session is in a transaction, also in one that the application opened with SQL of its own. */
    public function isOpenOnTheHandle(): bool
    {
        $native = $this->driverConnection->nativeConnection();

        return $native instanceof \PDO && $native->inTransaction();
    }

    /** Without a \PDO nobody knows, which is neither open nor closed. */
    private function isClosedOnTheHandle(): bool
    {
        $native = $this->driverConnection->nativeConnection();

        return $native instanceof \PDO && !$native->inTransaction();
    }

    private function leavesRowsOnTheServer(): bool
    {
        $native = $this->driverConnection->nativeConnection();

        return $native instanceof \PDO
            && $native->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
            && !(bool) $native->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
    }

    /** Any answer without an error brings the status that the handle reads. */
    private function isClosedAfterAnAnswer(): bool
    {
        try {
            $this->driverConnection->exec(self::QUESTION);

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
