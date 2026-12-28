<?php

declare(strict_types=1);

namespace KaririCode\Database\Event;

use KaririCode\Database\Contract\DataStoreEvent;

/**
 * A rollback by DefaultConnection, with the nesting level after it and
 * whether only a savepoint was rolled back. A transaction that the server
 * rolled back is reported once, when the caller has ended its last boundary;
 * one that ended without a known rollback (DDL on MySQL, a session lost
 * during COMMIT) is not reported.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     if ($event instanceof TransactionRolledBack && !$event->toSavepoint) {
 *         $outbox->discard();
 *     }
 *
 * References: ADR-005; ADR-013; SPEC-001 §2.3.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final readonly class TransactionRolledBack implements DataStoreEvent
{
    public function __construct(
        public int $nestingLevel,
        public bool $toSavepoint,
    ) {}
}
