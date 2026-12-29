<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Integration\Sqlite;

use KaririCode\Database\Tests\Support\Sqlite;
use KaririCode\Database\Tests\Support\TypeRoundTrip;
use KaririCode\Database\Core\Type\TypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Every built-in type through a real SQLite column and back. */
#[CoversClass(TypeRegistry::class)]
final class TypeRoundTripTest extends TestCase
{
    use TypeRoundTrip;

    #[DataProvider('builtInTypeSamples')]
    #[Test]
    public function builtInTypeRoundTrips(string $type, mixed $value): void
    {
        $connection = Sqlite::connection();

        self::assertTypeRoundTrips($connection, $connection->platform, $type, $value);
    }

    #[DataProvider('floats')]
    #[Test]
    public function aFloatKeepsItsDigits(float $value): void
    {
        self::assertFloatKeepsItsDigits(Sqlite::connection(), $value);
    }
}
