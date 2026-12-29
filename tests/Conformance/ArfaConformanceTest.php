<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use KaririCode\Database\Tests\Support\SourceFiles;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

// ── ArfaConformanceTest ──────────────────────────────────────────────

/** The structural rules of ARFA 1.3 and the metadata of Spec V4.3.3 (E-044). */
final class ArfaConformanceTest extends TestCase
{
    #[Test]
    public function everyFileDeclaresStrictTypes(): void
    {
        foreach (SourceFiles::php('src') as $file) {
            self::assertStringContainsString('declare(strict_types=1);', SourceFiles::read($file), $file);
        }
    }

    #[Test]
    public function oneTypePerFile(): void
    {
        foreach (SourceFiles::php('src') as $file) {
            $declarations = preg_match_all('/^(final |abstract |readonly )*(class|interface|enum|trait) \w+/m', SourceFiles::read($file));
            self::assertLessThanOrEqual(1, $declarations, $file);
        }
    }

    #[Test]
    public function noSerializationAntipatterns(): void
    {
        foreach (SourceFiles::php('src') as $file) {
            self::assertDoesNotMatchRegularExpression('/function (toArray|fromArray|jsonSerialize)\s*\(/', SourceFiles::read($file), $file);
        }
    }

    #[Test]
    public function noInterfaceSuffix(): void
    {
        foreach (SourceFiles::php('src') as $file) {
            self::assertDoesNotMatchRegularExpression('/^interface \w+Interface\b/m', SourceFiles::read($file), $file);
        }
    }

    #[Test]
    public function composerHasKaririCodeMetadata(): void
    {
        $composer = SourceFiles::json(SourceFiles::ROOT . '/composer.json');
        $extra = $composer['extra'] ?? null;
        self::assertIsArray($extra);
        self::assertArrayNotHasKey('arfa', $extra, 'extra.arfa foi substituido por extra.kariricode (E-044)');
        $meta = $extra['kariricode'] ?? null;
        self::assertIsArray($meta);
        self::assertSame('database', $meta['component'] ?? null);
        self::assertSame('4.11.0', $meta['spec'] ?? null);
        self::assertSame(['version' => '1.3', 'level' => 1], $meta['arfa'] ?? null);
        self::assertSame(['version' => '5.0', 'level' => 2], $meta['asvs'] ?? null);
        self::assertSame('6000–6199', $meta['error-code-range'] ?? null);
    }
}
