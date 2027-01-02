<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * Another session holds the advisory lock. The caller never goes on
 * without it.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6063. It implements TransactionException, so a catch of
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
 * use KaririCode\Contract\Exception\Runtime;
 * use KaririCode\Database\Exception\AdvisoryLockNotAcquiredException;
 *
 * // advisoryLock() throws it on a server, so the named constructor stands in for it
 * $refused = AdvisoryLockNotAcquiredException::heldByAnotherSession();
 *
 * assert($refused instanceof Runtime);   // a later attempt may succeed
 * assert($refused->getCode() === 6063);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-005; SPEC-001 §12 (code 6063).
 *
 * @see https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
 * @since 6.0.0
 *
 * @api
 */
final class AdvisoryLockNotAcquiredException extends \RuntimeException implements TransactionException, Runtime
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6063] The advisory lock was not acquired; another session holds it.', code: 6063);
    }

    public static function heldByAnotherSession(): self
    {
        return new self();
    }
}
