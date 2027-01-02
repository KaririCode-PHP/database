<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * A reading asks a row for a column that the query does not give.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6041. It implements QueryException, so a catch of
 * that name takes it.
 *
 * Preconditions: none; instances come only from the named constructor (the
 * constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Exception\MissingColumnException;
 * use KaririCode\Database\ValueObject\ResultRow;
 *
 * $row = new ResultRow(['name' => 'id']);
 * try {
 *     $row->int('pk');
 * } catch (MissingColumnException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($row->string('name') === 'id');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-008; SPEC-001 §12 (code 6041).
 *
 * @see https://www.php.net/manual/en/pdostatement.fetch.php
 * @since 6.0.0
 *
 * @api
 */
final class MissingColumnException extends \RuntimeException implements QueryException, Configuration
{
    use CarriesSqlState;

    private function __construct()
    {
        parent::__construct(message: '[DB_6041] The result row lacks an expected column.', code: 6041);
        $this->sqlState = null;
    }

    public static function inRow(): self
    {
        return new self();
    }
}
