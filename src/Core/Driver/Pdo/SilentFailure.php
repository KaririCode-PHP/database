<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\Pdo;

use KaririCode\Database\Contract\ExceptionConverter;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;

/**
 * What PDO tells only in errorInfo(): with ERRMODE_SILENT or ERRMODE_WARNING
 * a call that fails returns false, and fetchAll() of pdo_sqlite gives the rows
 * before an error in every mode.
 *
 * Preconditions: the last call on the handle failed.
 * Thread-safety: stateless.
 * Side effects: none.
 *
 * Example:
 *
 *     SilentFailure::report(info: $pdo->errorInfo(), converter: $converter, failure: PreparationFailedException::inDriver());
 *
 * References: ADR-004; SPEC-001 §8.
 *
 * @see https://www.php.net/manual/en/pdo.errorinfo.php
 *
 * @internal
 */
final class SilentFailure
{
    private function __construct() {}

    /**
     * Throws what the converter makes of the error. Where the caller has a
     * failure of its own for the call, only a lost session (6011) takes its
     * place: one who may try again has to open another session first.
     *
     * @param array<array-key, mixed> $info what errorInfo() gives
     */
    public static function report(array $info, ExceptionConverter $converter, ?string $sql = null, ?DatabaseException $failure = null): never
    {
        $state = self::text($info[0] ?? null);
        $detail = self::text($info[2] ?? null);
        $silent = new \PDOException(sprintf('SQLSTATE[%s]: %s', $state, $detail));
        $silent->errorInfo = [$state, $info[1] ?? null, $detail];
        $converted = $converter->convert($silent, $sql);

        throw $failure === null || $converted instanceof ConnectionException ? $converted : $failure;
    }

    private static function text(mixed $part): string
    {
        return is_string($part) ? $part : '';
    }
}
