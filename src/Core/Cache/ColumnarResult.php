<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Cache;

use KaririCode\Database\Contract\Result;

/**
 * A result that gives all of its rows with the names of the columns beside
 * them, for a store: an associative row keeps only the last of two columns
 * with one name.
 *
 * Preconditions: no row was read before.
 * Thread-safety: one cursor, for one caller.
 * Side effects: reads the result to its end.
 *
 * Example:
 *
 *     $result->fetchColumnar();   // ['columns' => ['id', 'id'], 'rows' => [[1, 7], [2, 8]]]
 *
 * References: ADR-010; SPEC-001 §2.2.
 *
 * @see https://www.php.net/manual/en/pdostatement.fetch.php
 *
 * @internal
 *
 * @since 6.0.0
 */
interface ColumnarResult extends Result
{
    /** @return array{columns: list<string>, rows: list<list<mixed>>} */
    public function fetchColumnar(): array;
}
