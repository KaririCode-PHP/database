<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Unit;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Database\Exception\PlatformException;
use KaririCode\Database\Exception\SchemaException;
use KaririCode\Database\Exception\TypeConversionException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The data of a failure is typed, and its family says who can fix it (Specification 4.8.1 §8.4; ADR-017). */
final class FailureDataTest extends TestCase
{
    #[Test]
    public function anUnsupportedFeatureNamesTheFeature(): void
    {
        $unsupported = PlatformException::unsupportedFeature('RETURNING');

        self::assertSame(['RETURNING', 6080, '[DB_6080] This platform does not support the feature: RETURNING.'], [$unsupported->feature, $unsupported->getCode(), $unsupported->getMessage()]);
        self::assertSame([null, 6081], [PlatformException::savepointsNotSupported()->feature, PlatformException::savepointsNotSupported()->getCode()]);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailedConversionNamesBothTypesAndNeverTheValue(): void
    {
        $failed = TypeConversionException::conversionFailed(phpType: 'array', dbType: 'integer');

        self::assertSame(['array', 'integer', 6120], [$failed->phpType, $failed->dbType, $failed->getCode()]);
    }

    #[Test]
    public function aMissingSchemaObjectIsAFaultOfTheSetupThatKeepsItsFamilyOf50(): void
    {
        $missing = [SchemaException::tableNotFound(), SchemaException::columnNotFound()];

        foreach ($missing as $failure) {
            self::assertInstanceOf(Configuration::class, $failure);
            self::assertInstanceOf(NotFound::class, $failure);
        }

        self::assertSame(
            [[6100, '[DB_6100] The requested table does not exist.'], [6101, '[DB_6101] The requested column does not exist.']],
            array_map(static fn(SchemaException $failure): array => [$failure->getCode(), $failure->getMessage()], $missing),
        );
    }
}
