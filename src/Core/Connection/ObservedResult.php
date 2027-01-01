<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Connection;

use KaririCode\Database\Contract\Result;
use KaririCode\Database\Core\Cache\CachedResult;
use KaririCode\Database\Core\Cache\ColumnarResult;

/**
 * The result of a statement that ran in a transaction. A server may send its
 * failure with the rows, after it has answered the statement: on an unbuffered
 * MySQL session a deadlock appears, and ends the transaction, while the caller
 * reads. This tells the connection before the caller gets the exception.
 *
 * Preconditions: the connection wraps the results of a transaction; outside
 * one a failure among the rows undoes nothing, and the result stays as the
 * driver gave it.
 *
 * Thread-safety: as safe as the result inside.
 *
 * Side effects: those of the result inside, and the call to the connection
 * when a read fails.
 *
 * Example:
 *
 *     $result = new ObservedResult($rows, $this->noteStatement(...));
 *     $result->fetchOne();   // throws the deadlock (6035), and the level is 0
 *
 * References: ADR-005 (nested transactions); SPEC-001 §4.5.
 *
 * @see https://www.php.net/manual/en/mysqlinfo.concepts.buffering.php
 * @since 5.2.0
 *
 * @internal
 */
final readonly class ObservedResult implements ColumnarResult
{
    /** @param \Closure(\Throwable): void $onFailure */
    public function __construct(
        private Result $rows,
        private \Closure $onFailure,
    ) {}

    #[\Override]
    public function fetchAssociative(): array|false
    {
        return $this->observed($this->rows->fetchAssociative(...));
    }

    #[\Override]
    public function fetchNumeric(): array|false
    {
        return $this->observed($this->rows->fetchNumeric(...));
    }

    #[\Override]
    public function fetchOne(): mixed
    {
        return $this->observed($this->rows->fetchOne(...));
    }

    #[\Override]
    public function fetchAllAssociative(): array
    {
        return $this->observed($this->rows->fetchAllAssociative(...));
    }

    #[\Override]
    public function fetchAllNumeric(): array
    {
        return $this->observed($this->rows->fetchAllNumeric(...));
    }

    #[\Override]
    public function fetchFirstColumn(): array
    {
        return $this->observed($this->rows->fetchFirstColumn(...));
    }

    #[\Override]
    public function fetchAllKeyValue(): array
    {
        return $this->observed($this->rows->fetchAllKeyValue(...));
    }

    #[\Override]
    public function fetchAllAssociativeIndexed(): array
    {
        return $this->observed($this->rows->fetchAllAssociativeIndexed(...));
    }

    #[\Override]
    public function fetchColumnar(): array
    {
        return $this->observed(fn(): array => CachedResult::whole($this->rows));
    }

    #[\Override]
    public function iterateAssociative(): \Generator
    {
        return $this->observedOneByOne($this->rows->iterateAssociative());
    }

    #[\Override]
    public function iterateNumeric(): \Generator
    {
        return $this->observedOneByOne($this->rows->iterateNumeric());
    }

    #[\Override]
    public function iterateColumn(int $index = 0): \Generator
    {
        return $this->observedOneByOne($this->rows->iterateColumn($index));
    }

    #[\Override]
    public function iterateKeyValue(): \Generator
    {
        return $this->observedOneByOne($this->rows->iterateKeyValue());
    }

    #[\Override]
    public function iterateAssociativeIndexed(): \Generator
    {
        return $this->observedOneByOne($this->rows->iterateAssociativeIndexed());
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->rows->rowCount();
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->rows->columnCount();
    }

    #[\Override]
    public function free(): void
    {
        $this->rows->free();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function observed(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            ($this->onFailure)($e);

            throw $e;
        }
    }

    /**
     * @template TKey
     * @template TRow
     *
     * @param \Generator<TKey, TRow> $rows
     *
     * @return \Generator<TKey, TRow>
     */
    private function observedOneByOne(\Generator $rows): \Generator
    {
        try {
            yield from $rows;
        } catch (\Throwable $e) {
            ($this->onFailure)($e);

            throw $e;
        }
    }
}
