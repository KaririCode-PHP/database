<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The SQLSTATE that every QueryException tells, and how it is read from
 * the error of the driver, so that the failures of a statement do not each
 * repeat it.
 *
 * Preconditions: used by the final failures that implement QueryException;
 * each sets the property in its constructor.
 *
 * Thread-safety: an exception belongs to the call that threw it.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $sqlState = UniqueViolationException::byStatement($driverError)->sqlState;   // '23505'
 *
 * References: Spec V4.8.1 §8.4 (typed data); ADR-004; ADR-017.
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @internal
 */
trait CarriesSqlState
{
    /** SQLSTATE of the driver error, when the previous exception carries one. */
    public readonly ?string $sqlState;

    private static function sqlStateOf(?\Throwable $driverError): ?string
    {
        if (!$driverError instanceof \PDOException) {
            return null;
        }

        // An error that PDO tells only in errorInfo() has no code of its own.
        return self::stateIn($driverError->getCode()) ?? self::stateIn($driverError->errorInfo[0] ?? null);
    }

    private static function stateIn(mixed $told): ?string
    {
        return is_string($told) && $told !== '' ? $told : null;
    }
}
