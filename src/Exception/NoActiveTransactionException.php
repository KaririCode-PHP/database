<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A caller believes in a transaction that never began, or that is over:
 * the server ended it, or the callback of transactional() did. When the
 * server ended it, getPrevious() is the failure that did.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6060. It implements TransactionException, so a catch
 * of that name takes it.
 *
 * Preconditions: none; instances come only from the named constructor (the
 * constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\NoActiveTransactionException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->commit();
 * } catch (NoActiveTransactionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getPrevious() === null);   // none began
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-005; SPEC-001 §12 (code 6060).
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/innodb-error-handling.html
 * @since 6.0.0
 *
 * @api
 */
final class NoActiveTransactionException extends \RuntimeException implements TransactionException, Configuration
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6060] There is no active transaction.', code: 6060, previous: $previous);
    }

    /** $previous is the failure that ended the transaction, when there was one. */
    public static function onConnection(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
