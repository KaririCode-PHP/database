<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Cache;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Type\ScalarValue;

/**
 * A Result over rows already in memory: what executeCacheQuery() returns,
 * both after a cache hit and after the query that filled the cache.
 *
 * Preconditions: the rows are associative; numeric shapes are their values
 * in column order, so two columns of a cached query need two names.
 *
 * Thread-safety: holds a read position; not safe to share.
 *
 * Side effects: every way to read goes on from the current row and moves
 * the position, as the result of a query does. rowCount() is the number of
 * rows held, and columnCount() is 0 without one.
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
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $position = 0;

    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    #[\Override]
    public function fetchAssociative(): array|false
    {
        if (!isset($this->rows[$this->position])) {
            return false;
        }

        return $this->rows[$this->position++];
    }

    #[\Override]
    public function fetchNumeric(): array|false
    {
        $row = $this->fetchAssociative();

        return $row === false ? false : array_values($row);
    }

    #[\Override]
    public function fetchOne(): mixed
    {
        $row = $this->fetchAssociative();

        if ($row === false) {
            return false;
        }

        return reset($row);
    }

    #[\Override]
    public function fetchAllAssociative(): array
    {
        $remaining = array_slice($this->rows, $this->position);
        $this->position = count($this->rows);

        return $remaining;
    }

    #[\Override]
    public function fetchAllNumeric(): array
    {
        return array_map('array_values', $this->fetchAllAssociative());
    }

    #[\Override]
    public function fetchFirstColumn(): array
    {
        return array_map(
            fn(array $row) => reset($row),
            $this->fetchAllAssociative(),
        );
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
            $result[ScalarValue::asKey(reset($row))] = array_slice($row, 1);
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
            yield ScalarValue::asKey(reset($row)) => array_slice($row, 1);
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
        if (empty($this->rows)) {
            return 0;
        }

        return count($this->rows[0]);
    }

    #[\Override]
    public function free(): void
    {
        $this->rows = [];
        $this->position = 0;
    }
}
