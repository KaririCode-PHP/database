<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * The database server could not be reached, refused the connection as full
 * or dropped the session; usually transient, so a retry policy may try
 * again. RetryMiddleware retries a connect for this name only.
 *
 * Implemented by the final failures ConnectionFailedException (6010),
 * ConnectionLostException (6011) and TooManyConnectionsException (6015).
 * Until 5.2 it was one class with all of these codes (ADR-017); a catch of
 * this name keeps working.
 *
 * Preconditions: none.
 *
 * Thread-safety: not applicable (interface).
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
 * use KaririCode\Database\Exception\ConnectionException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $params = new ConnectionParams('pdo_sqlite', database: '/no/such/directory/shop.db');
 * try {
 *     (new ConnectionFactory())->createConnection($params);
 * } catch (ConnectionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6010);
 * assert((new TransientFailureRetryPolicy())->shouldRetry($refused, attempt: 1));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; ADR-017; SPEC-001 §12.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
interface ConnectionException extends DatabaseException, Runtime {}
