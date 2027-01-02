<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Exception\UnwritableValueException;

/**
 * Stores UUIDs as text: the native UUID type on PostgreSQL, CHAR(36)
 * elsewhere.
 *
 * Preconditions: the value is the canonical 36-character form; the type
 * does not validate it, PostgreSQL does.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     (new UuidType())->getSqlDeclaration([], $mysqlPlatform);   // CHAR(36)
 *
 * References: ADR-007; SPEC-001 §2.4.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9562
 *
 * @internal
 */
final readonly class UuidType implements TypeConverter
{
    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        return $value === null ? null : ScalarValue::string($value) ?? throw UnwritableValueException::forType(get_debug_type($value), 'uuid');
    }

    #[\Override]
    public function convertToPhpValue(mixed $value, Platform $platform): ?string
    {
        return $value === null ? null : ScalarValue::asString($value, 'uuid');
    }

    /**
     * @param array<string, mixed> $column
     */
    #[\Override]
    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        if ($platform->version->isPostgreSql()) {
            return 'UUID';
        }

        return 'CHAR(36)';
    }
}
