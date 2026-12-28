<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use KaririCode\Database\Tests\Support\SourceFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * SECURITY.md maps each ASVS requirement the package claims to the test
 * that verifies it (Specification §24.5): a requirement without evidence is
 * not claimed, and a test that is renamed or removed fails here.
 */
#[CoversNothing]
final class SecurityMapTest extends TestCase
{
    private const string POLICY = SourceFiles::ROOT . '/SECURITY.md';

    #[Test]
    public function everyTestOfTheMapExists(): void
    {
        self::assertGreaterThan(0, preg_match_all('/`(\w+Test(?:Case)?)::(\w+)`/', SourceFiles::read(self::POLICY), $named, PREG_SET_ORDER));
        $classes = self::testClasses();
        $missing = array_filter($named, static fn(array $test): bool => !isset($classes[$test[1]]) || !self::isTest($classes[$test[1]], $test[2]));

        self::assertSame([], array_column($missing, 0));
    }

    /** The evidence is a test, a command or a section of the policy itself. */
    #[Test]
    public function everyRequirementOfThePackageHasEvidence(): void
    {
        $policy = SourceFiles::read(self::POLICY);
        self::assertSame(1, preg_match('/^### Verified in this package$(.+?)^### /ms', $policy, $section));
        self::assertGreaterThan(0, preg_match_all('/^\| (V[\d.]+) .+ \| ([^|]+) \|$/m', $section[1] ?? '', $rows, PREG_SET_ORDER));
        $claims = array_filter($rows, static fn(array $row): bool => preg_match('/`[^`]+`|\Athis policy\z/', $row[2]) !== 1);

        self::assertSame([], array_column($claims, 1));
    }

    /** @return array<string, class-string> by short name */
    private static function testClasses(): array
    {
        $classes = [];

        foreach (SourceFiles::php('tests') as $path) {
            $type = SourceFiles::typeOf($path);

            if ($type !== null) {
                $classes[basename($path, '.php')] = $type;
            }
        }

        return $classes;
    }

    /** @param class-string $class */
    private static function isTest(string $class, string $method): bool
    {
        return method_exists($class, $method) && (new \ReflectionMethod($class, $method))->getAttributes(Test::class) !== [];
    }
}
