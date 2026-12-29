<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

/**
 * Marker shared with kariricode/nosql: every connection, query and
 * transaction event implements it, so one listener observes SQL and NoSQL
 * stores alike.
 *
 * Preconditions: none.
 *
 * Thread-safety: not applicable; the interface has no members.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\DataStoreEvent;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Event\ConnectionEstablished;
 * use KaririCode\Database\Event\QueryExecuted;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 * use Psr\EventDispatcher\EventDispatcherInterface;
 *
 * $metrics = new class implements EventDispatcherInterface {
 *     public array $seen = [];
 *
 *     public function dispatch(object $event): object
 *     {
 *         if ($event instanceof DataStoreEvent) {
 *             $this->seen[] = $event::class;
 *         }
 *
 *         return $event;
 *     }
 * };
 *
 * $factory = new ConnectionFactory(eventDispatcher: $metrics);
 * $factory->createConnection(new ConnectionParams(driver: 'pdo_sqlite'))->executeQuery('SELECT 1');
 *
 * assert($metrics->seen === [ConnectionEstablished::class, QueryExecuted::class]);
 * ```
 *
 * References: ADR-013 (connection events); SPEC-001 §2.3 and §8.
 *
 * @see https://www.php-fig.org/psr/psr-14/
 *
 * @api
 */
interface DataStoreEvent {}
