<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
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
    /**
     * Placeholder هم‌شکلِ `LicenseKeys::PRODUCTION_PUBLIC_B64`؛ فایلِ `ReleaseKeys.php`
     * مقدارِ بلندترِ خودش را دارد، پس این رشته با هیچ‌کدام byte-for-byte یکی نیست —
     * فقط همان الگوی `REPLACE_AT_RELEASE` را دارد که گیت تشخیص می‌دهد.
     */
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

    /**
     * Removing the placeholder classification alone leaves this strict test green,
     * because the later format validation also calls the value invalid; only the
     * default-mode test below sees the difference between placeholder and invalid.
     */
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

    /**
     * T1(i) — کامنتِ بالای ثابت نباید جای مقدارِ ثابت را بگیرد.
     *
     * خطِ کامنت شکلِ کاملِ اعلان را دارد (`const PRODUCTION_PUBLIC_B64 =`)، پس
     * الگویِ پیش از اصلاح (`grep -oE "PRODUCTION_PUBLIC_B64 = '[^']*'" | head -n 1`)
     * مقدارِ کامنت را برمی‌داشت و Placeholderِ واقعی «valid» گزارش می‌شد: با آن
     * الگو این تست قرمز است (اندازه‌گیری‌شده در shell: exit 0 به‌جای 1). برداشتنِ
     * فقط بخشِ anchor از الگویِ فعلی این تست را قرمز نمی‌کند، چون الگویِ بدونِ
     * anchor هم از ابتدای خط `const` می‌خواهد و خطِ `//` با `//` شروع می‌شود،
     * پس تطابق نمی‌دهد (اندازه‌گیری‌شده: همان exit 1).
     */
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

    /**
     * T2(ii)-symmetric — ثابتِ واقعیِ معتبر با کامنتِ Placeholder باید سبز شود.
     *
     * این تست به هر دو جهت حساس است (اندازه‌گیری‌شده در shell): با الگویِ پیش از
     * اصلاح exit 1 می‌شود، و با الگویِ فعلی که فقط بخشِ anchor از آن برداشته شده
     * هم exit 1 می‌شود — چون آن الگو هر خطی با `const PRODUCTION_PUBLIC_B64 =`
     * را می‌پذیرد و خطِ کامنتِ این fixture شکلِ کاملِ اعلان را دارد.
     */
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

    /**
     * T2 — هر کلاسِ «invalid» در حالت strict باید ZIP را بشکند.
     *
     * همهٔ پنج ردیف exit 1 می‌دهند. برچسبِ هر ردیف شرطی است که آن مقدار را
     * رد می‌کند، نه یکتاییِ آن شرط: حذفِ یک گاردِ ابتدایی به‌تنهایی هنوز توسط
     * یک بررسیِ بعدی گرفته می‌شود (اندازه‌گیری‌شده در shell: با حذفِ گاردِ
     * مقدارِ خالی، مقدارِ خالی همچنان exit 1 می‌دهد). تنها ردیفی که حذفِ
     * بررسیِ متناظرش را می‌گیرد ردیفِ طولِ decode است: با حذفِ آن بررسی،
     * مقدارِ ۴۴ نویسه‌ای با decode ۳۱ بایتی exit 0 می‌شود.
     * خروجی دقیقاً 1 است چون `release_key_gate` مقدارِ status=1 می‌گذارد و
     * شاخهٔ `--check-only` با `release_key_gate || exit 1` همان را برمی‌گرداند.
     *
     */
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

    /**
     * T1 — کامنتِ بلوکیِ بدونِ ستاره نباید اعلانِ جعلی بسازد.
     *
     * mutation note: اندازه‌گیری‌شده در shell — این fixture با اسکریپتِ فعلی
     * strict exit 1 است و با برداشتنِ شمارشِ خطوطِ توکن‌دار هم exit 1 می‌ماند
     * (1 -> 1). این تست فقط همین شکل را می‌پوشاند و ادعای بیشتری ندارد.
     */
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

    /**
     * T1 — دو اعلان در یک فایل باید fail-closed باشد، در هر دو ترتیب.
     *
     * mutation note: این تست شاخه‌ای را می‌پوشاند که شمارشِ غیرِ یک را `invalid`
     * می‌کند. بدونِ آن شاخه، `head -n 1` یکی از دو خط را انتخاب می‌کند: ترتیبی که
     * خطِ اولش معتبر است exit 0 می‌دهد و ترتیبی که خطِ اولش placeholder است exit 1،
     * پس assertionِ exit 1 روی هر دو ترتیب قرمز می‌شود (اندازه‌گیری‌شده در shell:
     * با اسکریپتِ پیش از این اصلاح 0 و 1، با اسکریپتِ فعلی 1 و 1).
     */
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
     * Concatenation attack: a valid literal first, a placeholder second.
     *
     * mutation note: measured in shell — removing the whole-line form check alone
     * turns this fixture green (exit 1 -> exit 0), because the first literal is
     * then taken as the value. Removing the token-line count alone leaves it at
     * exit 1, and the line itself carries one occurrence of the token and two
     * quoted literals.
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
     * Heredoc attack: a declaration-shaped line inside a heredoc plus a real
     * multi-line declaration. The single real declaration is the only one with
     * `=` on its own line, so the name count is what catches this.
     *
     * mutation note: measured in shell — removing the token-line count alone turns
     * this fixture green (1 -> 0); removing the class-line rule, the declaration
     * count or the whole-line form check alone leaves it at exit 1.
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

    /**
     * A fake unstarred block-comment declaration plus a real declaration split so
     * that `const` and the constant name sit on different lines.
     *
     * mutation note: measured in shell — with the token-line count removed this
     * fixture exits 0 (the comment line supplies a well-shaped value); with the
     * count present it exits 1. Removing the class-line rule, the declaration
     * count or the whole-line form check alone leaves it at exit 1.
     */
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

    /**
     * A fake heredoc declaration line plus a real declaration carrying a comment
     * between the constant name and `=`.
     *
     * mutation note: measured in shell — with the token-line count removed this
     * fixture exits 0; with the count present it exits 1. Removing the class-line
     * rule, the declaration count or the whole-line form check alone leaves it at
     * exit 1.
     */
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
     * A decoy class holding a valid declaration plus the real class's placeholder
     * declaration on the same line as its own class keyword.
     *
     * fixture note: the helper wraps the body in the target class, so the
     * generated file holds a decoy class (one declaration on its own line) nested
     * inside `LicenseKeys`, and a second class line that carries `const` and the
     * placeholder value on the class keyword's own line.
     *
     * mutation note: measured in shell — baseline strict exit 1; class-line rule
     * removed alone 1; token-line count removed alone 1; declaration count removed
     * alone 1; class-line rule and token-line count removed together 0.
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
     * A decoy class alone with a valid declaration; the real class holds none.
     *
     * mutation note: measured in shell — baseline strict exit 1; class-line rule
     * removed alone 0; token-line count removed alone 1 (the two class lines are
     * what the gate reports for this fixture).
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
            // فایلِ کپی‌شده ممکن است exec بیت نداشته باشد؛ unlink هیچ‌وقت اجرا نمی‌کند.
            unlink($item->getPathname());
        }
        rmdir($path);
    }
}
