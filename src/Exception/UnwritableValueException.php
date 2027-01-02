<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Configuration;

/**
 * The calling code gives a type a value that it does not write: a text
 * where a date is due, an object that is no text, a fraction for a whole
 * number.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6122. It implements TypeConversionException, so a
 * catch of that name takes it.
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
 * use KaririCode\Database\Core\Platform\SqlitePlatform;
 * use KaririCode\Database\Core\Type\DateTimeType;
 * use KaririCode\Database\Exception\UnwritableValueException;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $sqlite = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 * try {
 *     (new DateTimeType())->convertToDatabaseValue('tomorrow', $sqlite);
 * } catch (UnwritableValueException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->phpType === 'string' && $refused->dbType === 'datetime');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-007; SPEC-001 §12 (code 6122).
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 * @since 6.0.0
 *
 * @api
 */
final class UnwritableValueException extends \RuntimeException implements TypeConversionException, Configuration
{
    private function __construct(
        /** The PHP type of the value, as get_debug_type() names it. */
        public readonly string $phpType,
        /** The name of the converter's database type. */
        public readonly string $dbType,
    ) {
        parent::__construct(message: "[DB_6122] Cannot write a value of type {$phpType} as the type {$dbType}.", code: 6122);
    }

    /** Names of types only, never the value (E-047). */
    public static function forType(string $phpType, string $dbType): self
    {
        return new self($phpType, $dbType);
    }
}
