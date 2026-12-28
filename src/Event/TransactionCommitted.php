<?php

declare(strict_types=1);

namespace KaririCode\Database\Event;

use KaririCode\Database\Contract\DataStoreEvent;

/**
 * A commit or a savepoint release by DefaultConnection, with the nesting
 * level after it: 0 when the outer transaction committed.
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
 * use KaririCode\Database\Event\TransactionCommitted;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $log = new class implements EventDispatcherInterface {
 *     public array $levels = [];
 *
 *     public function dispatch(object $event): object
 *     {
 *         if ($event instanceof TransactionCommitted) {
 *             $this->levels[] = $event->nestingLevel;
 *         }
 *
 *         return $event;
 *     }
 * };
 * $connection = (new ConnectionFactory(eventDispatcher: $log))
 *     ->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->transactional(fn() => $connection->transactional(fn() => null));
 *
 * assert($log->levels === [1, 0]);   // 0: now the data is durable, send the e-mails
 * ```
 *
 * References: ADR-005; ADR-013; SPEC-001 §2.3.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final readonly class TransactionCommitted implements DataStoreEvent
{
    public function __construct(
        public int $nestingLevel,
    ) {}
}
