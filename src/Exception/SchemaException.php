<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A schema object that a tool needs does not exist: a table or a column.
 * The application's code or its migrations name it, so only a change of
 * that setup fixes the failure (Specification 4.8.1 §8.4, E-076).
 *
 * Implemented by the final failures TableNotFoundException (6100) and
 * ColumnNotFoundException (6101). Until 5.2 it was one class with all of
 * these codes (ADR-017); a catch of this name keeps working.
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
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\Exception\SchemaException;
 * use KaririCode\Database\Exception\TableNotFoundException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $inspector = new SqliteSchemaInspector($connection);
 * try {
 *     // the inspectors answer false or []: the caller decides that it is an error
 *     $inspector->tableExists('orders') || throw TableNotFoundException::inSchema();
 * } catch (SchemaException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6100);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-008; ADR-017; SPEC-001 §12.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
interface SchemaException extends DatabaseException, Configuration {}
