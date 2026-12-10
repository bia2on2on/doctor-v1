<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate;
use PHPUnit\Framework\TestCase;

/**
 * N1 — پیش‌بررسیِ ساختاریافتهٔ موتورِ دیتابیس برای فعال‌سازی.
 *
 * این تست ماتریسِ نسخه‌ها را به {@see DatabaseCompatibilityGate::check()} می‌دهد و
 * سه چیز را ثابت می‌کند:
 *  ۱. تصمیمِ `supported` عیناً همان تصمیمِ {@see DatabaseCompatibilityGate::engine()}
 *     است — یعنی همان دروازه‌ای که مهاجرت 0027 استفاده می‌کند؛ پیش‌بررسیِ
 *     فعال‌سازی نمی‌تواند مجموعهٔ مجاز را بازتر یا بسته‌تر از دروازهٔ واقعی
 *     اعلام کند (MySQL 8، MariaDB 10.11.x، 11.4.x و 11.8.x پذیرفته؛ MariaDB 10.6.x / 11.9.0 و MySQL 5.7 رد می‌شوند).
 *  ۲. فیلدهای engine/version فقط گزارشِ شواهدند (مثلاً MariaDB 11.9.0 با
 *     supported=false و engine=mariadb) و هیچ اثری روی تصمیم ندارند.
 *  ۳. پیامِ ردِ فعال‌سازی، موتور/نسخهٔ شناسایی‌شده و مجموعهٔ پذیرفته‌شده را از
 *     ثابتِ `ACCEPTED_SET_WORDING` اعلام می‌کند؛ تستِ 0027 فقط وجودِ دو رشتهٔ
 *     `MySQL 8` و `MariaDB 10.11.x` را در فایلِ مهاجرت می‌سنجد و آن را با ثابت مقایسه نمی‌کند.
 *
 * در این PR مجموعهٔ مجاز به MariaDB 11.4.x و 11.8.x گسترش یافته و نمونهٔ رد در
 * CustomRoleArchivalMigrationTest به MariaDB 11.9.0 و 11.5.0 تغییر داده شده است.
 */
final class DatabaseCompatibilityGateActivationCheckTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     *     version, comment, expected supported, expected reported engine family
     */
    public static function matrix(): array
    {
        return [
            'mysql 8.0'             => ['8.0.36', 'MySQL Community Server - GPL', true, DatabaseCompatibilityGate::ENGINE_MYSQL],
            'mysql 8.4'             => ['8.4.6', 'MySQL Community Server - GPL', true, DatabaseCompatibilityGate::ENGINE_MYSQL],
            'mariadb 10.11.x'       => ['10.11.19-MariaDB-ubu2404', 'mariadb.org binary distribution', true, DatabaseCompatibilityGate::ENGINE_MARIADB],
            'mariadb 11.4.13'       => ['11.4.13-MariaDB', 'mariadb.org binary distribution', true, DatabaseCompatibilityGate::ENGINE_MARIADB],
            'mariadb 11.4.12'       => ['11.4.12-MariaDB', 'mariadb.org binary distribution', true, DatabaseCompatibilityGate::ENGINE_MARIADB],
            'mariadb 11.8.6 live'   => ['11.8.6-MariaDB', 'mariadb.org binary distribution', true, DatabaseCompatibilityGate::ENGINE_MARIADB],
            'mariadb 10.6.x'        => ['10.6.16-MariaDB', 'mariadb.org binary distribution', false, DatabaseCompatibilityGate::ENGINE_MARIADB],
            'mysql 5.7'             => ['5.7.44', 'MySQL Community Server (GPL)', false, DatabaseCompatibilityGate::ENGINE_MYSQL],
            'empty evidence'        => ['', '', false, DatabaseCompatibilityGate::ENGINE_UNKNOWN],
            'garbage version'       => ['garbage', '', false, DatabaseCompatibilityGate::ENGINE_UNKNOWN],
            'garbage with mysql hint' => ['garbage', 'MySQL', false, DatabaseCompatibilityGate::ENGINE_MYSQL],
            '5.5.5-prefixed mariadb' => ['5.5.5-10.11.2-MariaDB-log', 'mariadb.org binary distribution', true, DatabaseCompatibilityGate::ENGINE_MARIADB],
        ];
    }

    /**
     * تصمیمِ supported دقیقاً همان engine() است؛ engine/version گزارشِ شواهدند.
     *
     * @dataProvider matrix
     */
    public function testCheckAgreesWithTheMigrationGateAndReportsEvidence(
        string $version,
        string $comment,
        bool $supported,
        string $engine_family
    ): void {
        $result = DatabaseCompatibilityGate::check( $version, $comment );

        self::assertSame( $supported, $result['supported'], 'supported must mirror the verified-set gate: ' . $version );
        self::assertSame(
            $supported,
            DatabaseCompatibilityGate::engine( $version, $comment ) !== null,
            'check() may never diverge from engine() — the migration-0027 defence in depth stays aligned: ' . $version
        );
        self::assertSame( $engine_family, $result['engine'], 'reported engine family for: ' . $version );
        self::assertSame( trim( $version ), $result['version'], 'the detected version string is reported verbatim: ' . $version );
        self::assertNotSame( '', $result['reason'], 'a reason is always present' );

        if ( $supported ) {
            self::assertSame( 'verified database server', $result['reason'] );
        } else {
            self::assertSame(
                'unsupported database server; ' . DatabaseCompatibilityGate::ACCEPTED_SET_WORDING,
                $result['reason']
            );
        }
    }

    /**
     * D-ادامهٔ ماتریس — موتورِ «شناسایی‌شده» هیچ‌وقت به معنای پذیرش نیست:
     * MariaDB 11.9.0 شناسایی و گزارش می‌شود ولی رد.
     */
    public function testRejectedEnginesAreStillReportedAsEvidence(): void
    {
        $result = DatabaseCompatibilityGate::check( '11.9.0-MariaDB', 'mariadb.org binary distribution' );

        self::assertFalse( $result['supported'] );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MARIADB, $result['engine'] );
        self::assertSame( '11.9.0-MariaDB', $result['version'] );
    }

    /**
     * شواهدِ ناخوانا (کوئری ناموفق/فیلد غیررشته‌ای) → fail-closed با همان
     * موضعِ مهاجرت 0027: «هویت در دسترس نیست؛ از تغییرِ schema خودداری می‌شود».
     */
    public function testUnavailableEvidenceFailsClosed(): void
    {
        $result = DatabaseCompatibilityGate::unavailable_evidence();

        self::assertFalse( $result['supported'] );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_UNKNOWN, $result['engine'] );
        self::assertSame( '', $result['version'] );
        self::assertSame( 'database server identity is unavailable; refusing schema changes', $result['reason'] );
    }

    /**
     * پیامِ ردِ فعال‌سازی: موتور/نسخهٔ شناسایی‌شده + مجموعهٔ پذیرفته‌شده با
     * واژگانِ مهاجرت 0027 + عبارتِ صریحِ «هیچ‌چیز نصب/نوشته نشده».
     */
    public function testActivationRefusalMessageNamesTheEngineVersionAndAcceptedSet(): void
    {
        $message = DatabaseCompatibilityGate::activation_refusal_message(
            DatabaseCompatibilityGate::check( '11.9.0-MariaDB', 'mariadb.org binary distribution' )
        );

        self::assertStringContainsString( '11.9.0-MariaDB', $message );
        self::assertStringContainsString( DatabaseCompatibilityGate::ENGINE_MARIADB, $message );
        self::assertStringContainsString( DatabaseCompatibilityGate::ACCEPTED_SET_WORDING, $message );
        self::assertStringContainsString( 'no CPMS roles, database tables, options or scheduled events have been created', $message );
    }

    public function testActivationRefusalMessageForUnavailableEvidenceStillNamesTheAcceptedSet(): void
    {
        $message = DatabaseCompatibilityGate::activation_refusal_message( DatabaseCompatibilityGate::unavailable_evidence() );

        self::assertStringContainsString( 'database server identity is unavailable', $message );
        self::assertStringContainsString( DatabaseCompatibilityGate::ACCEPTED_SET_WORDING, $message );
    }

    /**
     * Approved exception: migration 0027 is shared and stays untouched.
     * Performs independent substring checks of the widened ACCEPTED_SET_WORDING
     * constant (MySQL 8, MariaDB 10.11.x, MariaDB 11.4.x, MariaDB 11.8.x);
     * it no longer asserts that migration 0027 contains the whole wording.
     */
    public function testAcceptedSetWordingNamesTheDecidedVersions(): void
    {
        $wording = DatabaseCompatibilityGate::ACCEPTED_SET_WORDING;
        self::assertStringContainsString( 'MySQL 8', $wording, 'wording=' . $wording );
        self::assertStringContainsString( 'MariaDB 10.11.x', $wording, 'wording=' . $wording );
        self::assertStringContainsString( 'MariaDB 11.4.x', $wording, 'wording=' . $wording );
        self::assertStringContainsString( 'MariaDB 11.8.x', $wording, 'wording=' . $wording );
    }

    /**
     * Verifies that migration 0027's source still names MySQL 8 and MariaDB 10.11.x.
     * Known limitation: migration 0027's own literal still lists only 11.4.13 for
     * MariaDB 11.4 and does not name 11.8; this test does not compare that part.
     */
    public function testMigration0027SourceStillNamesMysql8AndMariaDb1011(): void
    {
        $path   = dirname( __DIR__, 2 ) . '/src/Migrations/2026_10_13_0027_custom_role_archival.php';
        $source = (string) file_get_contents( $path );

        self::assertStringContainsString( 'MySQL 8', $source, 'missing needle in migration 0027: MySQL 8' );
        self::assertStringContainsString( 'MariaDB 10.11.x', $source, 'missing needle in migration 0027: MariaDB 10.11.x' );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function runtimeEvidenceMatrix(): array
    {
        return [
            'supported mysql 8.0'           => ['8.0.36', 'MySQL Community Server - GPL', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'supported mariadb 10.11'       => ['10.11.19-MariaDB-ubu2404', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'supported mariadb 11.4.13'     => ['11.4.13-MariaDB', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'supported 5.5.5-prefixed'      => ['5.5.5-10.11.2-MariaDB-log', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'supported mariadb 11.8.6'      => ['11.8.6-MariaDB', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'supported mariadb 11.4.12'     => ['11.4.12-MariaDB', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED],
            'unsupported mariadb 10.6.16'   => ['10.6.16-MariaDB', 'mariadb.org binary distribution', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED],
            'unsupported mysql 5.7'         => ['5.7.44', 'MySQL Community Server (GPL)', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED],
            'unsupported mysql 9.0'         => ['9.0.1', 'MySQL Community Server - GPL', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED],
            'unsupported sqlite'            => ['3.45.0', 'SQLite', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED],
            'unsupported postgresql'        => ['16.2', 'PostgreSQL', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED],
            'unreadable empty'              => ['', '', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE],
            'unreadable garbage'            => ['garbage', '', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE],
            'unreadable garbage mysql hint' => ['garbage', 'MySQL', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE],
            'unreadable maria without ver'  => ['MariaDB-custom', 'MariaDB', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE],
            'unreadable stripped comment'   => ['8.0.36', '', DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE],
        ];
    }

    /**
     * F2 — تفکیکِ دقیقِ «پشتیبانی‌شده» / «با شواهدِ خوانا پشتیبانی‌نشده» / «شواهدِ ناخوانا»
     * بدونِ بازکردنِ مجموعهٔ مجازِ فعال‌سازی یا مهاجرت 0027.
     *
     * @dataProvider runtimeEvidenceMatrix
     */
    public function testClassifyRuntimeEvidenceDistinguishesPositivelyUnsupportedFromUnreadable(
        string $version,
        string $comment,
        string $expected_status
    ): void {
        self::assertSame(
            $expected_status,
            DatabaseCompatibilityGate::classify_runtime_evidence( $version, $comment ),
            'runtime evidence classification mismatch for: ' . $version . ' / ' . $comment
        );

        $checked = DatabaseCompatibilityGate::check( $version, $comment );
        self::assertSame( $expected_status, $checked['runtime_evidence'] );

        if ( $expected_status !== DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED ) {
            self::assertFalse( $checked['supported'], 'activation check stays fail-closed on both unsupported and unreadable evidence' );
        }
    }

    public function testUnavailableEvidenceCarriesUnreadableRuntimeStatus(): void
    {
        $unavailable = DatabaseCompatibilityGate::unavailable_evidence();
        self::assertSame( DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE, $unavailable['runtime_evidence'] );
        self::assertFalse( $unavailable['supported'] );
    }

    public function testTestSeamGuardRejectsProductionContextsAndNonTestCallers(): void
    {
        $tests_root  = dirname( __DIR__, 2 ) . '/tests';
        $worker_file = $tests_root . '/bin/refused-activation-worker.php';
        $prod_file   = dirname( __DIR__, 2 ) . '/src/Bootstrap/App.php';

        // Never allowed on web SAPIs, even if test classes or paths were present.
        foreach ( [ 'fpm-fcgi', 'apache2handler', 'cgi-fcgi', 'litespeed' ] as $web_sapi ) {
            self::assertFalse(
                \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                    $web_sapi,
                    true,
                    self::class,
                    __FILE__,
                    $tests_root
                ),
                "web SAPI {$web_sapi} must never be allowed to use *_for_tests seams"
            );
        }

        // Never allowed on CLI when PHPUnit / WP test suite runtime is absent (e.g. wp-cli, bin/cpms).
        self::assertFalse(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                false,
                self::class,
                __FILE__,
                $tests_root
            )
        );

        // Never allowed when the caller is neither in ClinicCore\Tests\* nor under tests/.
        self::assertFalse(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                true,
                'ClinicCore\\Bootstrap\\App',
                $prod_file,
                $tests_root
            )
        );
        // Never allowed even if a file outside tests/ spoofs the ClinicCore\Tests\ namespace.
        self::assertFalse(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                true,
                'ClinicCore\\Tests\\SpoofedOutsideTestsDir',
                $prod_file,
                $tests_root
            )
        );
        // Never allowed when tests/ directory does not exist (packaged release zip).
        self::assertFalse(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                true,
                self::class,
                __FILE__,
                $tests_root . '-nonexistent-release-dir'
            )
        );

        // Allowed for genuine PHPUnit test classes and isolated workers inside tests/.
        self::assertTrue(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                true,
                self::class,
                __FILE__,
                $tests_root
            )
        );
        self::assertTrue(
            \ClinicCore\Bootstrap\App::can_use_test_seam_frame(
                'cli',
                true,
                null,
                $worker_file,
                $tests_root
            )
        );
    }

    public function testSetDbCompatibilityProbeForTestsRejectsNonTestCallerAtRuntime(): void
    {
        $rogue_script = tempnam( sys_get_temp_dir(), 'cpms-rogue-caller-' );
        self::assertIsString( $rogue_script );
        file_put_contents(
            $rogue_script,
            "<?php\nreturn static function (): void {\n"
            . "    \\ClinicCore\\Bootstrap\\App::set_db_compatibility_probe_for_tests( static fn (): array => [ 'supported' => true ] );\n"
            . "};\n"
        );

        try {
            /** @var \Closure():void $rogue_call */
            $rogue_call = require $rogue_script;
            $this->expectException( \LogicException::class );
            $rogue_call();
        } finally {
            @unlink( $rogue_script );
        }
    }

    public function testUbuntuDistroMysql8IsAcceptedAsMysql(): void
    {
        $result = DatabaseCompatibilityGate::check( '8.0.46-0ubuntu0.24.04.6', '(Ubuntu)' );

        self::assertTrue( $result['supported'], 'ubuntu distro mysql 8 must be accepted: 8.0.46-0ubuntu0.24.04.6' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MYSQL, $result['engine'], 'engine for: 8.0.46-0ubuntu0.24.04.6' );
        self::assertSame(
            DatabaseCompatibilityGate::ENGINE_MYSQL,
            DatabaseCompatibilityGate::engine( '8.0.46-0ubuntu0.24.04.6', '(Ubuntu)' ),
            'engine() for: 8.0.46-0ubuntu0.24.04.6'
        );
    }

    public function testUbuntuDistroMysql8SecondReleaseIsAcceptedAsMysql(): void
    {
        $result = DatabaseCompatibilityGate::check( '8.0.45-0ubuntu0.22.04.1', '(Ubuntu)' );

        self::assertTrue( $result['supported'], 'ubuntu distro mysql 8 must be accepted: 8.0.45-0ubuntu0.22.04.1' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MYSQL, $result['engine'], 'engine for: 8.0.45-0ubuntu0.22.04.1' );
    }

    public function testOfficialMysql8StaysAccepted(): void
    {
        $result = DatabaseCompatibilityGate::check( '8.0.43', 'MySQL Community Server - GPL' );

        self::assertTrue( $result['supported'], 'official mysql 8 must stay accepted: 8.0.43' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MYSQL, $result['engine'], 'engine for: 8.0.43' );
    }

    public function testUbuntuDistroMysql57StaysRefused(): void
    {
        $result = DatabaseCompatibilityGate::check( '5.7.44-0ubuntu0.18.04.1', '(Ubuntu)' );

        self::assertFalse( $result['supported'], 'ubuntu distro mysql 5.7 must stay refused: 5.7.44-0ubuntu0.18.04.1' );
        self::assertNull(
            DatabaseCompatibilityGate::engine( '5.7.44-0ubuntu0.18.04.1', '(Ubuntu)' ),
            'engine() for: 5.7.44-0ubuntu0.18.04.1'
        );
    }

    public function testUbuntuDistroMariaDbStaysOnMariaDbPath(): void
    {
        $result = DatabaseCompatibilityGate::check( '10.11.6-MariaDB-0ubuntu0.24.04.1', 'mariadb.org binary distribution' );

        self::assertTrue( $result['supported'], 'ubuntu distro mariadb 10.11 must be accepted: 10.11.6-MariaDB-0ubuntu0.24.04.1' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MARIADB, $result['engine'], 'engine for: 10.11.6-MariaDB-0ubuntu0.24.04.1' );
        self::assertSame(
            DatabaseCompatibilityGate::ENGINE_MARIADB,
            DatabaseCompatibilityGate::engine( '10.11.6-MariaDB-0ubuntu0.24.04.1', 'mariadb.org binary distribution' ),
            'engine() for: 10.11.6-MariaDB-0ubuntu0.24.04.1'
        );
    }

    public function testTidbStringStaysRefused(): void
    {
        $result = DatabaseCompatibilityGate::check( '8.0.11-TiDB-v7.1.0', '' );

        self::assertFalse( $result['supported'], 'tidb string must stay refused: 8.0.11-TiDB-v7.1.0' );
        self::assertNull(
            DatabaseCompatibilityGate::engine( '8.0.11-TiDB-v7.1.0', '' ),
            'engine() for: 8.0.11-TiDB-v7.1.0'
        );
        self::assertNull(
            DatabaseCompatibilityGate::engine( '8.0.11-TiDB-v7.1.0', 'TiDB Server (Apache License 2.0) Community Edition' ),
            'engine() for: 8.0.11-TiDB-v7.1.0 with a TiDB comment'
        );
    }

    public function testUbuntuAlternativeIsClosedWhenMariaDbMarkerIsPresent(): void
    {
        self::assertNull(
            DatabaseCompatibilityGate::engine( '8.0.36-0ubuntu0.22.04.1', 'mariadb.org binary distribution' ),
            'mariadb marker in the comment closes the ubuntu alternative'
        );
        self::assertNull(
            DatabaseCompatibilityGate::engine( '8.0.36-MariaDB-0ubuntu0.22.04.1', '(Ubuntu)' ),
            'mariadb marker in the version closes the ubuntu alternative'
        );
        self::assertNull(
            DatabaseCompatibilityGate::engine( '8.0.36-0debian0.12.1', '(Debian)' ),
            'a non-ubuntu distro tag stays unrecognised'
        );
    }

    public function testMariaDb114And118StayAccepted(): void
    {
        $result_114 = DatabaseCompatibilityGate::check( '11.4.13-MariaDB', 'mariadb.org binary distribution' );
        self::assertTrue( $result_114['supported'], 'mariadb 11.4 must stay accepted: 11.4.13-MariaDB' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MARIADB, $result_114['engine'], 'engine for: 11.4.13-MariaDB' );

        $result_118 = DatabaseCompatibilityGate::check( '11.8.6-MariaDB', 'mariadb.org binary distribution' );
        self::assertTrue( $result_118['supported'], 'mariadb 11.8 must stay accepted: 11.8.6-MariaDB' );
        self::assertSame( DatabaseCompatibilityGate::ENGINE_MARIADB, $result_118['engine'], 'engine for: 11.8.6-MariaDB' );
    }
}
