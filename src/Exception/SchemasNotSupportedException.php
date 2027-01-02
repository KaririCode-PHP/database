<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database has no schemas to change to, as SQLite.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6082. It implements PlatformException, so a catch of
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
 * use KaririCode\Database\Exception\SchemasNotSupportedException;
 * use KaririCode\Database\ValueObject\PlatformVersion;
 *
 * $sqlite = new SqlitePlatform(new PlatformVersion('sqlite', 3, 45));
 * try {
 *     $sqlite->getSetSchemaPathSql('tenant_42');
 * } catch (SchemasNotSupportedException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert(!$sqlite->supportsSchemas());
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-003; SPEC-001 §12 (code 6082).
 *
 * @see https://www.sqlite.org/lang_naming.html
 * @since 6.0.0
 *
 * @api
 */
final class SchemasNotSupportedException extends \RuntimeException implements PlatformException
{
    private function __construct()
    {
        parent::__construct(message: '[DB_6082] This platform does not support schemas.', code: 6082);
    }

    public static function byPlatform(): self
    {
        return new self();
    }
}
