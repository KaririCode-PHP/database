<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Driver\Pdo;

use KaririCode\Database\Contract\ExceptionConverter;
use KaririCode\Database\Contract\Result;
use KaririCode\Database\Contract\Statement;
use KaririCode\Database\Core\Type\ScalarValue;
use KaririCode\Database\Enum\ParameterType;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\ParameterMismatchException;

/**
 * One prepared statement over PDOStatement: binds values with the PDO
 * type that matches each ParameterType and executes, converting driver
 * errors (a constraint violation surfaces here) into package exceptions.
 * A float bound as text keeps all its digits, whatever the settings of PHP.
 *
 * Preconditions: positional parameters are 1-based, as in PDO; a type
 * outside ParameterType binds as a string.
 *
 * Thread-safety: not safe to share; it belongs to its connection.
 *
 * Side effects: execute() runs the statement on the server.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
 * use KaririCode\Database\Core\Driver\Pdo\PdoStatement;
 * use KaririCode\Database\Enum\ParameterType;
 *
 * $pdo = new PDO('sqlite::memory:');
 * $statement = new PdoStatement($pdo->prepare('SELECT ? * 990'), new SqliteExceptionConverter());
 *
 * $statement->bindValue(1, 3, ParameterType::INTEGER->value);
 *
 * assert($statement->execute()->fetchOne() === 2970);
 * ```
 *
 * References: ADR-001; ADR-004; SPEC-001 §3.
 *
 * @see https://www.php.net/manual/en/pdostatement.bindvalue.php
 *
 * @api
 */
final class PdoStatement implements Statement
{
    /** Any other type binds as a string. */
    private const array PDO_TYPES = [
        ParameterType::NULL->value => \PDO::PARAM_NULL,
        ParameterType::INTEGER->value => \PDO::PARAM_INT,
        ParameterType::BINARY->value => \PDO::PARAM_LOB,
        ParameterType::BOOLEAN->value => \PDO::PARAM_BOOL,
    ];

    public function __construct(
        private readonly \PDOStatement $stmt,
        private readonly ExceptionConverter $converter,
    ) {}

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = 2): void
    {
        $pdoType = self::PDO_TYPES[$type] ?? \PDO::PARAM_STR;

        try {
            $bound = $this->stmt->bindValue(param: $param, value: is_float($value) ? self::boundFloat($value, $pdoType) : $value, type: $pdoType);
        } catch (\PDOException $e) {
            throw $this->converter->convert($e, $this->stmt->queryString);
        }

        if (!$bound) {
            throw ParameterMismatchException::withPlaceholders();
        }
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[\Override]
    public function execute(?array $params = null): Result
    {
        try {
            $executed = $this->stmt->execute($params === null ? null : array_map(
                static fn(mixed $value): mixed => is_float($value) ? self::boundFloat($value, \PDO::PARAM_STR) : $value,
                $params,
            ));
        } catch (\PDOException $e) {
            throw $this->converter->convert($e, $this->stmt->queryString);
        }

        if (!$executed) {
            SilentFailure::report(info: $this->stmt->errorInfo(), failure: ExecutionFailedException::inDriver(), converter: $this->converter);
        }

        return new PdoResult($this->stmt, $this->converter);
    }

    /** PDO would cast a float that goes as text, and a cast keeps 14 digits by default. */
    private static function boundFloat(float $value, int $pdoType): float|string
    {
        return $pdoType === \PDO::PARAM_STR || $pdoType === \PDO::PARAM_LOB ? ScalarValue::floatText($value) : $value;
    }
}
