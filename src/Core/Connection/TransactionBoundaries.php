<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Exception\TransactionException;

/**
 * Counts the boundaries of one transaction: the outer BEGIN and the
 * savepoints inside it. When the transaction is over before its callers are
 * done, the level is 0 and the boundaries they still have to end are kept,
 * so that nothing runs outside a transaction that they believe in.
 *
 * Preconditions: the connection reports each change after the server did
 * it; nothing here talks to a server.
 *
 * Thread-safety: the state of one session; not safe to share.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $boundaries = new TransactionBoundaries();
 *     $boundaries->open();
 *     $boundaries->end(unfinished: 1, cause: $deadlock, rolledBack: true);
 *     $boundaries->requireTransaction();   // TransactionException 6060
 *
 * References: ADR-005 (nested transactions); SPEC-001 §4.5.
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/innodb-error-handling.html
 * @since 5.2.0
 *
 * @internal
 */
final class TransactionBoundaries
{
    /** 0 without a transaction, 1 inside one, one more for each savepoint. */
    public private(set) int $level = 0;

    /** The boundaries that callers still have to end although the transaction is over. */
    public private(set) int $unfinished = 0;

    /** The last statement of the transaction, when it failed. */
    public private(set) ?\Throwable $failure = null;

    /** Whether a statement of the transaction succeeded, so that a refused commit loses something. */
    public private(set) bool $ranStatement = false;

    /** Whether the last statement may have failed after its answer, among rows or results that nobody read. */
    public private(set) bool $failureMayBeUnread = false;

    /** The boundary of the innermost callback of transactional() that is running; 0 outside one. */
    private int $ofCallback = 0;

    /** The failure that ended the transaction whose boundaries are unfinished. */
    public private(set) ?\Throwable $cause = null;

    private bool $rolledBack = false;

    private bool $commitRefused = false;

    public function depth(): int
    {
        return $this->level + $this->unfinished;
    }

    /** Whether a caller believes in a transaction that is over, so that a statement would commit by itself. */
    public function refusesStatements(): bool
    {
        return $this->level === 0 && ($this->unfinished > 0 || $this->ofCallback > 0);
    }

    /** @throws TransactionException 6060 */
    public function requireTransaction(): void
    {
        if ($this->refusesStatements()) {
            throw TransactionException::noActiveTransaction($this->cause);
        }
    }

    /** @throws TransactionException 6060 when the transaction is over and its callers are not done */
    public function requireNoneUnfinished(): void
    {
        if ($this->unfinished > 0) {
            throw TransactionException::noActiveTransaction($this->cause);
        }
    }

    public function open(): void
    {
        if ($this->level === 0) {
            $this->ranStatement = false;
            $this->failureMayBeUnread = false;
            $this->commitRefused = false;
        }

        ++$this->level;
    }

    public function close(): void
    {
        if (--$this->level === 0) {
            $this->failure = null;
            $this->failureMayBeUnread = false;
        }
    }

    public function record(?\Throwable $failure): void
    {
        $this->failure = $failure;
        $this->ranStatement = $this->ranStatement || $failure === null;
        // An answer without an error says that nothing before it failed; an error leaves that open.
        $this->failureMayBeUnread = $this->failureMayBeUnread && $failure !== null;
    }

    /** The statement that was just recorded may still fail, and nobody has to read that far. */
    public function expectUnreadFailure(): void
    {
        $this->failureMayBeUnread = true;
    }

    /** The transaction is over: $unfinished boundaries wait for their callers. */
    public function end(int $unfinished, ?\Throwable $cause, bool $rolledBack): void
    {
        $this->level = 0;
        $this->failure = null;
        $this->failureMayBeUnread = false;
        $this->unfinished = $unfinished;
        $this->cause = $cause;
        $this->rolledBack = $rolledBack;
    }

    /**
     * A caller ends one of the unfinished boundaries; that of a running
     * callback is left to transactional().
     *
     * @return bool whether it was the last one of a transaction that the server rolled back
     */
    public function finish(): bool
    {
        if ($this->unfinished <= $this->ofCallback) {
            return false;
        }

        if (--$this->unfinished > 0) {
            return false;
        }

        $this->cause = null;

        return $this->rolledBack;
    }

    /** The commit ended the transaction and failed: the usual rollBack() that follows has nothing to do. */
    public function refuseCommit(): void
    {
        $this->commitRefused = true;
    }

    /** @return bool whether a refused commit was waiting for this rollBack() */
    public function forgetRefusedCommit(): bool
    {
        $refused = $this->commitRefused;
        $this->commitRefused = false;

        return $refused;
    }

    /**
     * transactional() starts, at the depth it has to leave behind: the
     * boundaries above it are its own to end, whatever the callback around it
     * did.
     *
     * @return int what leave() needs
     */
    public function enterTransactional(): int
    {
        $around = $this->ofCallback;
        $this->ofCallback = min($around, $this->depth());

        return $around;
    }

    /** @return int what leave() needs */
    public function enterCallback(): int
    {
        $around = $this->ofCallback;
        $this->ofCallback = $this->depth();

        return $around;
    }

    public function leave(int $around): void
    {
        $this->ofCallback = $around;
    }
}
