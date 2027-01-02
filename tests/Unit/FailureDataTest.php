<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Database\Exception\AdvisoryLockNotAcquiredException;
use KaririCode\Database\Exception\AdvisoryLocksNotSupportedException;
use KaririCode\Database\Exception\ColumnNotFoundException;
use KaririCode\Database\Exception\CommitFailedException;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\ConnectionFailedException;
use KaririCode\Database\Exception\ConnectionLostException;
use KaririCode\Database\Exception\ConnectionNotConfiguredException;
use KaririCode\Database\Exception\ConstraintViolationException;
use KaririCode\Database\Exception\CredentialsRejectedException;
use KaririCode\Database\Exception\DatabaseNotFoundException;
use KaririCode\Database\Exception\DeadlockException;
use KaririCode\Database\Exception\ExecutionFailedException;
use KaririCode\Database\Exception\ForeignKeyViolationException;
use KaririCode\Database\Exception\IntrospectionFailedException;
use KaririCode\Database\Exception\InvalidBuilderStateException;
use KaririCode\Database\Exception\InvalidCharsetException;
use KaririCode\Database\Exception\InvalidDsnException;
use KaririCode\Database\Exception\InvalidStatementException;
use KaririCode\Database\Exception\LockTimeoutException;
use KaririCode\Database\Exception\MissingColumnException;
use KaririCode\Database\Exception\NoActiveTransactionException;
use KaririCode\Database\Exception\NotNullViolationException;
use KaririCode\Database\Exception\ParameterMismatchException;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\PreparationFailedException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\SavepointsNotSupportedException;
use KaririCode\Database\Exception\SchemaException;
use KaririCode\Database\Exception\SchemasNotSupportedException;
use KaririCode\Database\Exception\TableNotFoundException;
use KaririCode\Database\Exception\TooManyConnectionsException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Exception\UniqueViolationException;
use KaririCode\Database\Exception\UnknownDriverException;
use KaririCode\Database\Exception\UnknownDsnSchemeException;
use KaririCode\Database\Exception\UnknownTypeException;
use KaririCode\Database\Exception\UnreadableValueException;
use KaririCode\Database\Exception\UnsupportedFeatureException;
use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\Exception\UnwritableValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The data of a failure is typed, and its family says who can fix it (Specification 4.8.1 §8.4; ADR-017). */
final class FailureDataTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, class-string, array<int, ExceptionInterface>}> what a catch written for 5.x
     *                                                                                             names, a family, and the failures of both by their codes
     */
    public static function namesOf5(): iterable
    {
        yield 'connection' => [ConnectionException::class, Runtime::class, [
            6010 => ConnectionFailedException::toServer(),
            6011 => ConnectionLostException::toServer(),
            6015 => TooManyConnectionsException::onServer(),
        ]];
        yield 'configuration' => [ConfigurationException::class, Configuration::class, [
            6012 => CredentialsRejectedException::byServer(),
            6013 => DatabaseNotFoundException::onServer(),
            6016 => InvalidDsnException::notAUri(),
            6017 => UnknownDsnSchemeException::withoutDriver(),
            6018 => ConnectionNotConfiguredException::underName(),
            6019 => InvalidCharsetException::ofConnection(),
            6020 => UnknownDriverException::ofConnection(),
            6021 => UnusableTlsOptionException::named('sslmode'),
            6121 => UnknownTypeException::underName(),
        ]];
        yield 'a statement that the calling code or its setup has wrong' => [QueryException::class, Configuration::class, [
            6030 => InvalidStatementException::refusedByServer(),
            6037 => ParameterMismatchException::withPlaceholders(),
            6040 => InvalidBuilderStateException::withoutStatement(),
            6041 => MissingColumnException::inRow(),
            6102 => IntrospectionFailedException::withoutDatabase(),
        ]];
        yield 'a statement that the database failed' => [QueryException::class, Runtime::class, [
            6031 => ConstraintViolationException::byStatement(),
            6032 => UniqueViolationException::byStatement(),
            6033 => ForeignKeyViolationException::byStatement(),
            6034 => NotNullViolationException::byStatement(),
            6035 => DeadlockException::brokenByServer(),
            6036 => LockTimeoutException::whileWaiting(),
            6038 => PreparationFailedException::inDriver(),
            6039 => ExecutionFailedException::inDriver(),
        ]];
        yield 'a transaction that the calling code has wrong' => [TransactionException::class, Configuration::class, [
            6060 => NoActiveTransactionException::onConnection(),
        ]];
        yield 'a transaction that the database failed' => [TransactionException::class, Runtime::class, [
            6062 => CommitFailedException::afterFailedStatement(),
            6063 => AdvisoryLockNotAcquiredException::heldByAnotherSession(),
        ]];
        yield 'platform' => [PlatformException::class, Configuration::class, [
            6080 => UnsupportedFeatureException::named('RETURNING'),
            6081 => SavepointsNotSupportedException::byPlatform(),
            6082 => SchemasNotSupportedException::byPlatform(),
            6083 => AdvisoryLocksNotSupportedException::byPlatform(),
        ]];
        yield 'schema' => [SchemaException::class, Configuration::class, [
            6100 => TableNotFoundException::inSchema(),
            6101 => ColumnNotFoundException::inTable(),
        ]];
        yield 'a value that was read' => [TypeConversionException::class, Runtime::class, [
            6120 => UnreadableValueException::forType('string', 'integer'),
        ]];
        yield 'a value to write' => [TypeConversionException::class, Configuration::class, [
            6122 => UnwritableValueException::forType('string', 'datetime'),
        ]];
    }

    /**
     * @param class-string $group
     * @param class-string $family
     * @param array<int, ExceptionInterface> $failures
     */
    #[DataProvider('namesOf5')]
    #[Test]
    public function aCatchOfTheNameOf5TakesEachFailure(string $group, string $family, array $failures): void
    {
        foreach ($failures as $code => $failure) {
            self::assertInstanceOf($group, $failure);
            self::assertInstanceOf($family, $failure);
            self::assertSame($code, $failure->getCode());
        }
    }

    #[Test]
    public function theGroupsHoldEveryFailureOfThePackage(): void
    {
        $codes = array_merge(...array_map(static fn(array $group): array => array_keys($group[2]), array_values(iterator_to_array(self::namesOf5()))));
        $classes = array_filter(glob(dirname(__DIR__, 2) . '/src/Exception/*Exception.php') ?: [], static fn(string $file): bool => str_contains((string) file_get_contents($file), "\nfinal class "));

        self::assertCount(count($classes), array_unique($codes));
    }

    #[Test]
    public function anUnsupportedFeatureNamesTheFeature(): void
    {
        $unsupported = UnsupportedFeatureException::named('RETURNING');

        self::assertSame(['RETURNING', '[DB_6080] This platform does not support the feature: RETURNING.'], [$unsupported->feature, $unsupported->getMessage()]);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailedConversionNamesBothTypesAndNeverTheValue(): void
    {
        $unreadable = UnreadableValueException::forType(phpType: 'array', dbType: 'integer');
        $unwritable = UnwritableValueException::forType(phpType: 'array', dbType: 'integer');

        self::assertSame(['array', 'integer', '[DB_6120] Cannot read a value of type array as the type integer.'], [$unreadable->phpType, $unreadable->dbType, $unreadable->getMessage()]);
        self::assertSame(['array', 'integer', '[DB_6122] Cannot write a value of type array as the type integer.'], [$unwritable->phpType, $unwritable->dbType, $unwritable->getMessage()]);
    }

    #[Test]
    public function aQueryFailureTellsTheSqlStateWhereverPdoLeavesIt(): void
    {
        $thrown = new \PDOException('duplicate key');
        new \ReflectionProperty(\Exception::class, 'code')->setValue($thrown, '23505');
        $told = new \PDOException('SQLSTATE[HY000]: malformed JSON');
        $told->errorInfo = ['HY000', 1, 'malformed JSON'];
        $unknown = new \PDOException('lost');
        $unknown->errorInfo = ['', null, ''];

        self::assertSame(
            ['23505', 'HY000', null, null, null],
            array_map(
                static fn(?\Throwable $error): ?string => ExecutionFailedException::inDriver($error)->sqlState,
                [$thrown, $told, $unknown, new \PDOException('no state'), null],
            ),
        );
    }
}
