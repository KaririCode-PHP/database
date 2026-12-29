<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use DirectoryIterator;
use KaririCode\Database\Tests\Support\SourceFiles;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The project structure of the KaririCode Specification (§31), measured
 * over the folders rather than asserted in prose: src/ holds only the
 * roles of the structure, and tests/ only the three suites and what they
 * share. A folder outside the lists fails here.
 */
#[CoversNothing]
final class ProjectStructureTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** §31: the roles of src/, plus Enum and Attribute for the enums and the attributes. */
    private const array SOURCE = ['Attribute', 'Configuration', 'Contract', 'Core', 'Enum', 'Event', 'Exception', 'Integration', 'Provider', 'ValueObject'];

    /** §31: the three suites; Documentation holds the prelude kcode runs the examples with, Fixture and Support what the suites share. */
    private const array TESTS = ['Conformance', 'Documentation', 'Fixture', 'Integration', 'Support', 'Unit'];

    #[Test]
    public function sourceHoldsOnlyTheRolesOfTheStructure(): void
    {
        self::assertSame([], array_values(array_diff(self::folders('src'), self::SOURCE)));
    }

    #[Test]
    public function theTestsHoldOnlyTheSuitesAndWhatTheyShare(): void
    {
        self::assertSame([], array_values(array_diff(self::folders('tests'), self::TESTS)));
    }

    /** ASVS V15.2.3: composer installs the source and its documents, no test, tool or lock of the development. */
    #[Test]
    public function anInstallationHoldsTheSourceAndItsDocuments(): void
    {
        $entries = array_map(basename(...), glob(self::ROOT . '/*') ?: []);
        $shipped = array_diff($entries, self::listed('.gitattributes', '#^/(\S+)\s+export-ignore$#m'), self::listed('.gitignore', '#^/([^/\s]+)/?$#m'));
        sort($shipped);

        self::assertSame(['CHANGELOG.md', 'CONTRIBUTING.md', 'LICENSE', 'README.md', 'SECURITY.md', 'composer.json', 'src'], $shipped);
    }

    /** @return list<string> the entries of the root that the file lists */
    private static function listed(string $file, string $pattern): array
    {
        preg_match_all($pattern, SourceFiles::read(self::ROOT . '/' . $file), $matches);

        return $matches[1];
    }

    /**
     * @return list<string> the folders directly under the directory, sorted
     */
    private static function folders(string $directory): array
    {
        $folders = [];

        foreach (new DirectoryIterator(self::ROOT . '/' . $directory) as $entry) {
            if ($entry->isDir() && !$entry->isDot()) {
                $folders[] = $entry->getFilename();
            }
        }

        sort($folders);

        return $folders;
    }
}
