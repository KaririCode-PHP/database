<?php

declare(strict_types=1);

namespace KaririCode\Database\Core\Cache;

use KaririCode\Database\Core\Type\ScalarValue;
use Psr\SimpleCache\CacheInterface;

/**
 * How one query is cached by executeCacheQuery(): for how long, under which
 * key and in which PSR-16 store. The default key is a SHA-256 of the SQL,
 * the parameters, their types and the scope of the connection (its server,
 * database, user and tenant), so different parameters or tenants never
 * share an entry. The connection knows that scope:
 * DefaultConnection::resultCacheKey() gives the key of an entry that has to
 * be deleted from the store.
 *
 * Preconditions: ttl in seconds, 0 for the store's default lifetime; a
 * fixed key is the caller's to keep unique, among tenants too. The scope is
 * the one the connection opened with: where the same session serves several
 * tenants (a later SET search_path, row-level security), give each tenant
 * its own store or key. Parameters are serialized only to be hashed, never
 * unserialized.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; the connection does the caching.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\Core\Cache\CacheProfile;
 * use KaririCode\Database\Core\Connection\ConnectionFactory;
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $connection = (new ConnectionFactory())
 *     ->createConnection(new ConnectionParams(driver: 'pdo_sqlite'));
 * $profile = new CacheProfile(ttl: 300);   // add cache: $psr16Cache to keep the rows
 * $sql = 'SELECT name FROM countries WHERE code = ?';
 *
 * $brazil = $connection->resultCacheKey($sql, ['BR'], [], $profile);
 * $chile = $connection->resultCacheKey($sql, ['CL'], [], $profile);
 *
 * assert($brazil !== $chile);
 * assert((new CacheProfile(key: 'countries'))->generateCacheKey($sql, ['BR'], []) === 'countries');
 * ```
 *
 * References: ADR-010 (result cache); SPEC-001 §4.1.
 *
 * @see https://www.php-fig.org/psr/psr-16/
 *
 * @api
 */
final readonly class CacheProfile
{
    /**
     * @param int $ttl Cache lifetime in seconds
     * @param ?string $key Custom cache key (null = auto-generate from SQL+params hash)
     * @param ?CacheInterface $cache PSR-16 cache (null = use the connection default)
     */
    public function __construct(
        public int $ttl = 0,
        public ?string $key = null,
        public ?CacheInterface $cache = null,
    ) {}

    /**
     * Without the scope of a connection this is the key of no stored result:
     * use DefaultConnection::resultCacheKey().
     *
     * @param array<int|string, int> $types
     * @param array<int|string, mixed> $params
     * @param string $scope What tells the rows of this connection from another's
     */
    public function generateCacheKey(string $sql, array $params, array $types, string $scope = ''): string
    {
        if ($this->key !== null) {
            return $this->key;
        }

        // serialize() only feeds the hash and is never unserialized (CWE-502 is the risk
        // of unserialize()). json_encode() returned false for invalid binary bytes, and
        // queries with different parameters shared one key. serialize() cuts a float to
        // the digits of a setting, so its text goes in, marked as a float by its list.
        $values = array_map(static fn(mixed $value): mixed => is_float($value) ? [ScalarValue::floatText($value)] : $value, $params);

        return hash('sha256', serialize([$scope, $sql, $values, $types]));
    }
}
