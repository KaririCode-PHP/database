<?php

declare(strict_types=1);

namespace KaririCode\Database\Event;

use KaririCode\Database\Contract\DataStoreEvent;

/**
 * A failed connect or a failed statement, as a PSR-14 event; for a
 * statement it also carries the SQL and the bound values.
 *
 * Preconditions: none.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none, but listeners receive the bound values, which may
 * hold personal data or secrets: log them only after redaction.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Event\ConnectionError;
 * use KaririCode\Database\Exception\QueryException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $log = new class implements EventDispatcherInterface {
 *     public ?ConnectionError $last = null;
 *
 *     public function dispatch(object $event): object
 *     {
 *         $this->last = $event instanceof ConnectionError ? $event : $this->last;
 *
 *         return $event;
 *     }
 * };
 * $factory = new ConnectionFactory(eventDispatcher: $log);
 * try {
 *     $factory->createConnection(new ConnectionParams('pdo_sqlite'))->executeQuery('SELEC 1');
 * } catch (QueryException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($log->last?->sql === 'SELEC 1' && $log->last->exception === $refused);
 * ```
 *
 * References: ADR-013 (connection events); SPEC-001 §2.3.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
final readonly class ConnectionError implements DataStoreEvent
{
    /**
     * @param array<int|string, mixed> $params
     */
    public function __construct(
        public \Throwable $exception,
        public ?string $sql = null,
        public array $params = [],
    ) {}
}
