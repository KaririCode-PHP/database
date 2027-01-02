<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * ConnectionRegistry has no connection under the name that the application
 * asked for: a wiring error, not a missing resource.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6018. It implements ConfigurationException, so a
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
 * use KaririCode\Database\Core\Connection\ConnectionRegistry;
 * use KaririCode\Database\Exception\ConnectionNotConfiguredException;
 *
 * $registry = new ConnectionRegistry(['default' => 'sqlite::memory:']);
 * try {
 *     $registry->get('reporting');
 * } catch (ConnectionNotConfiguredException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($registry->names() === ['default']);
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-011; SPEC-001 §12 (code 6018).
 *
 * @see https://www.rfc-editor.org/rfc/rfc9110
 * @since 6.0.0
 *
 * @api
 */
final class ConnectionNotConfiguredException extends \RuntimeException implements ConfigurationException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6018] No connection is configured under the requested name.', code: 6018);
    }

    public static function underName(): self
    {
        return new self();
    }
}
