<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Database\Core\Driver\ExceptionConverter\AbstractExceptionConverter;
use KaririCode\Database\Core\Driver\ExceptionConverter\MySqlExceptionConverter;
use KaririCode\Database\Core\Driver\ExceptionConverter\PostgreSqlExceptionConverter;
use KaririCode\Database\Core\Driver\ExceptionConverter\SqliteExceptionConverter;
use KaririCode\Database\Core\Resilience\TransientFailureRetryPolicy;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\InvalidStatementException;
use KaririCode\Database\Exception\LockTimeoutException;
use KaririCode\Database\Exception\NotNullViolationException;
use KaririCode\Database\Exception\ParameterMismatchException;
use KaririCode\Database\Exception\PreparationFailedException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\ValueObject\PlatformVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the vendor-code and SQLSTATE tables of the converters, the
 * transient classification and backoff of the retry policy, and version
 * comparison: each row is one mapping a mutant could silently break.
 */
#[CoversClass(MySqlExceptionConverter::class)]
#[CoversClass(PostgreSqlExceptionConverter::class)]
#[CoversClass(SqliteExceptionConverter::class)]
#[CoversClass(AbstractExceptionConverter::class)]
#[CoversClass(TransientFailureRetryPolicy::class)]
#[CoversClass(PlatformVersion::class)]
final class ConversionAndRetryTest extends TestCase
{
    /** @return iterable<string, array{int, class-string<DatabaseException>, int}> */
    public static function mySqlVendorCodes(): iterable
    {
        yield 'access denied' => [1045, ConfigurationException::class, 6012];
        yield 'unknown database' => [1049, ConfigurationException::class, 6013];
        yield 'column cannot be null' => [1048, QueryException::class, 6034];
        yield 'duplicate entry' => [1062, QueryException::class, 6032];
        yield 'lock wait timeout' => [1205, QueryException::class, 6036];
        yield 'deadlock' => [1213, QueryException::class, 6035];
        yield 'a row that changed after the snapshot of MariaDB' => [1020, QueryException::class, 6035];
        yield 'parent row referenced' => [1451, QueryException::class, 6033];
        yield 'child row without parent' => [1452, QueryException::class, 6033];
        yield 'cannot connect' => [2002, ConnectionException::class, 6010];
        yield 'server has gone away' => [2006, ConnectionException::class, 6011];
        yield 'too many connections' => [1040, ConnectionException::class, 6015];
        yield 'no access to the database' => [1044, ConfigurationException::class, 6012];
        yield 'lost during the query' => [2013, ConnectionException::class, 6011];
        yield 'closed for being idle' => [4031, ConnectionException::class, 6011];
    }

    /** @return iterable<string, array{string, int}> */
    public static function postgreSqlConnectMessages(): iterable
    {
        yield 'wrong password' => ['FATAL:  password authentication failed for user "app"', 6012];
        yield 'unknown database' => ['FATAL:  database "shop" does not exist', 6013];
        yield 'server full' => ['FATAL:  sorry, too many clients already', 6015];
        yield 'translated message' => ['FATAL:  autenticação do tipo senha falhou para o usuário "app"', 6010];
        yield 'server down' => ['could not connect to server: Connection refused', 6010];
    }

    /** libpq reports every refused connection as 08006; only the message tells them apart. */
    #[DataProvider('postgreSqlConnectMessages')]
    #[Test]
    public function postgreSqlConnectFailuresAreReadFromTheMessage(string $message, int $code): void
    {
        $exception = self::pdo('08006', 7, "connection to server failed: {$message}");

        self::assertSame($code, (new PostgreSqlExceptionConverter())->convertConnectFailure($exception)->getCode());
        self::assertSame(6011, (new PostgreSqlExceptionConverter())->convert($exception)->getCode(), 'after connecting, 08006 is a lost connection');
    }

    /** Reported as a failed connection, a missing parameter was sent again by a retry policy. */
    #[Test]
    public function postgreSqlTellsAMissingParameterFromABrokenConnection(): void
    {
        $converter = new PostgreSqlExceptionConverter();

        self::assertSame(6037, $converter->convert(self::pdo('08P01', 7, 'ERROR:  bind message supplies 1 parameters, but prepared statement "" requires 2'))->getCode());
        self::assertSame(6010, $converter->convert(self::pdo('08P01', 7, 'FATAL:  unsupported frontend protocol'))->getCode());
    }

    /** @return iterable<string, array{string, string, int}> the SQLSTATE of PDO, the message, and the code of the exception */
    public static function failuresAfterTheConnect(): iterable
    {
        yield 'closed by an administrator' => ['HY000', "FATAL:  terminating connection due to administrator command\nserver closed the connection unexpectedly", 6011];
        yield 'closed by an administrator, with the code of the server' => ['57P01', 'FATAL:  terminating connection due to administrator command', 6011];
        yield 'a replica that has to go on' => ['40001', 'FATAL:  terminating connection due to conflict with recovery', 6011];
        yield 'closed without a word' => ['HY000', "server closed the connection unexpectedly\n\tThis probably means the server terminated abnormally", 6011];
        yield 'closed over TLS' => ['HY000', 'SSL connection has been closed unexpectedly', 6011];
        yield 'cut over TLS' => ['HY000', 'SSL SYSCALL error: EOF detected', 6011];
        yield 'broken TLS' => ['HY000', 'SSL error: unexpected eof while reading', 6011];
        yield 'no answer from the network' => ['HY000', 'could not receive data from server: Connection timed out', 6011];
        yield 'nothing reaches the network' => ['HY000', 'could not send data to server: Broken pipe', 6011];
        yield 'answers out of step' => ['HY000', 'lost synchronization with server: got message type "x", length 7', 6011];
        yield 'a statement after the loss' => ['HY000', 'no connection to the server', 6011];
        yield 'an answer after the loss' => ['HY000', 'connection not open', 6011];
        yield 'libpq refuses the statement, the session stays' => ['HY000', 'number of parameters must be between 0 and 65535', 6039];
        yield 'a value that holds the words of libpq' => ['22P02', 'ERROR:  invalid input syntax for type integer: "no connection to the server"', 6039];
        yield 'a value that holds the word of the server' => ['22P02', 'ERROR:  invalid input syntax for type integer: "FATAL:"', 6039];
        yield 'the time of the statement is over, the session stays' => ['57014', 'ERROR:  canceling statement due to statement timeout', 6039];
    }

    /** Most of these have no SQLSTATE of the server, so the message tells: FATAL is an error that ends the session, and the rest is libpq's. */
    #[DataProvider('failuresAfterTheConnect')]
    #[Test]
    public function postgreSqlTellsALostSessionFromAFailedStatement(string $sqlState, string $message, int $code): void
    {
        self::assertSame($code, (new PostgreSqlExceptionConverter())->convert(self::pdo($sqlState, 7, $message))->getCode());
    }

    #[Test]
    public function atConnectTimeOnlyConfigurationAndConnectionOutcomesRemain(): void
    {
        $converter = new MySqlExceptionConverter();

        self::assertSame(6012, $converter->convertConnectFailure(self::pdo('HY000', 1045))->getCode());
        self::assertSame(6015, $converter->convertConnectFailure(self::pdo('HY000', 1040))->getCode());
        self::assertSame(6010, $converter->convertConnectFailure(self::pdo('HY000', 2006))->getCode(), 'a lost connection is a failed one');
        self::assertSame(6010, $converter->convertConnectFailure(self::pdo('HY000', 1062))->getCode(), 'no query outcome at connect time');
        self::assertSame(6010, $converter->convertConnectFailure(new \RuntimeException('boom'))->getCode());
    }

    /** @return iterable<string, array{int, string, int}> */
    public static function sqliteErrors(): iterable
    {
        yield 'busy' => [5, 'database is locked', 6036];
        yield 'locked' => [6, 'database table is locked', 6036];
        yield 'unique' => [19, 'UNIQUE constraint failed: users.email', 6032];
        yield 'foreign key' => [19, 'FOREIGN KEY constraint failed', 6033];
        yield 'not null' => [19, 'NOT NULL constraint failed: users.name', 6034];
        yield 'a parameter too many' => [25, 'column index out of range', 6037];
        yield 'syntax' => [1, 'near "SELEC": syntax error', 6039];
    }

    #[DataProvider('sqliteErrors')]
    #[Test]
    public function sqliteResultCodesAndConstraintTexts(int $resultCode, string $message, int $code): void
    {
        self::assertSame($code, (new SqliteExceptionConverter())->convert(self::pdo('HY000', $resultCode, $message))->getCode());
    }

    /**
     * The SQLSTATE is HY000, so only the vendor table can produce the code.
     *
     * @param class-string<DatabaseException> $class
     */
    #[DataProvider('mySqlVendorCodes')]
    #[Test]
    public function mySqlVendorCodeDecidesTheException(int $vendor, string $class, int $code): void
    {
        $converted = (new MySqlExceptionConverter())->convert(self::pdo('HY000', $vendor));

        self::assertInstanceOf($class, $converted);
        self::assertSame($code, $converted->getCode());
    }

    /** @return iterable<string, array{string, int}> */
    public static function sqlStates(): iterable
    {
        yield 'connection exception' => ['08001', 6010];
        yield 'invalid authorization' => ['28000', 6012];
        yield 'unique violation' => ['23505', 6032];
        yield 'foreign key violation' => ['23503', 6033];
        yield 'not null violation' => ['23502', 6034];
        yield 'other integrity violation' => ['23000', 6031];
        yield 'serialization failure' => ['40001', 6035];
        yield 'syntax error or access rule' => ['42000', 6030];
        yield 'wrong number of parameters' => ['HY093', 6037];
        yield 'unclassified' => ['HY000', 6039];
    }

    /** A vendor code the table does not know falls back to the SQLSTATE class. */
    #[DataProvider('sqlStates')]
    #[Test]
    public function sqlStateClassDecidesWhenTheVendorCodeIsUnknown(string $sqlState, int $code): void
    {
        self::assertSame($code, (new MySqlExceptionConverter())->convert(self::pdo($sqlState, 9999))->getCode());
    }

    #[Test]
    public function ANonPdoErrorIsAnExecuteFailure(): void
    {
        $converted = (new MySqlExceptionConverter())->convert(new \RuntimeException('boom', 1062));

        self::assertInstanceOf(QueryException::class, $converted);
        self::assertSame(6039, $converted->getCode());
    }

    /** @return iterable<string, array{AbstractExceptionConverter, string|int, int}> the converter, the SQLSTATE on the exception and the code */
    public static function errorsWithoutTheirDetails(): iterable
    {
        foreach (['MySQL' => new MySqlExceptionConverter(), 'PostgreSQL' => new PostgreSqlExceptionConverter(), 'SQLite' => new SqliteExceptionConverter()] as $server => $converter) {
            yield "{$server}: a syntax error" => [$converter, '42000', 6030];
            yield "{$server}: an unclassified error" => [$converter, 'HY000', 6039];
            yield "{$server}: no SQLSTATE at all" => [$converter, 0, 6039];
        }
    }

    /** PDO raises errors of its own, such as "There is no active transaction", without errorInfo and with the code 0. */
    #[DataProvider('errorsWithoutTheirDetails')]
    #[Test]
    public function withoutTheDetailsOfTheDriverTheSqlStateDecides(AbstractExceptionConverter $converter, string|int $sqlState, int $code): void
    {
        $exception = new \PDOException('fixture');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($exception, $sqlState);
        $converted = $converter->convert($exception);

        self::assertSame([$code, $exception], [$converted->getCode(), $converted->getPrevious()]);
    }

    /** Drivers may refine the SQLSTATE step; the base class must call the override. */
    #[Test]
    public function ASubclassCanRefineTheSqlStateStep(): void
    {
        $converter = new class extends AbstractExceptionConverter {
            #[\Override]
            protected function convertFromVendorCode(\Throwable $exception, ?string $sql): ?DatabaseException
            {
                return null;
            }

            #[\Override]
            protected function convertFromSqlState(string $sqlState, \Throwable $previous, ?string $sql): DatabaseException
            {
                return ParameterMismatchException::withPlaceholders($previous);
            }

            #[\Override]
            protected function convertIntegrityViolation(string $sqlState, \Throwable $previous): DatabaseException
            {
                return PreparationFailedException::inDriver($previous);
            }
        };

        self::assertSame(6037, $converter->convert(self::pdo('08001', 0))->getCode());
    }

    /** @return iterable<string, array{\Throwable, bool}> */
    public static function errors(): iterable
    {
        yield 'connection failed' => [ConnectionFailedException::toServer(), true];
        yield 'connection lost' => [ConnectionLostException::toServer(), true];
        yield 'deadlock' => [DeadlockException::brokenByServer(), true];
        yield 'lock timeout' => [LockTimeoutException::whileWaiting(), true];
        yield 'not null violation' => [NotNullViolationException::byStatement(), false];
        yield 'invalid parameter count' => [ParameterMismatchException::withPlaceholders(), false];
        yield 'syntax error' => [InvalidStatementException::refusedByServer(), false];
        yield 'credentials rejected' => [CredentialsRejectedException::byServer(), false];
        yield 'foreign error with a deadlock code' => [new \RuntimeException('not ours', 6035), false];
    }

    #[DataProvider('errors')]
    #[Test]
    public function onlyConnectionFailuresDeadlocksAndLockTimeoutsAreRetried(\Throwable $error, bool $transient): void
    {
        self::assertSame($transient, (new TransientFailureRetryPolicy())->shouldRetry($error, 1));
    }

    #[Test]
    public function defaultPolicyAllowsThreeAttempts(): void
    {
        $policy = new TransientFailureRetryPolicy();
        $error = ConnectionLostException::toServer();

        self::assertTrue($policy->shouldRetry($error, 2));
        self::assertFalse($policy->shouldRetry($error, 3));
    }

    /** @return iterable<string, array{int, int}> */
    public static function defaultCeilings(): iterable
    {
        yield 'first retry' => [1, 100];
        yield 'second retry' => [2, 200];
        yield 'fifth retry' => [5, 1600];
        yield 'capped' => [6, 2000];
    }

    /** Full jitter: delays spread over the whole [0, ceiling] range and never pass it. */
    #[DataProvider('defaultCeilings')]
    #[Test]
    public function defaultBackoffDoublesFromOneHundredUpToTwoSeconds(int $attempt, int $ceiling): void
    {
        $delays = self::delays(new TransientFailureRetryPolicy(), $attempt, 300);

        self::assertLessThanOrEqual($ceiling, max($delays));
        self::assertGreaterThan(intdiv($ceiling * 3, 4), max($delays));
        self::assertLessThan(intdiv($ceiling, 4), min($delays));
    }

    #[Test]
    public function attemptZeroUsesTheBaseDelay(): void
    {
        $delays = self::delays(new TransientFailureRetryPolicy(baseDelayMilliseconds: 40, maxDelayMilliseconds: 1000), 0, 200);

        self::assertLessThanOrEqual(40, max($delays));
        self::assertGreaterThan(30, max($delays));
    }

    #[Test]
    public function theExponentStopsAtTwenty(): void
    {
        $ceiling = 1 << 20;
        $delays = self::delays(new TransientFailureRetryPolicy(baseDelayMilliseconds: 1, maxDelayMilliseconds: PHP_INT_MAX), 30, 200);

        self::assertLessThanOrEqual($ceiling, max($delays));
        self::assertGreaterThan(intdiv($ceiling * 3, 4), max($delays));
    }

    #[Test]
    public function delaysIncludeZeroAndNeverGoBelowIt(): void
    {
        $tiny = self::delays(new TransientFailureRetryPolicy(baseDelayMilliseconds: 1, maxDelayMilliseconds: 1), 1, 200);
        $none = self::delays(new TransientFailureRetryPolicy(baseDelayMilliseconds: 0), 3, 100);
        $negative = self::delays(new TransientFailureRetryPolicy(baseDelayMilliseconds: -5), 1, 20);

        self::assertContains(0, $tiny);
        self::assertContains(1, $tiny);
        self::assertSame([0], array_values(array_unique($none)));
        self::assertSame([0], array_values(array_unique($negative)));
    }

    #[Test]
    public function versionDefaultsToMinorAndPatchZero(): void
    {
        $version = new PlatformVersion('mysql', 8);

        self::assertSame([0, 0], [$version->minor, $version->patch]);
        self::assertSame('mysql 8.0.0', (string) $version);
    }

    /** @return iterable<string, array{int, int, int, int, bool}> */
    public static function comparisons(): iterable
    {
        yield 'same major, minor omitted' => [8, 0, 8, 0, true];
        yield 'same major, higher minor asked' => [8, 0, 8, 1, false];
        yield 'same version' => [8, 4, 8, 4, true];
        yield 'one minor short' => [8, 3, 8, 4, false];
        yield 'newer major beats any minor' => [9, 0, 8, 5, true];
        yield 'older major loses' => [7, 9, 8, 0, false];
        yield 'older major with a higher minor' => [7, 9, 8, 5, false];
    }

    #[DataProvider('comparisons')]
    #[Test]
    public function versionComparesMajorThenMinor(int $major, int $minor, int $wantMajor, int $wantMinor, bool $expected): void
    {
        $version = new PlatformVersion('postgresql', $major, $minor);

        self::assertSame($expected, $wantMinor === 0 ? $version->gte($wantMajor) : $version->gte($wantMajor, $wantMinor));
    }

    private static function pdo(string $sqlState, int $vendor, string $text = 'fixture'): \PDOException
    {
        $exception = new \PDOException("SQLSTATE[{$sqlState}]: [{$vendor}] {$text}");
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($exception, $sqlState);
        $exception->errorInfo = [$sqlState, $vendor, $text];

        return $exception;
    }

    /**
     * @param positive-int $samples
     * @return non-empty-list<int>
     */
    private static function delays(TransientFailureRetryPolicy $policy, int $attempt, int $samples): array
    {
        return array_map(
            static fn(int $i): int => $policy->delayMilliseconds(ConnectionLostException::toServer(), $attempt),
            range(1, $samples),
        );
    }

    /** @return iterable<string, array{string, string|int, int}> the state of the connection, the SQLSTATE and the code */
    public static function translatedFailures(): iterable
    {
        yield 'a lost session' => ['Bad connection.', 'HY000', 6011];
        yield 'a session that the server ended' => ['Bad connection.', '57P01', 6011];
        yield 'a call that says nothing' => ['Bad connection.', 0, 6011];
        yield 'another failure' => ['Connection OK; waiting to send.', 'HY000', 6039];
        yield 'a unique constraint' => ['Connection OK; waiting to send.', '23505', 6032];
    }

    /** libpq writes its messages in the language of the system, and PDO the state of the connection in English. */
    #[DataProvider('translatedFailures')]
    #[Group('fail-closed')]
    #[Test]
    public function postgreSqlTellsALostSessionByTheStateOfTheConnection(string $state, string|int $sqlState, int $code): void
    {
        $session = new class ($state) extends \PDO {
            public function __construct(private readonly string $state)
            {
                parent::__construct('sqlite::memory:');
            }

            #[\Override]
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === self::ATTR_CONNECTION_STATUS ? $this->state : parent::getAttribute($attribute);
            }
        };
        $failure = \is_int($sqlState) ? new \PDOException('') : self::pdo($sqlState, 7, 'der Server beendete die Verbindung unerwartet');

        self::assertSame($code, (new PostgreSqlExceptionConverter($session))->convert($failure)->getCode());
    }

    /** A handle that cannot say it is no reason for another failure than the first. */
    #[Test]
    public function aSessionWithoutAStateLeavesTheFailureAsItIs(): void
    {
        self::assertSame(6039, (new PostgreSqlExceptionConverter(new \PDO('sqlite::memory:')))->convert(self::pdo('HY000', 7, 'erreur'))->getCode());
    }
}
