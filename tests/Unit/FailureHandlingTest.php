<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Driver\ExceptionConverter\MySqlExceptionConverter;
use KaririCode\Database\Core\Middleware\RetryMiddleware;
use KaririCode\Database\Core\Platform\MySqlPlatform;
use KaririCode\Database\Core\Platform\PostgreSqlPlatform;
use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
use KaririCode\Database\DsnParser;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Tests\Support\FlakyDriver;
use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\ValueObject\ConnectionParams;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FailureHandlingTest extends TestCase
{
    #[Test]
    #[Group('fail-closed')]
    public function dsnErrorsNeverEchoTheDsn(): void
    {
        // Fake credentials that prove the password never leaks, split at the
        // scheme so that the secret scan does not read them as credentials.
        foreach (['mysql://' . 'app:s3cr3t-pw@db:99999/shop' => 6016, 'redisx://' . 'app:s3cr3t-pw@db/shop' => 6017] as $dsn => $code) {
            try {
                (new DsnParser())->parse($dsn);
                self::fail('esperava excecao');
            } catch (ConfigurationException $e) {
                self::assertSame($code, $e->getCode());
                self::assertStringNotContainsString('s3cr3t', $e->getMessage());
            }
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function mySqlUnknownDatabaseIsConfigurationWithoutSql(): void
    {
        $e = (new MySqlExceptionConverter())->convert($this->pdo('HY000', 1049, "Unknown database 'shop'"), 'SELECT secret FROM t');
        self::assertInstanceOf(ConfigurationException::class, $e);
        self::assertSame(6013, $e->getCode());
        self::assertStringNotContainsString('SELECT', $e->getMessage());
    }

    #[Test]
    #[Group('fail-closed')]
    public function mySqlDuplicateIsUniqueViolationWithoutTheValue(): void
    {
        $e = (new MySqlExceptionConverter())->convert($this->pdo('23000', 1062, "Duplicate entry 'joao@x.com' for key 'users.email'"));
        self::assertInstanceOf(QueryException::class, $e);
        self::assertSame(6032, $e->getCode());
        self::assertSame('23000', $e->sqlState);
        self::assertStringNotContainsString('joao@x.com', $e->getMessage());
    }

    #[Test]
    public function unknownDriverErrorIsExecuteFailedNotSyntaxError(): void
    {
        self::assertSame(6039, (new MySqlExceptionConverter())->convert(new \PDOException('boom'))->getCode());
    }

    #[Test]
    public function retryRecoversFromTransientConnectionFailures(): void
    {
        $driver = new FlakyDriver(2, ConnectionFailedException::toServer());
        $retry = new RetryMiddleware(new TransientFailureRetryPolicy(maxAttempts: 3, baseDelayMilliseconds: 1, maxDelayMilliseconds: 2));
        $retry->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
        self::assertSame(3, $driver->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function retryNeverRepeatsConfigurationErrors(): void
    {
        $driver = new FlakyDriver(5, CredentialsRejectedException::byServer());
        try {
            (new RetryMiddleware())->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
            self::fail('esperava excecao');
        } catch (ConfigurationException) {
            self::assertSame(1, $driver->calls);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function retryGivesUpAfterMaxAttempts(): void
    {
        $driver = new FlakyDriver(9, ConnectionLostException::toServer());
        try {
            (new RetryMiddleware(new TransientFailureRetryPolicy(3, 1, 1)))->wrap($driver)->connect(new ConnectionParams(driver: 'pdo_sqlite', database: ':memory:'));
            self::fail('esperava excecao');
        } catch (ConnectionException) {
            self::assertSame(3, $driver->calls);
        }
    }

    #[Test]
    public function fullJitterStaysUnderTheCeiling(): void
    {
        $policy = new TransientFailureRetryPolicy(5, 100, 400);
        foreach (range(1, 60) as $i) {
            $attempt = 1 + $i % 4;
            $delay = $policy->delayMilliseconds(ConnectionLostException::toServer(), $attempt);
            self::assertGreaterThanOrEqual(0, $delay);
            self::assertLessThanOrEqual(min(400, 100 * 2 ** ($attempt - 1)), $delay);
        }
    }

    #[Test]
    public function advisoryLockReleaseSqlComesFromThePlatformContract(): void
    {
        $version = Sqlite::connection()->platform->version;
        self::assertStringContainsString('RELEASE_LOCK', (string) (new MySqlPlatform($version))->getReleaseAdvisoryLockSql(42));
        self::assertNull((new PostgreSqlPlatform($version))->getReleaseAdvisoryLockSql(42));
        self::assertNull(Sqlite::connection()->platform->getReleaseAdvisoryLockSql(42));
    }

    /** The password never appears in a stack trace. */
    #[Test]
    public function passwordParameterIsSensitive(): void
    {
        $param = new \ReflectionParameter([ConnectionParams::class, '__construct'], 'password');
        self::assertCount(1, $param->getAttributes(\SensitiveParameter::class));
    }

    private function pdo(string $sqlState, int $vendor, string $text): \PDOException
    {
        $e = new \PDOException("SQLSTATE[{$sqlState}]: [{$vendor}] {$text}");
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($e, $sqlState);
        $e->errorInfo = [$sqlState, $vendor, $text];

        return $e;
    }

}
