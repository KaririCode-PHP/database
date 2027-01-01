<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Cache;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Type\ScalarValue;

/**
 * A Result over rows already in memory: what executeCacheQuery() returns,
 * both after a cache hit and after the query that filled the cache.
 *
 * Preconditions: every row has the same columns, in one order. The names of
 * the columns are beside the rows, so two columns may have one name.
 *
 * Thread-safety: holds a read position; not safe to share.
 *
 * Side effects: every way to read goes on from the current row and moves
 * the position, as the result of a query does. rowCount() is the number of
 * rows held.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Cache\CachedResult;
 *
 * $result = new CachedResult([
 *     ['code' => 'BR', 'name' => 'Brazil'],
 *     ['code' => 'CL', 'name' => 'Chile'],
 * ]);
 *
 * assert($result->rowCount() === 2);
 * assert($result->fetchAllKeyValue() === ['BR' => 'Brazil', 'CL' => 'Chile']);
 * ```
 *
 * References: ADR-010; SPEC-001 §4.1.
 *
 * @see https://www.php-fig.org/psr/psr-16/
 *
 * @api
 */
final class CachedResult implements Result
{
    /** @var list<list<mixed>> */
    private array $rows;

    /** @var list<string> */
    private readonly array $columns;
    private int $position = 0;

    /**
     * @param array<int, array<array-key, mixed>> $rows associative, or lists when $columns names their values
     * @param list<string>|null $columns in the order of the values, where two may have one name; null takes the keys of
     *                                   the first row
     */
    public function __construct(array $rows, ?array $columns = null)
    {
        $this->rows = array_map(array_values(...), array_values($rows));
        $this->columns = $columns ?? array_map(strval(...), array_keys(array_values($rows)[0] ?? []));
    }

    /**
     * Every row of a result and the names of its columns: what
     * executeCacheQuery() stores.
     *
     * @internal
     *
     * @return array{columns: list<string>, rows: list<list<mixed>>}
     */
    public static function whole(Result $result): array
    {
        if ($result instanceof ColumnarResult) {
            return $result->fetchColumnar();
        }

        // The result of another driver: its rows have one value for each name.
        $rows = $result->fetchAllAssociative();

        return ['columns' => array_map(strval(...), array_keys($rows[0] ?? [])), 'rows' => array_values(array_map(array_values(...), $rows))];
    }

    /**
     * The result of an entry that whole() made.
     *
     * @internal
     *
     * @return ?self null for an entry of another shape, such as that of 5.x, or one that somebody changed: it counts as absent
     */
    public static function ofEntry(mixed $entry): ?self
    {
        $columns = is_array($entry) ? $entry['columns'] ?? null : null;
        $rows = is_array($entry) ? $entry['rows'] ?? null : null;

        if (!self::isList($columns) || !self::isList($rows)) {
            return null;
        }

        $isRow = static fn(mixed $row): bool => self::isList($row) && count($row) === count($columns);

        if (!array_all($columns, static fn(mixed $name): bool => is_string($name)) || !array_all($rows, $isRow)) {
            return null;
        }

        // The checks above make every row a list as long as the names; the analysers do not
        // narrow the elements of an array through array_all() (tool limitation, E-077).
        /** @var array{list<string>, list<list<mixed>>} $checked */
        $checked = [$columns, $rows];

        return new self($checked[1], $checked[0]);
    }

    /** @psalm-assert-if-true list<mixed> $value */
    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    #[\Override]
    public function fetchAssociative(): array|false
    {
        $row = $this->fetchNumeric();

        return $row === false ? false : $this->named($row);
    }

    /** @return list<mixed>|false */
    #[\Override]
    public function fetchNumeric(): array|false
    {
        return $this->rows[$this->position++] ?? false;
    }

    #[\Override]
    public function fetchOne(): mixed
    {
        $row = $this->fetchNumeric();

        return $row === false ? false : $row[0];
    }

    #[\Override]
    public function fetchAllAssociative(): array
    {
        return array_map($this->named(...), $this->fetchAllNumeric());
    }

    /** @return list<list<mixed>> */
    #[\Override]
    public function fetchAllNumeric(): array
    {
        $remaining = array_slice($this->rows, $this->position);
        $this->position = count($this->rows);

        return $remaining;
    }

    #[\Override]
    public function fetchFirstColumn(): array
    {
        return array_map(static fn(array $row): mixed => $row[0] ?? false, $this->fetchAllNumeric());
    }

    #[\Override]
    public function fetchAllKeyValue(): array
    {
        $rows = $this->fetchAllNumeric();

        return array_combine(
            array_map(static fn(array $row): int|string => ScalarValue::asKey($row[0] ?? null), $rows),
            array_map(static fn(array $row): mixed => $row[1] ?? null, $rows),
        );
    }

    #[\Override]
    public function fetchAllAssociativeIndexed(): array
    {
        $result = [];
        foreach ($this->fetchAllAssociative() as $row) {
            $result[ScalarValue::asKey(reset($row))] = array_slice($row, offset: 1, preserve_keys: true);
        }

        return $result;
    }

    #[\Override]
    public function iterateAssociative(): \Generator
    {
        while (($row = $this->fetchAssociative()) !== false) {
            yield $row;
        }
    }

    #[\Override]
    public function iterateNumeric(): \Generator
    {
        while (($row = $this->fetchNumeric()) !== false) {
            yield $row;
        }
    }

    #[\Override]
    public function iterateColumn(int $index = 0): \Generator
    {
        while (($row = $this->fetchNumeric()) !== false) {
            yield $row[$index] ?? null;
        }
    }

    #[\Override]
    public function iterateKeyValue(): \Generator
    {
        while (($row = $this->fetchNumeric()) !== false) {
            yield ScalarValue::asKey($row[0] ?? null) => $row[1] ?? null;
        }
    }

    #[\Override]
    public function iterateAssociativeIndexed(): \Generator
    {
        while (($row = $this->fetchAssociative()) !== false) {
            yield ScalarValue::asKey(reset($row)) => array_slice($row, offset: 1, preserve_keys: true);
        }
    }

    #[\Override]
    public function rowCount(): int
    {
        return count($this->rows);
    }

    #[\Override]
    public function columnCount(): int
    {
        return count($this->columns);
    }

    #[\Override]
    public function free(): void
    {
        $this->rows = [];
        $this->position = 0;
    }

    /**
     * Of two columns with one name the last value is left, as in an associative row of PDO.
     *
     * @param list<mixed> $row
     *
     * @return array<string, mixed>
     */
    private function named(array $row): array
    {
        return array_combine($this->columns, $row);
    }
}
