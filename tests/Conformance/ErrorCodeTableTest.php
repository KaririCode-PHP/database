<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Database\Exception\ConfigurationException;
use KaririCode\Database\Exception\ConnectionException;
use KaririCode\Database\Exception\DatabaseException;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\QueryException;
use KaririCode\Database\Exception\SchemaException;
use KaririCode\Database\Exception\TransactionException;
use KaririCode\Database\Exception\TypeConversionException;
use KaririCode\Database\Exception\UnusableTlsOptionException;
use KaririCode\Database\Tests\Support\SourceFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 §12 is what an application reads to handle a failure: its code,
 * its class, who can fix it and its message. Each row is what the factory
 * of the row builds, and no factory is missing.
 */
#[CoversClass(ConfigurationException::class)]
#[CoversClass(ConnectionException::class)]
#[CoversClass(PlatformException::class)]
#[CoversClass(QueryException::class)]
#[CoversClass(SchemaException::class)]
#[CoversClass(TransactionException::class)]
#[CoversClass(TypeConversionException::class)]
#[CoversClass(UnusableTlsOptionException::class)]
final class ErrorCodeTableTest extends TestCase
{
    private const string SPECIFICATION = SourceFiles::ROOT . '/docs/spec/SPEC-001-database-abstraction-layer.md';

    private const array FAMILIES = ['Runtime' => Runtime::class, 'Configuration' => Configuration::class, 'NotFound' => NotFound::class];

    /** @return iterable<string, array{int, string, string, string, string}> code, exception, factory, family and message */
    public static function rows(): iterable
    {
        preg_match_all('/^\| (?<code>\d{4}) \| `(?<exception>\w+)` \| `(?<factory>\w+)\(\)`[^|]* \| (?<family>[^|]+) \| (?<message>[^|]+) \|$/m', SourceFiles::read(self::SPECIFICATION), $rows, PREG_SET_ORDER);

        foreach ($rows as $row) {
            yield "{$row['code']} {$row['factory']}()" => [(int) $row['code'], $row['exception'], $row['factory'], $row['family'], $row['message']];
        }
    }

    #[DataProvider('rows')]
    #[Test]
    public function aRowIsWhatItsFactoryBuilds(int $code, string $exception, string $factory, string $family, string $message): void
    {
        $method = new \ReflectionMethod("KaririCode\\Database\\Exception\\{$exception}", $factory);
        $arguments = [];

        foreach ($method->getParameters() as $parameter) {
            $arguments[$parameter->getName()] = $parameter->getName() === 'previous' ? new \PDOException('the driver') : strtoupper($parameter->getName());
        }

        $failure = $method->invokeArgs(null, $arguments);

        self::assertInstanceOf(DatabaseException::class, $failure);
        self::assertSame([$code, "[DB_{$code}] " . self::filled($message, $arguments)], [$failure->getCode(), $failure->getMessage()]);
        self::assertSame($arguments['previous'] ?? null, $failure->getPrevious(), 'the failure of the driver is kept');
        self::assertSame(self::familiesOf($family), array_keys(array_filter(self::FAMILIES, static fn(string $type): bool => is_a($failure, $type))));
    }

    #[Test]
    public function everyFactoryHasARow(): void
    {
        $factories = [];

        foreach (SourceFiles::php('src/Exception') as $file) {
            $type = SourceFiles::typeOf($file);
            self::assertNotNull($type, $file);

            foreach ((new \ReflectionClass($type))->getMethods(\ReflectionMethod::IS_STATIC) as $method) {
                $factories[] = basename($file, '.php') . '::' . $method->getName();
            }
        }

        $listed = array_map(static fn(array $row): string => "{$row[1]}::{$row[2]}", array_values(iterator_to_array(self::rows())));
        sort($factories);
        sort($listed);

        self::assertSame($factories, $listed);
    }

    /** @param array<string, mixed> $arguments */
    private static function filled(string $message, array $arguments): string
    {
        return (string) preg_replace_callback(
            '/\{\$(\w+)\}/',
            static fn(array $name): string => is_string($arguments[$name[1]] ?? null) ? $arguments[$name[1]] : '',
            $message,
        );
    }

    /** @return list<string> the families that the row names, in the order of FAMILIES */
    private static function familiesOf(string $family): array
    {
        return array_values(array_filter(array_keys(self::FAMILIES), static fn(string $name): bool => str_contains($family, $name)));
    }
}
