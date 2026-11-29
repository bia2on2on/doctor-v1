<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ReleaseBuildKeyGateTest extends TestCase
{
    public function testStrictCheckRejectsPlaceholderKeys(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';

        try {
            file_put_contents($licenseFile, <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = 'REPLACE_AT_RELEASE_WITH_ED25519_PUBLIC_B64';
    public const TRUSTED_PUBLIC_KEYS_B64 = [];
}
PHP_FIXTURE
            );
            file_put_contents($releaseFile, <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = 'REPLACE_AT_RELEASE_WITH_RELEASE_ED25519_PUBLIC_B64';
}
PHP_FIXTURE
            );

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile);
            self::assertSame(1, $status);
            self::assertStringContainsString('BUILD FAILED: placeholder/invalid production licence keys detected', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    public function testStrictCheckRejectsWrongLengthProductionKey(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';
        $wrongLengthKey = base64_encode(str_repeat("\x01", 31));
        $ringKey = base64_encode(str_repeat("\x02", 32));
        $releaseKey = base64_encode(str_repeat("\x03", 32));

        try {
            file_put_contents($licenseFile, sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
    public const TRUSTED_PUBLIC_KEYS_B64 = ['synthetic-test-only' => '%s'];
}
PHP_FIXTURE
                , $wrongLengthKey, $ringKey));
            file_put_contents($releaseFile, sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
}
PHP_FIXTURE
                , $releaseKey));

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile);
            self::assertSame(1, $status);
            self::assertStringContainsString('BUILD FAILED: placeholder/invalid production licence keys detected', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    public function testStrictCheckRejectsMalformedTrustedRingKeyWithFormattedPublicKeys(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';
        $licenseKey = base64_encode(str_repeat("\x01", 32));
        $releaseKey = base64_encode(str_repeat("\x03", 32));

        try {
            $licenseSource = sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
    public const TRUSTED_PUBLIC_KEYS_B64 = ['synthetic-test-only' => 'not-base64!'];
}
PHP_FIXTURE
                , $licenseKey);
            $releaseSource = sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
}
PHP_FIXTURE
                , $releaseKey);
            file_put_contents($licenseFile, $licenseSource);
            file_put_contents($releaseFile, $releaseSource);

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile);
            self::assertSame(1, $status);
            self::assertStringContainsString('BUILD FAILED: placeholder/invalid production licence keys detected', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    public function testStrictCheckRejectsAnEmptyTrustedRingWithFormattedPublicKeys(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';
        $licenseKey = base64_encode(str_repeat("\x01", 32));
        $releaseKey = base64_encode(str_repeat("\x03", 32));

        try {
            $licenseSource = sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
    public const TRUSTED_PUBLIC_KEYS_B64 = [];
}
PHP_FIXTURE
                , $licenseKey);
            $releaseSource = sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
}
PHP_FIXTURE
                , $releaseKey);
            file_put_contents($licenseFile, $licenseSource);
            file_put_contents($releaseFile, $releaseSource);

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile);
            self::assertSame(1, $status);
            self::assertStringContainsString('BUILD FAILED: placeholder/invalid production licence keys detected', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    public function testDefaultModeWarnsThatPlaceholderBuildIsInternalOnly(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';

        try {
            file_put_contents($licenseFile, <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = 'REPLACE_AT_RELEASE_WITH_ED25519_PUBLIC_B64';
    public const TRUSTED_PUBLIC_KEYS_B64 = [];
}
PHP_FIXTURE
            );
            file_put_contents($releaseFile, <<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = 'REPLACE_AT_RELEASE_WITH_RELEASE_ED25519_PUBLIC_B64';
}
PHP_FIXTURE
            );

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile, false);
            self::assertSame(0, $status);
            self::assertStringContainsString('WARNING: production licence keys are placeholders or invalid.', $output);
            self::assertStringContainsString('internal, noncommercial TEST ZIP', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    public function testStrictCheckAcceptsSyntheticWellFormedPublicKeyFixtures(): void
    {
        $root = dirname(__DIR__, 2);
        $fixtureDir = sys_get_temp_dir() . '/cpms-release-key-gate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($fixtureDir, 0700));
        $licenseFile = $fixtureDir . '/LicenseKeys.php';
        $releaseFile = $fixtureDir . '/ReleaseKeys.php';
        $licenseKey = base64_encode(str_repeat("\x01", 32));
        $ringKey = base64_encode(str_repeat("\x02", 32));
        $releaseKey = base64_encode(str_repeat("\x03", 32));

        try {
            file_put_contents($licenseFile, sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Licensing;
final class LicenseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
    public const TRUSTED_PUBLIC_KEYS_B64 = ['synthetic-test-only' => '%s'];
}
PHP_FIXTURE
                , $licenseKey, $ringKey));
            file_put_contents($releaseFile, sprintf(<<<'PHP_FIXTURE'
<?php
declare(strict_types=1);
namespace ClinicCore\Domain\Update;
final class ReleaseKeys {
    public const PRODUCTION_PUBLIC_B64 = '%s';
}
PHP_FIXTURE
                , $releaseKey));

            [$status, $output] = $this->runCheck($root, $licenseFile, $releaseFile);
            self::assertSame(0, $status, $output);
            self::assertStringContainsString('Production key formats passed', $output);
        } finally {
            @unlink($licenseFile);
            @unlink($releaseFile);
            @rmdir($fixtureDir);
        }
    }

    /**
     * @return array{int, string}
     */
    private function runCheck(string $root, string $licenseFile, string $releaseFile, bool $strict = true): array
    {
        $environment = array_merge(is_array(getenv()) ? getenv() : [], [
            'CPMS_RELEASE_STRICT' => $strict ? '1' : '0',
            'CPMS_RELEASE_CHECK_ONLY' => '1',
            'CPMS_LICENSE_KEYS_FILE' => $licenseFile,
            'CPMS_RELEASE_KEYS_FILE' => $releaseFile,
        ]);
        $process = proc_open(
            ['/bin/bash', $root . '/bin/build-release.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $environment
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return [$status, (string) $stdout . (string) $stderr];
    }
}
