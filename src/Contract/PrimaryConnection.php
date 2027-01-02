<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

/**
 * A connection that ReadWriteConnection can follow when it is the primary: it
 * sees each write through a query builder, and knows when the primary refuses
 * a read, so that no replica answers it with old rows (ADR-006).
 *
 * A decorator of an application around the primary implements it by passing
 * both calls on. Around a plain Connection, ReadWriteConnection still works,
 * and you call ensureConnectedToPrimary() after a write through its builder.
 *
 * Preconditions: none.
 * Thread-safety: one connection for one caller at a time.
 * Side effects: none of its own.
 *
 * Example:
 *
 *     // in a decorator of the primary
 *     public function refusesStatements(): bool
 *     {
 *         return $this->primary->refusesStatements();
 *     }
 *
 *     public function createQueryBuilderFor(Connection $connection): QueryBuilder
 *     {
 *         return $this->primary->createQueryBuilderFor($connection);
 *     }
 *
 * References: ADR-006; SPEC-001 §2.1.
 *
 * @see https://www.postgresql.org/docs/current/hot-standby.html
 *
 * @api
 *
 * @since 6.0.0
 */
interface PrimaryConnection extends Connection
{
    /** Whether every statement is NoActiveTransactionException: the transaction is over and a caller still has to end it. */
    public function refusesStatements(): bool;

    /** A builder in the dialect of this connection whose statements run on $connection, which may look at them. */
    public function createQueryBuilderFor(Connection $connection): QueryBuilder;
}
