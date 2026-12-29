<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The connection asks for TLS with an option its driver cannot apply: a
 * parameter that belongs to another database's connection string, the file
 * of an authority that cannot be read, a verification attribute that
 * starts no TLS, any of them on a Unix socket of PostgreSQL. The driver
 * refuses before it connects, since going on would mean plain text or a
 * server nobody checked.
 *
 * Preconditions: none; instances come only from the named factory (the
 * constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Family: Contract\Exception\Configuration. The message is fixed and
 * carries the [DB_nnnn] code; the option is a typed property and its value
 * is left out (E-047).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\UnusableTlsOptionException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $params = new ConnectionParams('pdo_pgsql', host: 'db', tlsCaFile: '/no/such/ca.pem');
 * try {
 *     (new ConnectionFactory())->createConnection($params);   // refused before connecting
 * } catch (UnusableTlsOptionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->option === 'tlsCaFile');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-018; SPEC-001 §12 (code 6021).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9325
 * @since 5.2.0
 *
 * @api
 */
final class UnusableTlsOptionException extends \RuntimeException implements DatabaseException, Configuration
{
    /** The option as the configuration names it, such as sslmode or tlsCaFile. */
    public private(set) string $option = '';

    private function __construct(string $message, int $code, ?\Throwable $previous = null)
    {
        parent::__construct(message: $message, code: $code, previous: $previous);
    }

    /** $option is the name the configuration gives, never its value. */
    public static function named(string $option): self
    {
        $unusable = new self(message: '[DB_6021] The driver cannot apply the TLS option named in $option: over a network set tlsCaFile, or tls_ca_file in a DSN, to a readable CA file; a Unix socket takes none.', code: 6021);
        $unusable->option = $option;

        return $unusable;
    }
}
