<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\NotFound;

/**
 * A schema object the caller asked for does not exist: a table or a
 * column.
 *
 * Preconditions: none; instances come only from the named factories (the
 * constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Family: Contract\Exception\Configuration. The application's code or its
 * migrations name the table and the column, so only a change of that setup
 * fixes the failure (Specification 4.8.1 §8.4, E-076); the class keeps
 * Contract\Exception\NotFound, its family in 5.0, until 6.0.0, and
 * `Category::of()` of kariricode/exception reads Configuration first
 * (ADR-017). Messages carry the [DB_nnnn] code and never echo the requested
 * name (E-047).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Schema\SqliteSchemaInspector;
 * use KaririCode\Database\Exception\SchemaException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * $inspector = new SqliteSchemaInspector($connection);
 * try {
 *     // the inspectors answer false or []: the caller decides that it is an error
 *     $inspector->tableExists('orders') || throw SchemaException::tableNotFound();
 * } catch (SchemaException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6100);
 * ```
 *
 * References: Spec V4.3.3 §8.4; ADR-008; SPEC-001 §12 (codes 6100, 6101).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 4.3.0
 *
 * @api
 */
final class SchemaException extends \RuntimeException implements DatabaseException, Configuration, NotFound
{
    private function __construct(string $message, int $code, ?\Throwable $previous = null)
    {
        parent::__construct(message: $message, code: $code, previous: $previous);
    }

    public static function tableNotFound(): self
    {
        return new self(message: '[DB_6100] The requested table does not exist.', code: 6100, previous: null);
    }

    public static function columnNotFound(): self
    {
        return new self(message: '[DB_6101] The requested column does not exist.', code: 6101, previous: null);
    }
}
