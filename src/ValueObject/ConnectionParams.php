<?php

declare(strict_types=1);

namespace KaririCode\Database\ValueObject;

use KaririCode\Database\Enum\DriverType;
use KaririCode\Database\Exception\ConfigurationException;

/**
 * Everything needed to open a connection: driver, host, port, database,
 * credentials, charset, free options, PDO attributes and the authority that
 * signed the server's certificate. The password can be read but is masked
 * in var_dump() and stack traces.
 *
 * Preconditions: driver is pdo_mysql, pdo_pgsql or pdo_sqlite (6020 from
 * driverType() otherwise); driverOptions are PDO attributes keyed by their
 * PDO::ATTR_* constant and replace the driver's defaults key by key.
 * tlsCaFile is a readable PEM file: with it a server driver connects only
 * over TLS, and only to a server whose certificate that authority signed
 * for the host (ADR-018). Without it the PHP driver picks the transport and
 * verifies nothing. Of the free options the drivers read only those that
 * ask for TLS, such as sslmode, and apply them or refuse to connect (6021).
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Database\ValueObject\ConnectionParams;
 *
 * $params = new ConnectionParams(
 *     driver: 'pdo_pgsql',
 *     host: 'db.internal',
 *     port: 5432,
 *     database: 'shop',
 *     username: 'app',
 *     password: 's3cret',
 * );
 *
 * assert($params->password === 's3cret');
 * assert($params->__debugInfo()['password'] === '********');
 * ```
 *
 * References: ADR-011 (DSN parser); ADR-018 (verified TLS); SPEC-001 §3.
 *
 * @see https://www.php.net/manual/en/class.sensitiveparameter.php
 *
 * @api
 */
final readonly class ConnectionParams
{
    /**
     * @param array<int, mixed> $driverOptions
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $driver,
        public string $host = 'localhost',
        public int $port = 3306,
        public string $database = '',
        public string $username = '',
        #[\SensitiveParameter]
        public private(set) string $password = '',
        public string $charset = 'utf8mb4',
        public array $options = [],
        public array $driverOptions = [],
        public ?string $tlsCaFile = null,
    ) {}

    public function driverType(): DriverType
    {
        return DriverType::tryFrom($this->driver) ?? throw ConfigurationException::unknownDriver();
    }

    public function __debugInfo(): array
    {
        return [
            'driver' => $this->driver,
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'password' => '********',
            'charset' => $this->charset,
            'tlsCaFile' => $this->tlsCaFile,
        ];
    }
}
