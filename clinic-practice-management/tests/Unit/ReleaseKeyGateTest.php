<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RELEASE-KEY-GATE — tests for `bin/build-release.sh`.
 *
 * The test runs the script in a fixture tree (proc_open) with two synthetic key
 * files, so it needs neither network nor composer.
 *
 * PHPUnit 10.5 (Unit) — تست case از `PHPUnit\Framework\TestCase` ارث می‌برد.
 */
final class ReleaseKeyGateTest extends TestCase
{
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

        $run = $this->runGate([]);

        self::assertSame(0, $run['exit'], 'default mode must not break the CI build: ' . $run['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is placeholder', $run['stderr']);
        self::assertStringContainsString('NOT commercially shippable', $run['stderr']);
        self::assertStringContainsString('RELEASE KEY: ReleaseKeys', $run['stdout']);
        self::assertStringNotContainsString('WARNING: ReleaseKeys', $run['stderr']);
    }

    public function testOptInIsNotTriggeredByTheStrictSwitchName(): void
    {
        $this->writeKeys(self::PLACEHOLDER, self::PLACEHOLDER);

        $run = $this->runGate(['CPMS_ALLOW_PLACEHOLDER_KEYS' => '1']);

        self::assertSame(0, $run['exit'], 'an unknown env var must not change the default');
        self::assertStringContainsString('WARNING:', $run['stderr']);
    }

    public function testPlaceholderStaysVisibleWhenACommentCarriesAValidLookingKey(): void
    {
        $this->writeKeys(
            self::PLACEHOLDER,
            self::VALID_KEY,
            "// public const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n"
        );

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertSame(1, $run['exit'], 'the real placeholder must still fail strict mode: ' . $run['stderr']);
        self::assertStringContainsString('RELEASE KEY GATE FAILED: LicenseKeys', $run['stderr']);
    }

    public function testValidConstantPassesWhenACommentCarriesAPlaceholderLookingValue(): void
    {
        $this->writeKeys(
            self::VALID_KEY,
            self::VALID_KEY,
            "// public const PRODUCTION_PUBLIC_B64 = '" . self::PLACEHOLDER . "';\n"
        );

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertSame(0, $run['exit'], 'a valid constant must pass even with a noisy comment: ' . $run['stderr']);
        self::assertStringContainsString('RELEASE KEY: LicenseKeys', $run['stdout']);
    }

    #[DataProvider('invalidKeyProvider')]
    public function testInvalidKeysFailTheStrictGate(string $key, string $protected_rule): void
    {
        $this->writeKeys($key, self::VALID_KEY);

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertSame(1, $run['exit'], 'invalid key must fail strict mode (' . $protected_rule . '): ' . $run['stderr']);
        self::assertStringContainsString('RELEASE KEY GATE FAILED: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $run['stderr']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidKeyProvider(): array
    {
        // decodeٔ طول‌ها با `base64 -d | wc -c` در shell اندازه‌گیری شد:
        // 44 نویسه با پایان '==' → 31 بایت.
        return [
            'empty value' => ['', 'classify_release_key: empty value -> invalid'],
            'wrong length (4 chars)' => ['AAAA', 'classify_release_key: length not 44 -> invalid'],
            'no trailing equals (44 chars)' => [
                str_repeat('A', 44),
                'classify_release_key: last char not "=" -> invalid',
            ],
            'character outside the base64 alphabet' => [
                str_repeat('A', 42) . '-=',
                'classify_release_key: alphabet case -> invalid',
            ],
            'decodes to 31 bytes, not 32' => [
                str_repeat('A', 42) . '==',
                'classify_release_key: decoded length not 32 -> invalid',
            ],
        ];
    }

    public function testUnstarredBlockCommentLineIsNotAcceptedAsTheDeclaration(): void
    {
        $this->writeKeys(
            self::PLACEHOLDER,
            self::VALID_KEY,
            "/*\npublic const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n*/\n"
        );

        $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

        self::assertSame(1, $run['exit'], 'two declaration-looking lines must fail closed: ' . $run['stderr']);
        self::assertStringContainsString('is invalid (2 non-comment token lines; 2 declaration lines;', $run['stderr']);
    }

    public function testTwoDeclarationsFailClosedInEitherOrder(): void
    {
        $decl = static fn ( string $key ): string => "    public const PRODUCTION_PUBLIC_B64 = '" . $key . "';\n";

        foreach ( [ self::VALID_KEY, self::PLACEHOLDER ] as $first ) {
            $second = $first === self::VALID_KEY ? self::PLACEHOLDER : self::VALID_KEY;
            $this->writeKeys($first, self::VALID_KEY, '', $decl($first) . $decl($second));

            $run = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);

            self::assertSame(1, $run['exit'], 'two declarations must fail closed: ' . $run['stderr']);
            self::assertStringContainsString('is invalid (2 non-comment token lines; 2 declaration lines;', $run['stderr']);
        }
    }

    /**
     * Concatenation: the line the builder writes carries one occurrence of the
     * token and two quoted literals.
     */
    public function testConcatenatedKeyLiteralFailsClosed(): void
    {
        $this->writeKeys(
            '',
            self::VALID_KEY,
            '',
            "    public const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "' . '" . self::PLACEHOLDER . "';\n"
        );

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a concatenated declaration must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    /**
     * Fixture: a heredoc block (`$note = <<<TXT` … `TXT;`) whose body holds a
     * `public const PRODUCTION_PUBLIC_B64` line, then a declaration written as
     * `public const PRODUCTION_PUBLIC_B64` followed by `=` on the next line.
     */
    public function testFakeDeclarationLineBesideAMultiLineDeclarationFailsClosed(): void
    {
        $body = "\$note = <<<TXT\n"
            . "public const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n"
            . "TXT;\n"
            . "    public const PRODUCTION_PUBLIC_B64\n"
            . "        = '" . self::PLACEHOLDER . "';\n";

        $this->writeKeys('', self::VALID_KEY, '', $body);

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a fake declaration line must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    public function testFakeBlockCommentPlusSplitDeclarationFailsClosed(): void
    {
        $this->writeKeys(
            '',
            self::VALID_KEY,
            '',
            "/*\npublic const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n*/\n"
            . "    public const\n"
            . "        PRODUCTION_PUBLIC_B64 = '" . self::PLACEHOLDER . "';\n"
        );

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a block-comment decoy must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    public function testFakeHeredocLineAndInterleavedCommentFailClosed(): void
    {
        $this->writeKeys(
            '',
            self::VALID_KEY,
            '',
            "\$note = <<<TXT\npublic const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\nTXT;\n"
            . "    public const PRODUCTION_PUBLIC_B64 /* legacy */ = '" . self::PLACEHOLDER . "';\n"
        );

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a heredoc decoy must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    /**
     * Fixture: a decoy class with a valid declaration, then a single line that
     * opens `final class LicenseKeys` and carries the placeholder declaration.
     */
    public function testDecoyClassAndClassLineDeclarationFailClosed(): void
    {
        $this->writeKeys(
            '',
            self::VALID_KEY,
            "final class Decoy\n{\n    public const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n}\n",
            "final class LicenseKeys { public const PRODUCTION_PUBLIC_B64 = '" . self::PLACEHOLDER . "';\n}\n"
        );

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a class-line declaration must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    /**
     * Fixture: a decoy class with a valid declaration, then a single line
     * declaring `private const UNRELATED = 1`.
     */
    public function testDecoyClassWithoutRealDeclarationFailsClosed(): void
    {
        $this->writeKeys(
            '',
            self::VALID_KEY,
            "final class Decoy\n{\n    public const PRODUCTION_PUBLIC_B64 = '" . self::VALID_KEY . "';\n}\n",
            "    private const UNRELATED = 1;\n"
        );

        $strict = $this->runGate(['CPMS_RELEASE_STRICT' => '1']);
        self::assertSame(1, $strict['exit'], 'a decoy class alone must fail closed: ' . $strict['stderr']);

        $default = $this->runGate([]);
        self::assertSame(0, $default['exit'], 'default mode must only warn: ' . $default['stderr']);
        self::assertStringContainsString('WARNING: LicenseKeys PRODUCTION_PUBLIC_B64 is invalid', $default['stderr']);
    }

    private function writeKeys(
        string $license,
        string $release,
        string $license_preamble = '',
        string $license_body = ''
    ): void {
        if ( $license_body === '' ) {
            $license_body = "    public const PRODUCTION_PUBLIC_B64 = '" . $license . "';\n";
        }
        self::assertNotFalse(file_put_contents(
            $this->root . '/plugin/src/Domain/Licensing/LicenseKeys.php',
            "<?php\n" . $license_preamble . "final class LicenseKeys\n{\n" . $license_body . "}\n"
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
            // فایلِ کپی‌شده ممکن است exec بیت نداشته باشد، پس با unlink حذف می‌شود.
            unlink($item->getPathname());
        }
        rmdir($path);
    }
}
