<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * A value could not be converted between its PHP and database types: a
 * fractional float read as an integer, text that is no number, an object a
 * type does not accept.
 *
 * Implemented by the final failures UnreadableValueException (6120) and
 * UnwritableValueException (6122). Until 5.2 it was one class with the
 * code 6120 (ADR-017); a catch of this name keeps working.
 *
 * Each direction has the family of who can fix it: Runtime for a value
 * that was read (6120), and Configuration for one that the calling code
 * wants to write (6122).
 *
 * Preconditions: none.
 *
 * Thread-safety: not applicable (interface).
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Platform\SqlitePlatform;
 * use KaririCode\Database\Core\Type\IntegerType;
 * use KaririCode\Database\Exception\TypeConversionException;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $sqlite = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 * try {
 *     (new IntegerType())->convertToPhpValue('twelve', $sqlite);
 * } catch (TypeConversionException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->phpType === 'string' && $refused->dbType === 'integer');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-007; ADR-017; SPEC-001 §12.
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 * @since 4.3.0
 *
 * @api
 */
interface TypeConversionException extends DatabaseException
{
    /** The PHP type of the value, as get_debug_type() names it. */
    public string $phpType { get; }

    /** The name of the converter's database type. */
    public string $dbType { get; }
}
