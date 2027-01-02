<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The selected platform (vendor and version) lacks a feature the call
 * needs: savepoints, schemas, advisory locks, an isolation level.
 *
 * Implemented by the final failures UnsupportedFeatureException (6080),
 * SavepointsNotSupportedException (6081), SchemasNotSupportedException
 * (6082) and AdvisoryLocksNotSupportedException (6083). Until 5.2 it was
 * one class with all of these codes (ADR-017); a catch of this name keeps
 * working.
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
 * use KaririCode\Database\Enum\TransactionIsolationLevel;
 * use KaririCode\Database\Exception\PlatformException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->setTransactionIsolation(TransactionIsolationLevel::RepeatableRead);
 * } catch (PlatformException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6080);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-003; ADR-017; SPEC-001 §12.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
interface PlatformException extends DatabaseException, Configuration {}
