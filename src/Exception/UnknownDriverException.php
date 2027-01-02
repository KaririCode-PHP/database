<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The configuration names a driver that this package does not have.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6020. It implements ConfigurationException, so a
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
 * use KaririCode\Database\Exception\UnknownDriverException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * try {
 *     (new ConnectionParams('oci8'))->driverType();
 * } catch (UnknownDriverException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6020);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-001; SPEC-001 §12 (code 6020).
 *
 * @see https://www.php.net/manual/en/pdo.drivers.php
 * @since 6.0.0
 *
 * @api
 */
final class UnknownDriverException extends \RuntimeException implements ConfigurationException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6020] Unknown driver: the supported drivers are pdo_mysql, pdo_pgsql and pdo_sqlite.', code: 6020);
    }

    public static function ofConnection(): self
    {
        return new self();
    }
}
