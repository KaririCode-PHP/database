<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A nested transaction needs savepoints, and the platform has none. It is
 * refused: without them the inner transaction could not be undone alone.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6081. It implements PlatformException, so a catch of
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
 * use KaririCode\Contract\Exception\Configuration;
 * use KaririCode\Database\Exception\SavepointsNotSupportedException;
 *
 * // the three platforms of this package have savepoints, so the named constructor stands in for one that has none
 * $refused = SavepointsNotSupportedException::byPlatform();
 *
 * assert($refused instanceof Configuration);
 * assert($refused->getCode() === 6081);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-003, ADR-005; SPEC-001 §12 (code
 * 6081).
 *
 * @see https://www.postgresql.org/docs/current/sql-savepoint.html
 * @since 6.0.0
 *
 * @api
 */
final class SavepointsNotSupportedException extends \RuntimeException implements PlatformException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6081] This platform does not support savepoints.', code: 6081);
    }

    public static function byPlatform(): self
    {
        return new self();
    }
}
