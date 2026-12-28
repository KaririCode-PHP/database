<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

/**
 * Decorates a Driver to add behaviour around the connect and every
 * statement (logging, profiling, retrying the connect, switching the
 * tenant schema) without touching the drivers.
 *
 * Preconditions: wrap() returns a Driver that delegates to the one it
 * received. ConnectionFactory applies the list outermost first.
 *
 * Thread-safety: up to the implementation: LoggingMiddleware is
 * stateless, ProfilingMiddleware collects profiles.
 *
 * Side effects: those of the decoration.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Contract\Driver;
 * use KaririCode\Database\Contract\Middleware;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $audit = new class implements Middleware {
 *     public int $wrapped = 0;
 *
 *     public function wrap(Driver $driver): Driver
 *     {
 *         ++$this->wrapped;
 *
 *         return $driver;   // a real one returns a Driver that delegates to $driver
 *     }
 * };
 *
 * (new ConnectionFactory([$audit]))->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 *
 * assert($audit->wrapped === 1);
 * ```
 *
 * References: ADR-002 (middleware pipeline and order); SPEC-001 §2.1.
 *
 * @see https://en.wikipedia.org/wiki/Decorator_pattern
 *
 * @api
 */
interface Middleware
{
    public function wrap(Driver $driver): Driver;
}
