<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A transaction or advisory-lock operation could not complete: no active
 * transaction, or one that the server has ended (getPrevious() then holds
 * the failure that ended it), a commit that stored nothing, a lock held by
 * another session.
 *
 * Implemented by the final failures NoActiveTransactionException (6060),
 * CommitFailedException (6062) and AdvisoryLockNotAcquiredException
 * (6063). Until 5.2 it was one class with all of these codes (ADR-017); a
 * catch of this name keeps working.
 *
 * Each failure has the family of who can fix it: Configuration for 6060, a
 * misuse of the calling code, and Runtime for the others.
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
 * use KaririCode\Database\Exception\TransactionException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->commit();
 * } catch (TransactionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6060);   // no active transaction
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-005; ADR-017; SPEC-001 §12.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
interface TransactionException extends DatabaseException {}
