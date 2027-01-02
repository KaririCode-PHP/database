<?php

declare(strict_types=1);

namespace KaririCode\Database\Contract;

/**
 * Converts one logical type between PHP and the database for a platform
 * and writes its column declaration, so a datetime, a JSON document or a
 * UUID is stored and read back the same way on every vendor.
 *
 * Preconditions: convertToDatabaseValue() takes the PHP type the converter
 * names, or null; a value that it cannot write is
 * UnwritableValueException, and one that convertToPhpValue() cannot read
 * UnreadableValueException.
 *
 * Thread-safety: implementations are stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Core\Type\TypeRegistry;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $json = (new TypeRegistry())->get('json');
 *
 * $stored = $json->convertToDatabaseValue(['order' => 42], $connection->platform);
 *
 * assert($stored === '{"order":42}');
 * assert($json->convertToPhpValue($stored, $connection->platform) === ['order' => 42]);
 * ```
 *
 * References: ADR-007 (type registry); SPEC-001 §2.1.
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 *
 * @api
 */
interface TypeConverter
{
    public function convertToDatabaseValue(mixed $value, Platform $platform): mixed;

    public function convertToPhpValue(mixed $value, Platform $platform): mixed;

    /**
     * @param array<string, mixed> $column
     */
    public function getSqlDeclaration(array $column, Platform $platform): string;
}
