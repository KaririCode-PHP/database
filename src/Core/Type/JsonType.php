<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Exception\TypeConversionException;

/**
 * Stores a JSON document: JSONB on PostgreSQL, JSON on MySQL, text on
 * SQLite. Values are encoded with JSON_THROW_ON_ERROR and unescaped
 * Unicode, and decoded into arrays.
 *
 * Preconditions: the value can be JSON-encoded; objects come back as
 * associative arrays, and PostgreSQL JSONB does not keep key order or
 * whitespace.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none; an invalid document, or a value that JSON cannot
 * hold, is TypeConversionException (6120).
 *
 * Example:
 *
 *     (new JsonType())->convertToDatabaseValue(['tags' => ['açaí']], $platform);   // '{"tags":["açaí"]}'
 *
 * References: ADR-007; SPEC-001 §2.4.
 *
 * @see https://www.rfc-editor.org/rfc/rfc8259
 *
 * @internal
 */
final readonly class JsonType implements TypeConverter
{
    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException) {
            throw TypeConversionException::conversionFailed(get_debug_type($value), 'json');
        }
    }

    #[\Override]
    public function convertToPhpValue(mixed $value, Platform $platform): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return json_decode(ScalarValue::asString($value, 'json'), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw TypeConversionException::conversionFailed(get_debug_type($value), 'json');
        }
    }

    /**
     * @param array<string, mixed> $column
     */
    #[\Override]
    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        $version = $platform->version;

        if ($version->isPostgreSql()) {
            return 'JSONB';
        }

        if ($version->isSqlite()) {
            return 'TEXT';
        }

        return 'JSON';
    }
}
