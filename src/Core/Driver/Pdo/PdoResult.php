<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\Pdo;

use KaririCode\Database\Contract\ExceptionConverter;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\ColumnarResult;
use KaririCode\Database\Core\Type\ScalarValue;

/**
 * The rows of one executed PDO statement, read eagerly (fetchAll*) or one
 * at a time through generators (iterate*), so a large result streams in
 * constant memory. A driver error raised while fetching (SQLite evaluates
 * rows lazily, so a malformed JSON value in row 2 fails on the second
 * fetch) is converted like a statement error.
 *
 * Preconditions: a result is read once; the generators and the fetch
 * methods share one cursor. Key-value and indexed reads need a first
 * column that can be an array key (ScalarValue::asKey()).
 *
 * Thread-safety: not safe to share; it holds the statement's cursor.
 *
 * Side effects: fetching advances the cursor and may pull rows from the
 * server; free() closes the cursor so the connection can run the next
 * statement (needed on MySQL with unbuffered queries).
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
 * use KaririCode\Database\Core\Driver\Pdo\PdoResult;
 *
 * $statement = (new PDO('sqlite::memory:'))->query("SELECT 1, 'Ana' UNION ALL SELECT 2, 'Bruno'");
 * assert($statement !== false);
 * $result = new PdoResult($statement, new SqliteExceptionConverter());
 *
 * $names = [];
 * foreach ($result->iterateKeyValue() as $id => $name) {
 *     $names[$id] = $name;
 * }
 *
 * assert($names === [1 => 'Ana', 2 => 'Bruno']);
 * ```
 *
 * References: ADR-001; ADR-004; SPEC-001 §2.1 (Result, lazy iteration).
 *
 * @see https://www.php.net/manual/en/pdostatement.fetch.php
 *
 * @api
 */
final class PdoResult implements ColumnarResult
{
    public function __construct(
        private readonly \PDOStatement $stmt,
        private readonly ExceptionConverter $converter,
    ) {}

    // ── Eager Fetch ──────────────────────────────────────────────────────

    #[\Override]
    public function fetchAssociative(): array|false
    {
        return $this->nextAssociative() ?? false;
    }

    #[\Override]
    public function fetchNumeric(): array|false
    {
        return $this->nextNumeric() ?? false;
    }

    #[\Override]
    public function fetchOne(): mixed
    {
        return $this->guarded(fn(): mixed => $this->stmt->fetchColumn());
    }

    #[\Override]
    public function fetchAllAssociative(): array
    {
        // PDO's stubs type fetchAll() and fetch() without the shape that the fetch
        // mode fixes, which the analysers do not model (tool limitation, E-077).
        /** @var list<array<string, mixed>> $rows PDO::FETCH_ASSOC */
        $rows = $this->guarded(fn(): array => $this->stmt->fetchAll(\PDO::FETCH_ASSOC));

        return $rows;
    }

    /** @return list<list<mixed>> */
    #[\Override]
    public function fetchAllNumeric(): array
    {
        // PDO's stubs type fetchAll() and fetch() without the shape that the fetch
        // mode fixes, which the analysers do not model (tool limitation, E-077).
        /** @var list<list<mixed>> $rows PDO::FETCH_NUM */
        $rows = $this->guarded(fn(): array => $this->stmt->fetchAll(\PDO::FETCH_NUM));

        return $rows;
    }

    #[\Override]
    public function fetchFirstColumn(): array
    {
        // PDO's stubs type fetchAll() and fetch() without the shape that the fetch
        // mode fixes, which the analysers do not model (tool limitation, E-077).
        /** @var list<mixed> $values PDO::FETCH_COLUMN */
        $values = $this->guarded(fn(): array => $this->stmt->fetchAll(\PDO::FETCH_COLUMN));

        return $values;
    }

    // ── Indexed/KeyValue Fetch ───────────────────────────────────────────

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
        $rows = $this->fetchAllAssociative();

        return array_combine(
            array_map(static fn(array $row): int|string => ScalarValue::asKey(reset($row)), $rows),
            array_map(static fn(array $row): array => array_slice($row, offset: 1, preserve_keys: true), $rows),
        );
    }

    /**
     * FETCH_NAMED gives a list of values for a name that two columns have. Only
     * then is the driver asked for the name of each column, which costs
     * pdo_pgsql a query for each.
     */
    #[\Override]
    public function fetchColumnar(): array
    {
        // PDO's stubs type fetch() without the shape that the fetch mode fixes (tool limitation, E-077).
        /** @var array<array-key, mixed>|false $first PDO::FETCH_NAMED */
        $first = $this->guarded(fn(): mixed => $this->stmt->fetch(\PDO::FETCH_NAMED));

        if ($first === false) {
            return ['columns' => $this->columnNames(), 'rows' => []];
        }

        if (count($first) === $this->columnCount()) {
            return ['columns' => array_map(strval(...), array_keys($first)), 'rows' => [array_values($first), ...$this->fetchAllNumeric()]];
        }

        $columns = $this->columnNames();

        return ['columns' => $columns, 'rows' => [self::inOrder($first, $columns), ...$this->fetchAllNumeric()]];
    }

    /**
     * @param array<array-key, mixed> $named a row of FETCH_NAMED, whose list for one name is in the order of its columns
     * @param list<string> $columns
     *
     * @return list<mixed>
     */
    private static function inOrder(array $named, array $columns): array
    {
        $taken = [];

        return array_map(static function (string $name) use ($named, &$taken): mixed {
            $place = $taken[$name] = ($taken[$name] ?? -1) + 1;

            return is_array($named[$name] ?? null) ? $named[$name][$place] ?? null : $named[$name] ?? null;
        }, $columns);
    }

    /** @return list<string> in the order of the query; pdo_sqlite does not know them without a row, and '' stands for each */
    private function columnNames(): array
    {
        $names = [];
        for ($index = 0; $index < $this->columnCount(); ++$index) {
            $column = $this->stmt->getColumnMeta($index);
            $names[] = $column === false ? '' : ScalarValue::asString($column['name'], 'name');
        }

        return $names;
    }

    // ── Lazy Iteration (one row at a time) ───────────────────────────────

    #[\Override]
    public function iterateAssociative(): \Generator
    {
        while (($row = $this->nextAssociative()) !== null) {
            yield $row;
        }
    }

    #[\Override]
    public function iterateNumeric(): \Generator
    {
        while (($row = $this->nextNumeric()) !== null) {
            yield $row;
        }
    }

    #[\Override]
    public function iterateColumn(int $index = 0): \Generator
    {
        while (($row = $this->nextNumeric()) !== null) {
            yield $row[$index] ?? null;
        }
    }

    #[\Override]
    public function iterateKeyValue(): \Generator
    {
        while (($row = $this->nextNumeric()) !== null) {
            yield ScalarValue::asKey($row[0] ?? null) => $row[1] ?? null;
        }
    }

    #[\Override]
    public function iterateAssociativeIndexed(): \Generator
    {
        while (($row = $this->nextAssociative()) !== null) {
            yield ScalarValue::asKey(reset($row)) => array_slice($row, offset: 1, preserve_keys: true);
        }
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->stmt->rowCount();
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->stmt->columnCount();
    }

    #[\Override]
    public function free(): void
    {
        $this->stmt->closeCursor();
    }

    // ── Typed reading ────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function nextAssociative(): ?array
    {
        // PDO's stubs type fetchAll() and fetch() without the shape that the fetch
        // mode fixes, which the analysers do not model (tool limitation, E-077).
        /** @var array<string, mixed>|false $row PDO::FETCH_ASSOC */
        $row = $this->guarded(fn(): mixed => $this->stmt->fetch(\PDO::FETCH_ASSOC));

        return $row === false ? null : $row;
    }

    /** @return list<mixed>|null */
    private function nextNumeric(): ?array
    {
        // PDO's stubs type fetchAll() and fetch() without the shape that the fetch
        // mode fixes, which the analysers do not model (tool limitation, E-077).
        /** @var list<mixed>|false $row PDO::FETCH_NUM */
        $row = $this->guarded(fn(): mixed => $this->stmt->fetch(\PDO::FETCH_NUM));

        return $row === false ? null : $row;
    }

    /**
     * @template T
     * @param \Closure(): T $fetch
     * @return T
     */
    private function guarded(\Closure $fetch): mixed
    {
        try {
            $fetched = $fetch();
        } catch (\PDOException $e) {
            throw $this->converter->convert($e, $this->stmt->queryString);
        }

        // pdo_sqlite's fetchAll() returns the rows read up to an error without throwing:
        // the error is only in errorInfo(), and the partial result would pass as complete.
        $info = $this->stmt->errorInfo();
        $state = $info[0] ?? null;
        if (is_string($state) && $state !== '00000') {
            SilentFailure::report(info: $info, converter: $this->converter, sql: $this->stmt->queryString);
        }

        return $fetched;
    }
}
