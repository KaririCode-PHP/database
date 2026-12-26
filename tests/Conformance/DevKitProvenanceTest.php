<?php

declare(strict_types=1);

namespace KaririCode\Database\Tests\Conformance;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('fail-closed')]
final class DevKitProvenanceTest extends TestCase
{
    #[Test]
    public function verifiedToolchainPrecedesAllGatesAndSpecificationFailureRemainsMandatory(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
        $installer = (string) file_get_contents($root . '/tools/ci/install-admitted-devkit.sh');

        foreach (['GH_CLI_SHA256', 'KCODE_SHA256', 'KCODE_BUNDLE_SHA256'] as $digest) {
            self::assertMatchesRegularExpression("/^  $digest: '[a-f0-9]{64}'$/m", $workflow);
        }
        foreach (['KCODE_TAG_OBJECT', 'KCODE_SOURCE_COMMIT'] as $revision) {
            self::assertMatchesRegularExpression("/^  $revision: '[a-f0-9]{40}'$/m", $workflow);
        }
        self::assertMatchesRegularExpression("/^  KCODE_VERSION: '[0-9]+\\.[0-9]+\\.[0-9]+'$/m", $workflow);
        self::assertMatchesRegularExpression('/id: install_devkit\s+env:\s+KCODE_GITHUB_API_TOKEN: \$\{\{ github\.token \}\}\s+run: bash tools\/ci\/install-admitted-devkit\.sh\s+- name: Install the tools of devkit\.lock\s+id: init_devkit\s+run: kcode init/', $workflow);
        self::assertStringContainsString('run: bash tools/ci/test-install-admitted-devkit.sh', $workflow);
        self::assertSame(1, substr_count($workflow, 'KCODE_GITHUB_API_TOKEN:'));
        self::assertMatchesRegularExpression('/run: composer check\s+- run: composer sbom[\s\S]+run: kcode --no-docker spec:check/', $workflow);
        self::assertStringContainsString("if: \${{ !cancelled() && steps.install_devkit.outcome == 'success' && steps.init_devkit.outcome == 'success' }}", $workflow);
        self::assertStringNotContainsString('continue-on-error:', $workflow);
        self::assertSame(1, substr_count($workflow, 'run: kcode --no-docker spec:check'));

        foreach ([
            'set -euo pipefail',
            'unset KCODE_GITHUB_API_TOKEN',
            'export -n api_token',
            'curl --disable --proto',
            '--header @-',
            'unset api_token',
            '.verification.verified == true',
            '.verification.reason == "valid"',
            'sha256sum -c kcode.phar.sha256',
            'sha256sum -c -',
            '"$verifier" attestation verify kcode.phar',
            '--signer-workflow',
            '--source-ref refs/heads/main',
            '--source-digest "$KCODE_SOURCE_COMMIT"',
            '--deny-self-hosted-runners --format json',
            'type == "array" and length > 0',
        ] as $control) {
            self::assertStringContainsString($control, $installer);
        }
    }
}
