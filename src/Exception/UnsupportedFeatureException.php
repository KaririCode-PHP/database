<?php

declare(strict_types=1);

namespace KaririCode\Database\Exception;

/**
 * The database of the connection lacks a feature that the call needs, such
 * as an isolation level. Savepoints, schemas and advisory locks have
 * classes of their own.
 *
 * One final class per failure (Specification 4.8.1 §8.4; ADR-017): family
 * Configuration, code 6080. It implements PlatformException, so a catch of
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
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\Enum\TransactionIsolationLevel;
 * use KaririCode\Database\Exception\UnsupportedFeatureException;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())->createConnection(new ConnectionParams('pdo_sqlite'));
 * try {
 *     $connection->setTransactionIsolation(TransactionIsolationLevel::RepeatableRead);
 * } catch (UnsupportedFeatureException $e) {
 *     $refused = $e;
 * }
 *
 * assert(isset($refused));
 * assert($refused->feature === 'isolation level REPEATABLE READ');
 * ```
 *
 * References: Spec V4.8.1 §8.4; ADR-003; SPEC-001 §12 (code 6080).
 *
 * @see https://www.sqlite.org/isolation.html
 * @since 6.0.0
 *
 * @api
 */
final class UnsupportedFeatureException extends \RuntimeException implements PlatformException
{
    private function __construct(
        /** The feature that the platform lacks, a name that this package chooses, such as RETURNING. */
        public readonly string $feature,
    ) {
        parent::__construct(message: "[DB_6080] This platform does not support the feature: {$feature}.", code: 6080);
    }

    /** $feature is a name that this package chooses, never input of the caller. */
    public static function named(string $feature): self
    {
        return new self($feature);
    }
}
