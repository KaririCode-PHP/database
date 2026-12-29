<?php

declare(strict_types=1);

namespace KaririCode\Database\Event;

use KaririCode\Database\Contract\DataStoreEvent;

/**
 * A transaction or savepoint opened by DefaultConnection, with the nesting
 * level after it: 1 for the outer transaction, 2 or more for savepoints.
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
 * use KaririCode\Database\Event\TransactionBegun;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $log = new class implements EventDispatcherInterface {
 *     public array $levels = [];
 *
 *     public function dispatch(object $event): object
 *     {
 *         if ($event instanceof TransactionBegun) {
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
 * assert($log->levels === [1, 2]);   // level 2 is a savepoint
 * ```
 *
 * References: ADR-005 (savepoints); ADR-013; SPEC-001 §2.3.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final readonly class TransactionBegun implements DataStoreEvent
{
    public function __construct(
        public int $nestingLevel,
    ) {}
}
