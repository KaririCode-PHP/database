<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A statement failed: a syntax or access error, a constraint violation, a
 * deadlock, a lock timeout, values that do not match the placeholders, a
 * builder in an invalid state or a missing column. The SQLSTATE of the
 * driver error is exposed as $sqlState.
 *
 * Implemented by the final failures InvalidStatementException (6030),
 * ConstraintViolationException (6031), UniqueViolationException (6032),
 * ForeignKeyViolationException (6033), NotNullViolationException (6034),
 * DeadlockException (6035), LockTimeoutException (6036),
 * ParameterMismatchException (6037), PreparationFailedException (6038),
 * ExecutionFailedException (6039), InvalidBuilderStateException (6040),
 * MissingColumnException (6041) and IntrospectionFailedException (6102).
 * Until 5.2 it was one class with all of these codes (ADR-017); a catch of
 * this name keeps working.
 *
 * Each failure has the family of who can fix it: Configuration for 6030,
 * 6037, 6040, 6041 and 6102, which only a change of the code, of the
 * schema or of the configuration ends, and Runtime for the others.
 *
 * Preconditions: none.
 *
 * Thread-safety: not applicable (interface).
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Exception\QueryException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $connection->executeStatement('CREATE TABLE users (email TEXT UNIQUE)');
 * $connection->insert('users', ['email' => 'ana@example.com']);
 * try {
 *     $connection->insert('users', ['email' => 'ana@example.com']);
 * } catch (QueryException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6032 && $refused->sqlState === '23000');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-004; ADR-017; SPEC-001 §12.
 *
 * @see https://www.postgresql.org/docs/current/errcodes-appendix.html
 * @since 4.3.0
 *
 * @api
 */
interface QueryException extends DatabaseException
{
    /** SQLSTATE of the driver error, when the previous exception carries one. */
    public ?string $sqlState { get; }
}
