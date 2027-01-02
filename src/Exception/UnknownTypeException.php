<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * TypeRegistry has no converter under the name that the application asked
 * for.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6121. It implements ConfigurationException, so a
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
 * use KaririCode\Database\Core\Type\TypeRegistry;
 * use KaririCode\Database\Exception\UnknownTypeException;
 *
 * $types = new TypeRegistry();
 * try {
 *     $types->get('money');
 * } catch (UnknownTypeException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert(!$types->has('money') && $types->has('decimal'));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-007; SPEC-001 §12 (code 6121).
 *
 * @see https://www.php.net/manual/en/language.types.type-juggling.php
 * @since 6.0.0
 *
 * @api
 */
final class UnknownTypeException extends \RuntimeException implements ConfigurationException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6121] No type converter is registered under the requested name.', code: 6121);
    }

    public static function underName(): self
    {
        return new self();
    }
}
