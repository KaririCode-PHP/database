<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The charset of the connection has characters that no name of a charset
 * has. It goes into the connection string or into SET NAMES, so it is
 * refused before the driver connects (CWE-74).
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6019. It implements ConfigurationException, so a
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
 * use KaririCode\Database\Core\Driver\PdoMySqlDriver;
 * use KaririCode\Database\Exception\InvalidCharsetException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * try {
 *     (new PdoMySqlDriver())->connect(new ConnectionParams('pdo_mysql', charset: 'utf8mb4;port=1'));
 * } catch (InvalidCharsetException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getPrevious() === null);   // refused before the driver connects
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-011, ADR-019; SPEC-001 §12 (code
 * 6019).
 *
 * @see https://www.php.net/manual/en/ref.pdo-mysql.connection.php
 * @since 6.0.0
 *
 * @api
 */
final class InvalidCharsetException extends \RuntimeException implements ConfigurationException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6019] Invalid charset: only letters, digits, hyphen and underscore are allowed.', code: 6019);
    }

    public static function ofConnection(): self
    {
        return new self();
    }
}
