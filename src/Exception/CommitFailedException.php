<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * Nothing of the transaction is stored, although its callback returned: a
 * statement had failed and the callback hid the error, after which
 * PostgreSQL answers COMMIT with a rollback. getPrevious() is that error.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6062. It implements TransactionException, so a catch of
 * that name takes it.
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
 * use KaririCode\Database\Exception\CommitFailedException;
 * use KaririCode\Database\Exception\UniqueViolationException;
 *
 * // DefaultConnection throws it on PostgreSQL, so the named constructor stands in for it
 * $hidden = UniqueViolationException::byStatement();
 * $refused = CommitFailedException::afterFailedStatement($hidden);
 *
 * assert($refused->getPrevious() === $hidden);
 * assert($refused->getCode() === 6062);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-005; SPEC-001 §12 (code 6062).
 *
 * @see https://www.postgresql.org/docs/current/sql-commit.html
 * @since 6.0.0
 *
 * @api
 */
final class CommitFailedException extends \RuntimeException implements TransactionException, Runtime
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6062] The transaction could not be committed.', code: 6062, previous: $previous);
    }

    public static function afterFailedStatement(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
