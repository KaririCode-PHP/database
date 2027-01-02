<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Exception\MissingColumnException;

/**
 * Typed read access to one fetched row (catalog queries, introspection),
 * so a missing column or an unexpected value type fails loudly instead of
 * flowing on as mixed.
 *
 * Preconditions: every column read is present in the row; a missing
 * column throws MissingColumnException. A NULL read through a non-nullable
 * accessor becomes '' / 0 / false.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Exception\MissingColumnException;
 * use KaririCode\Database\ValueObject\ResultRow;
 *
 * $row = new ResultRow(['name' => 'id', 'notnull' => '1', 'dflt_value' => null]);
 *
 * assert($row->string('name') === 'id');
 * assert($row->bool('notnull') && $row->nullableString('dflt_value') === null);
 * try {
 *     $row->int('pk');
 * } catch (MissingColumnException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->getCode() === 6041);
 * ```
 *
 * References: Spec V4.3.3 §9.1 (final readonly value object); ADR-008.
 *
 * @see https://www.php.net/manual/en/pdostatement.fetch.php
 * @since 4.3.0
 *
 * @api
 */
final readonly class ResultRow
{
    /** @param array<array-key, mixed> $values */
    public function __construct(private array $values) {}

    public function string(string $column): string
    {
        return ScalarValue::asString($this->value($column) ?? '', 'string');
    }

    public function nullableString(string $column): ?string
    {
        return $this->isNull($column) ? null : ScalarValue::asString($this->value($column), 'string');
    }

    public function int(string $column): int
    {
        return ScalarValue::asInt($this->value($column) ?? 0, 'integer');
    }

    public function nullableInt(string $column): ?int
    {
        return $this->isNull($column) ? null : ScalarValue::asInt($this->value($column), 'integer');
    }

    public function bool(string $column): bool
    {
        return ScalarValue::asBool($this->value($column) ?? false, 'boolean');
    }

    private function isNull(string $column): bool
    {
        return $this->value($column) === null;
    }

    /** A missing column is an error in the shape of the query, never an empty value. */
    private function value(string $column): mixed
    {
        if (!array_key_exists($column, $this->values)) {
            throw MissingColumnException::inRow();
        }

        return $this->values[$column];
    }
}
