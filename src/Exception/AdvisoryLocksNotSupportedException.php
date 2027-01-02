<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database has no advisory locks, as SQLite.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6083. It implements PlatformException, so a catch of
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
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\AdvisoryLocksNotSupportedException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->advisoryLock(42);
 * } catch (AdvisoryLocksNotSupportedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert(!$connection->platform->supportsAdvisoryLocks());
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-003, ADR-005; SPEC-001 §12 (code
 * 6083).
 *
 * @see https://www.sqlite.org/lockingv3.html
 * @since 6.0.0
 *
 * @api
 */
final class AdvisoryLocksNotSupportedException extends \RuntimeException implements PlatformException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6083] This platform does not support advisory locks.', code: 6083);
    }

    public static function byPlatform(): self
    {
        return new self();
    }
}
