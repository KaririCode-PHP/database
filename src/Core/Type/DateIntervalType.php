<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Type;

use KaririCode\Database\Contract\Platform;
use KaririCode\Database\Contract\TypeConverter;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\Exception\UnwritableValueException;

/**
 * Stores a \DateInterval as its ISO 8601 duration in a VARCHAR(255) on
 * every platform. A negative part has a "-" of its own, and an inverted
 * interval one in front. A native PostgreSQL INTERVAL is not used: the
 * server answers in its own output style ("1 year 2 mons 3 days
 * 04:05:06"), which \DateInterval cannot read.
 *
 * Preconditions: the PHP value is a \DateInterval or null; a stored value
 * is a duration that this type wrote or that \DateInterval reads, and
 * another text is refused (6120). Only the parts from years to seconds
 * are kept: no fraction of a second, no total in $days, and nothing of a
 * relative text such as "3 weekdays".
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $type = new DateIntervalType();
 *     $type->convertToDatabaseValue(new \DateInterval('P1DT2H'), $platform);   // 'P0Y0M1DT2H0M0S'
 *
 * References: ADR-007 (type registry); SPEC-001 §2.4.
 *
 * @see https://www.php.net/manual/en/dateinterval.construct.php
 *
 * @internal
 */
final readonly class DateIntervalType implements TypeConverter
{
    /** The six parts as convertToDatabaseValue() writes them. */
    private const string PARTS = '/^P(-?\d+)Y(-?\d+)M(-?\d+)DT(-?\d+)H(-?\d+)M(-?\d+)S$/D';

    #[\Override]
    public function convertToDatabaseValue(mixed $value, Platform $platform): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateInterval) {
            // invert: without the sign, a negative interval came back positive.
            return ($value->invert === 1 ? '-' : '') . 'P' . $value->y . 'Y' . $value->m . 'M' . $value->d . 'DT'
                . $value->h . 'H' . $value->i . 'M' . $value->s . 'S';
        }

        throw UnwritableValueException::forType(get_debug_type($value), 'dateinterval');
    }

    #[\Override]
    public function convertToPhpValue(mixed $value, Platform $platform): ?\DateInterval
    {
        if ($value === null || $value === '') {
            return null;
        }

        $duration = ScalarValue::asString($value, 'dateinterval');
        $isInverted = str_starts_with($duration, '-');
        $duration = $isInverted ? substr($duration, 1) : $duration;

        try {
            $interval = new \DateInterval($duration);
        } catch (\DateMalformedIntervalStringException) {
            // Without the exception of PHP, whose message repeats the text.
            $interval = self::ofParts($duration) ?? throw UnreadableValueException::forType(get_debug_type($value), 'dateinterval');
        }

        $interval->invert = $isInverted ? 1 : 0;

        return $interval;
    }

    /**
     * The constructor knows no negative part, and no number of more than 12
     * digits. This interval counts its hours on the clock, like one of
     * createFromDateString(), where a negative part comes from.
     */
    private static function ofParts(string $duration): ?\DateInterval
    {
        if (preg_match(self::PARTS, $duration, $parts) !== 1) {
            return null;
        }

        return \DateInterval::__set_state([
            'y' => ScalarValue::asInt($parts[1], 'dateinterval'),
            'm' => ScalarValue::asInt($parts[2], 'dateinterval'),
            'd' => ScalarValue::asInt($parts[3], 'dateinterval'),
            'h' => ScalarValue::asInt($parts[4], 'dateinterval'),
            'i' => ScalarValue::asInt($parts[5], 'dateinterval'),
            's' => ScalarValue::asInt($parts[6], 'dateinterval'),
            'days' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $column
     */
    #[\Override]
    public function getSqlDeclaration(array $column, Platform $platform): string
    {
        return 'VARCHAR(255)';
    }
}
