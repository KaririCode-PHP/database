<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database server rejects the account or the password of the
 * configuration, or gives the account no access to the database. Retrying
 * does not help.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6012. It implements ConfigurationException, so a
 * catch of that name takes it.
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
 * use KaririCode\Database\Core\Driver\ExceptionConverter\PostgreSqlExceptionConverter;
 * use KaririCode\Database\Exception\CredentialsRejectedException;
 *
 * $refused = new PDOException('FATAL: password authentication failed for user "app"');
 *
 * $converted = (new PostgreSqlExceptionConverter())->convertConnectFailure($refused);
 *
 * assert($converted instanceof CredentialsRejectedException);
 * assert(!str_contains($converted->getMessage(), 'app'));   // the name of the account stays on getPrevious()
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; SPEC-001 §12 (code 6012).
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 6.0.0
 *
 * @api
 */
final class CredentialsRejectedException extends \RuntimeException implements ConfigurationException
{
    private function __construct(?\Throwable $previous)
    {
        parent::__construct(message: '[DB_6012] The database server rejected the configured credentials.', code: 6012, previous: $previous);
    }

    public static function byServer(?\Throwable $previous = null): self
    {
        return new self($previous);
    }
}
