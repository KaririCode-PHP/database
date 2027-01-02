<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\Exception\UnwritableValueException;

/**
 * Stores a JSON document: JSONB on PostgreSQL, JSON on MySQL, text on
 * SQLite. Values are encoded with JSON_THROW_ON_ERROR and unescaped
 * Unicode, and decoded into arrays. A float has the digits that give the
 * same float back, whatever serialize_precision is set to.
 *
 * Preconditions: the value can be JSON-encoded; objects come back as
 * associative arrays, and neither the JSONB of PostgreSQL nor the JSON of
 * MySQL keeps key order or whitespace. A host that fixes
 * serialize_precision, or that disables ini_set(), keeps the digits of its
 * setting.
 *
 * Thread-safety: stateless.
 *
 * Side effects: a serialize_precision other than -1 is -1 while a value is
 * encoded. An invalid document is UnreadableValueException, and a value
 * that JSON cannot hold UnwritableValueException.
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
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;

    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return self::encode($value);
        } catch (\JsonException) {
            throw UnwritableValueException::forType(get_debug_type($value), 'json');
        }
    }

    private static function encode(mixed $value): string
    {
        $precision = ini_get('serialize_precision');

        if ($precision === '-1' || !function_exists('ini_set')) {
            return json_encode($value, self::FLAGS);
        }

        ini_set('serialize_precision', '-1');

        try {
            return json_encode($value, self::FLAGS);
        } finally {
            ini_set('serialize_precision', $precision);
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
            throw UnreadableValueException::forType(get_debug_type($value), 'json');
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
