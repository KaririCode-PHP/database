<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\ExceptionConverter;

use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\ParameterMismatchException;
use KaririCode\Database\Exception\TooManyConnectionsException;

/**
 * PostgreSQL error conversion. Statement errors carry the full SQLSTATE
 * (23505 unique, 23503 foreign key, 40P01 deadlock, 42P01 unknown table).
 * libpq reports every refused connection as 08006, so at connect time the
 * server message decides between wrong credentials, an unknown database
 * and a full server. A missing parameter is 08P01, a protocol violation,
 * which the message tells from a broken connection. The message tells a
 * lost session (6011) too: the server calls an error that ends it FATAL,
 * and when it sent none, libpq says what it found under HY000.
 *
 * Preconditions: the messages are matched in English, the default of the
 * server (lc_messages) and of libpq (the locale of the process); with
 * translated messages a refused connection and a missing parameter are
 * ConnectionFailedException (6010). A lost session is known in every
 * language by the state that PDO gives of the connection, when the
 * converter has it.
 *
 * Thread-safety: stateless.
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
 * ```
 *
 * References: ADR-004; SPEC-001 §3.1.
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @see https://www.postgresql.org/docs/current/runtime-config-logging.html#RUNTIME-CONFIG-SEVERITY-LEVELS
 *
 * @api
 */
final class PostgreSqlExceptionConverter extends AbstractExceptionConverter
{
    /** How PDO writes PQstatus() of a lost session, in every language. */
    private const string BAD_CONNECTION = 'Bad connection.';

    /** @param ?\PDO $session whose state tells a lost session when the message is translated; null while it connects */
    public function __construct(
        private readonly ?\PDO $session = null,
    ) {}

    /** What libpq says of a session that ended without a word of the server: closed, in plain text or over TLS, or cut by the network. */
    private const string LOST_SESSION = '/server closed the connection unexpectedly|SSL connection has been closed unexpectedly|SSL (?:SYSCALL )?error:'
        . '|could not (?:receive data from|send data to) server|lost synchronization with server|no connection to the server|connection not open/';

    /**
     * Two states of class 08 need a rule of their own, which the class alone
     * would call a failed connection: 08006 is a lost one after the connect,
     * and 08P01 a missing parameter. The other SQLSTATEs PostgreSQL reports
     * (23505, 40P01, 28P01, 42P01) fall in the classes the base converter
     * maps, unless the error ended the session.
     */
    #[\Override]
    protected function convertFromVendorCode(\Throwable $exception, ?string $sql): ?DatabaseException
    {
        return match ($exception instanceof \PDOException ? $exception->getCode() : null) {
            '08006' => ConnectionLostException::toServer($exception),
            '08P01' => str_contains($exception->getMessage(), 'bind message supplies') ? ParameterMismatchException::withPlaceholders($exception) : null,
            default => self::endedTheSession($exception) || $this->sessionIsBad() ? ConnectionLostException::toServer($exception) : null,
        };
    }

    #[\Override]
    protected function convertFromConnectMessage(\Throwable $exception): ?DatabaseException
    {
        $message = $exception->getMessage();

        return match (true) {
            str_contains($message, 'password authentication failed') => CredentialsRejectedException::byServer($exception),
            preg_match('/database ".*" does not exist/', $message) === 1 => DatabaseNotFoundException::onServer($exception),
            str_contains($message, 'too many clients') => TooManyConnectionsException::onServer($exception),
            default => null,
        };
    }

    /** libpq writes its messages in the language of the system, and a call in a silent mode has none. */
    private function sessionIsBad(): bool
    {
        try {
            return $this->session?->getAttribute(\PDO::ATTR_CONNECTION_STATUS) === self::BAD_CONNECTION;
        } catch (\PDOException) {
            return false;
        }
    }

    /** The text of an ERROR may repeat a value, so it is not searched. */
    private static function endedTheSession(\Throwable $exception): bool
    {
        $text = $exception instanceof \PDOException && isset($exception->errorInfo[2]) && is_string($exception->errorInfo[2]) ? $exception->errorInfo[2] : '';

        return str_starts_with($text, 'FATAL:') || $exception->getCode() === 'HY000' && preg_match(self::LOST_SESSION, $text) === 1;
    }
}
