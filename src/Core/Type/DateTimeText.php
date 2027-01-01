<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Exception\TypeConversionException;

/**
 * Reads the dates and times that PostgreSQL, MySQL, MariaDB and SQLite
 * write: ISO 8601 with a space or a "T", fractions of a second, an offset
 * down to its seconds, years above 9999 and "BC", and the "-0043" of PHP. Any
 * other spelling is refused, and so is a moment that does not exist: PHP's own
 * parser takes 01/02/2026 for the second of January, moves a date to the
 * weekday beside it and turns 2026-02-31 into 3 March.
 *
 * Preconditions: DateStyle of PostgreSQL is ISO, its default. "infinity" has
 * no PHP value. A column with a format of its own needs a type of its own.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     DateTimeText::moment('2026-11-27 10:11:12.5+02', 'datetimetz')->format('c');   // '2026-11-27T10:11:12+02:00'
 *
 * References: ADR-007 (type registry); SPEC-001 §2.4.
 *
 * @see https://www.postgresql.org/docs/current/datatype-datetime.html#DATATYPE-DATETIME-OUTPUT
 * @since 5.2.0
 *
 * @internal
 */
final class DateTimeText
{
    private const string TIME = '(?<time>\d\d:\d\d(?::\d\d)?)(?:\.(?<fraction>\d+))? ?(?<offset>Z|[+-](?:0\d|1[0-5])(?::?[0-5]\d(?::?[0-5]\d)?)?)?';

    private const string DATE = '(?<year>-?\d{4,6})-(?<day>\d\d-\d\d)';

    private function __construct() {}

    /** @param ?\DateTimeZone $zone of a text without an offset; the default zone of PHP without it */
    public static function moment(mixed $value, string $dbType, ?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        $text = ScalarValue::asString($value, $dbType);

        return self::asServersWriteIt(text: $text, pattern: self::DATE . '(?:[ T]' . self::TIME . ')?(?<era> BC)?', zone: $zone)
            ?? throw TypeConversionException::conversionFailed(phpType: 'string', dbType: $dbType);
    }

    /** A time of day on 1970-01-01. 24:00:00, which PostgreSQL has, is the midnight after it. */
    public static function time(mixed $value, string $dbType): \DateTimeImmutable
    {
        $text = ScalarValue::asString($value, $dbType);

        if (preg_match('/\A24:00:00(?!\.)/', $text) === 1) {
            return self::time('00' . substr($text, 2), $dbType)->modify('+1 day');
        }

        return self::asServersWriteIt(text: $text, pattern: self::TIME)
            ?? throw TypeConversionException::conversionFailed(phpType: 'string', dbType: $dbType);
    }

    private static function asServersWriteIt(string $text, string $pattern, ?\DateTimeZone $zone = null): ?\DateTimeImmutable
    {
        if (preg_match("/\\A{$pattern}\\z/", $text, $part, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $moment = \DateTimeImmutable::createFromFormat(
            format: '!X-m-d H:i:s.u' . (isset($part['offset']) ? 'P' : ''),
            datetime: self::canonical($part) . ($part['offset'] ?? ''),
            timezone: $zone,
        );

        // A day or an hour that does not exist is only a warning to PHP, which moves on to another one.
        return $moment === false || \DateTimeImmutable::getLastErrors() !== false ? null : $moment;
    }

    /** @param array<array-key, ?string> $part what the pattern found */
    private static function canonical(array $part): string
    {
        $year = (int) ($part['year'] ?? 1970);

        return sprintf(
            '%+05d-%s %s.%s',
            isset($part['era']) ? 1 - $year : $year, // 1 BC is the year 0
            $part['day'] ?? '01-01',
            str_pad($part['time'] ?? '00:00', 8, ':00'),
            substr($part['fraction'] ?? '0', 0, 6),
        );
    }
}
