<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The DSN cannot be read as a URI. It can carry credentials, so no part of
 * it enters the message (CWE-532).
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6016. It implements ConfigurationException, so a
 * catch of that name takes it.
 *
 * Preconditions: none; instances come only from the named constructors
 * (the constructor is private).
 *
 * Thread-safety: immutable after construction.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\DsnParser;
 * use KaririCode\Database\Exception\InvalidDsnException;
 *
 * try {
 *     (new DsnParser())->parse('shop.example.com/orders');   // no scheme
 * } catch (InvalidDsnException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert(!str_contains($refused->getMessage(), 'shop'));
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-011, ADR-018; SPEC-001 §12 (code
 * 6016).
 *
 * @see https://www.rfc-editor.org/rfc/rfc3986
 * @since 6.0.0
 *
 * @api
 */
final class InvalidDsnException extends \RuntimeException implements ConfigurationException
{
    private function __construct(string $rule)
    {
        parent::__construct(message: '[DB_6016] ' . $rule, code: 6016);
    }

    public static function notAUri(): self
    {
        return new self('Invalid DSN: the value could not be parsed as a URI.');
    }

    public static function withFragment(): self
    {
        return new self('Invalid DSN: what follows a raw # would be lost; write the character as %23.');
    }
}
