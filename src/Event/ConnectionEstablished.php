<?php

declare(strict_types=1);

namespace KaririCode\Database\Event;

use KaririCode\Database\Contract\DataStoreEvent;

/**
 * A session opened by ConnectionFactory: the registry name of the
 * connection, the driver and how long the connect took, in milliseconds.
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
 * use KaririCode\Database\Event\ConnectionEstablished;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $log = new class implements EventDispatcherInterface {
 *     public array $events = [];
 *
 *     public function dispatch(object $event): object
 *     {
 *         return $this->events[] = $event;
 *     }
 * };
 *
 * (new ConnectionFactory(eventDispatcher: $log))
 *     ->createConnection(new ConnectionParams('pdo_sqlite'), name: 'reporting');
 * [$opened] = $log->events;
 *
 * assert($opened instanceof ConnectionEstablished && $opened->connectionName === 'reporting');
 * assert($opened->driverType === 'pdo_sqlite' && $opened->durationMs >= 0.0);
 * ```
 *
 * References: ADR-013; SPEC-001 §2.3.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final readonly class ConnectionEstablished implements DataStoreEvent
{
    public function __construct(
        public string $connectionName,
        public string $driverType,
        public float $durationMs,
    ) {}
}
