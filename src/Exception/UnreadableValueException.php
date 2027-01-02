<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

use KaririCode\Contract\Exception\Runtime;

/**
 * A value that came from the database, or from the result cache, is none
 * of the type that it is read as: a text that is no number, a date in
 * another spelling, a number beyond the range of PHP. The data and the
 * reading do not match.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Runtime, code 6120. It implements TypeConversionException, so a catch of
 * that name takes it.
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
 * use KaririCode\Database\Core\Type\IntegerType;
 * use KaririCode\Database\Exception\UnreadableValueException;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $sqlite = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 * try {
 *     (new IntegerType())->convertToPhpValue('twelve', $sqlite);
 * } catch (UnreadableValueException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->phpType === 'string' && $refused->dbType === 'integer');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-007; SPEC-001 §12 (code 6120).
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 * @since 6.0.0
 *
 * @api
 */
final class UnreadableValueException extends \RuntimeException implements TypeConversionException, Runtime
{
    private function __construct(
        /** The PHP type of the value, as get_debug_type() names it. */
        public readonly string $phpType,
        /** The name of the converter's database type. */
        public readonly string $dbType,
    ) {
        parent::__construct(message: "[DB_6120] Cannot read a value of type {$phpType} as the type {$dbType}.", code: 6120);
    }

    /** Names of types only, never the value (E-047). */
    public static function forType(string $phpType, string $dbType): self
    {
        return new self($phpType, $dbType);
    }
}
