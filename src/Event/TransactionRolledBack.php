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
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Event\TransactionRolledBack;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $log = new class implements EventDispatcherInterface {
 *     public ?TransactionRolledBack $last = null;
 *
 *     public function dispatch(object $event): object
 *     {
 *         $this->last = $event instanceof TransactionRolledBack ? $event : $this->last;
 *
 *         return $event;
 *     }
 * };
 * $connection = (new ConnectionFactory(eventDispatcher: $log))
 *     ->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->beginTransaction();
 * $connection->rollBack();
 *
 * assert($log->last?->nestingLevel === 0 && !$log->last->toSavepoint);
 * ```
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
