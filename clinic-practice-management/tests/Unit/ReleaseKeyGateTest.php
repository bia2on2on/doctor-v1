<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * RELEASE-KEY-GATE — `bin/build-release.sh` باید ZIPی بسازد که کلید عمومی
 * Placeholder داخلش نباشد.
 *
 * تست خودِ اسکریپت را در درختِ fixture اجرا می‌کند (proc_open) با دو فایل کلید
 * مصنوعی، پس نه به network نه به composer نیاز دارد: حالت check-only پیش از
 * `composer validate` برمی‌گردد. مقدار Placeholder و قاعدهٔ اعتبار از کدِ واقعی
 * گرفته شده است: `LicenseKeys::PRODUCTION_PUBLIC_B64` (Placeholder base64-نامعتبر)
 * و `ReleaseKeys::PRODUCTION_PUBLIC_B64`.
 *
 * PHPUnit 10.5 (Unit) — تست case از `PHPUnit\Framework\TestCase` ارث می‌برد.
 */
final class ReleaseKeyGateTest extends TestCase
{
    /** Placeholder واقعی کد (byte-for-byte از `LicenseKeys.php`/`ReleaseKeys.php`). */
    private const PLACEHOLDER = 'REPLACE_AT_RELEASE_WITH_ED25519_PUBLIC_B64';

    /** 32 بایتِ بامعنا، base64 → طول 44، پایان '=' (شکل کلید عمومی Ed25519). */
    private const VALID_KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cpms-keygate-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/plugin/bin', 0777, true));
        self::assertTrue(mkdir($this->root . '/plugin/src/Domain/Licensing', 0777, true));
        self::assertTrue(mkdir($this->root . '/plugin/src/Domain/Update', 0777, true));

        $script = dirname(__DIR__, 2) . '/bin/build-release.sh';
        self::assertFileExists($script, 'the release build script must exist');
        self::assertTrue(copy($script, $this->root . '/plugin/bin/build-release.sh'));
        // check-only پیش از خواندن composer.lock برمی‌گردد؛ این فایل فقط برای
        // اینکه نبودش در حالت strict به خطای گمراه‌کننده تبدیل نشود.
        self::assertTrue(touch($this->root . '/plugin/composer.lock'));
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $this->removeTree($this->root);
        }
        parent::tearDown();
    }

    public function testPlaceholderKeysFailTheStrictGate(): void
    {
        $this->writeKeys(self::PLACEHOLDER, self::PLACEHOLDER);

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertNotSame(0, $run['exit'], 'a placeholder key must fail the strict gate');
        self::assertStringContainsString('RELEASE KEY GATE FAILED', $run['stderr']);
        self::assertStringContainsString('LicenseKeys', $run['stderr']);
        self::assertStringContainsString('ReleaseKeys', $run['stderr']);
    }

    public function testValidKeysPassTheStrictGate(): void
    {
        $this->writeKeys(self::VALID_KEY, self::VALID_KEY);

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertSame(0, $run['exit'], 'a 32-byte base64 key must pass the strict gate: ' . $run['stderr']);
        self::assertStringContainsString('RELEASE KEY: LicenseKeys', $run['stdout']);
        self::assertStringContainsString('CHECK-ONLY', $run['stdout']);
    }

    public function testDefaultModeWarnsLoudlyAndStillPasses(): void
    {
        $this->writeKeys(self::PLACEHOLDER, self::VALID_KEY);

        // پیش‌فرض: CI این اسکریپت را صدا می‌زند، پس پیش‌فرض نباید بشکند.
        $run = $this->runGate([]);

        self::assertSame(0, $run['exit'], 'default mode must not break the CI build: ' . $run['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is placeholder', $run['stderr']);
        self::assertStringContainsString('NOT commercially shippable', $run['stderr']);
        // کلید معتبر هم در همین اجرا بی‌هشدار رد می‌شود.
        self::assertStringContainsString('RELEASE KEY: ReleaseKeys', $run['stdout']);
        self::assertStringNotContainsString('WARNING: ReleaseKeys', $run['stderr']);
    }

    public function testOptInIsNotTriggeredByTheStrictSwitchName(): void
    {
        // گارد نام: کلیدِ opt-in باید دقیقاً CPMS_RELEASE_STRICT باشد؛ یک نام
        // غلط نباید بی‌صدا حالت strict را روشن کند.
        $this->writeKeys(self::PLACEHOLDER, self::PLACEHOLDER);

        $run = $this->runGate(['CPMS_ALLOW_PLACEHOLDER_KEYS' => '1']);

        self::assertSame(0, $run['exit'], 'an unknown env var must not change the default');
        self::assertStringContainsString('WARNING:', $run['stderr']);
    }

    private function writeKeys(string $license, string $release): void
    {
        self::assertNotFalse(file_put_contents(
            $this->root . '/plugin/src/Domain/Licensing/LicenseKeys.php',
            "<?php\nfinal class LicenseKeys\n{\n    public const PRODUCTION_PUBLIC_B64 = '" . $license . "';\n}\n"
        ));
        self::assertNotFalse(file_put_contents(
            $this->root . '/plugin/src/Domain/Update/ReleaseKeys.php',
            "<?php\nfinal class ReleaseKeys\n{\n    public const PRODUCTION_PUBLIC_B64 = '" . $release . "';\n}\n"
        ));
    }

    /**
     * @param array<string, string> $extra_env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runGate(array $extra_env): array
    {
        $env = ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')];
        foreach ($extra_env as $name => $value) {
            $env[$name] = $value;
        }

        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(
            ['bash', $this->root . '/plugin/bin/build-release.sh', '--check-only'],
            $spec,
            $pipes,
            $this->root . '/plugin',
            $env
        );
        self::assertIsResource($proc, 'proc_open must start bash');
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function removeTree(string $path): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }
            // فایلِ کپی‌شده ممکن است exec بیت نداشته باشد؛ unlink هیچ‌وقت اجرا نمی‌کند.
            unlink($item->getPathname());
        }
        rmdir($path);
    }
}
