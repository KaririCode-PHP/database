<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The scheme of the DSN belongs to no driver of this package, and
 * DsnParser was given no driver for it.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6017. It implements ConfigurationException, so a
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
 * use KaririCode\Database\DsnParser;
 * use KaririCode\Database\Exception\UnknownDsnSchemeException;
 *
 * try {
 *     (new DsnParser())->parse('oracle://db/shop');
 * } catch (UnknownDsnSchemeException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert((new DsnParser(['shop' => 'pdo_sqlite']))->parse('shop::memory:')->driver === 'pdo_sqlite');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-011; SPEC-001 §12 (code 6017).
 *
 * @see https://www.rfc-editor.org/rfc/rfc3986#section-3.1
 * @since 6.0.0
 *
 * @api
 */
final class UnknownDsnSchemeException extends \RuntimeException implements ConfigurationException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6017] Unknown DSN scheme.', code: 6017);
    }

    public static function withoutDriver(): self
    {
        return new self();
    }
}
