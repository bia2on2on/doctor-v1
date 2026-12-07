<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Schema-head pins for the harness files that assert the newest migration id.
 *
 * The head id is derived from src/Migrations at run time; no migration id is
 * written down in this file, so a future head bump turns these cells red when
 * a pin file is left behind.
 */
final class SchemaHeadPinsTest extends TestCase
{
    /**
     * Derived head id: last migration file name, first 15 characters.
     */
    private static function derivedHead(): string
    {
        $files = glob(__DIR__ . '/../../src/Migrations/????_??_??_????_*.php');
        self::assertIsArray($files, 'migration glob must return an array');
        self::assertNotSame([], $files, 'src/Migrations must contain migration files');
        sort($files);

        return substr(basename((string) end($files)), 0, 15);
    }

    /**
     * Reached guard: the migration glob resolves to at least one id-shaped file
     * and the derived head parses as a migration id.
     * Fails without: an empty src/Migrations glob, or a last file name that is
     * not an id of the shape 0000_00_00_0000.
     */
    public function testNewestMigrationIsHead(): void
    {
        $files = glob(__DIR__ . '/../../src/Migrations/????_??_??_????_*.php');
        self::assertIsArray($files, 'migration glob must return an array');
        self::assertNotSame(
            [],
            $files,
            'clinic-practice-management/src/Migrations must contain migration files'
        );
        sort($files);
        $head = substr(basename((string) end($files)), 0, 15);
        self::assertMatchesRegularExpression(
            '/^\d{4}_\d{2}_\d{2}_\d{4}$/',
            $head,
            'the derived schema head must have the migration id shape'
        );
    }

    /**
     * Reached guard: upgrade-path-fixture.php assigns the derived head to
     * $expectedCandidateVersion (the schema the candidate must reach).
     * Fails without: the literal reverted to 2026_11_20_0032.
     */
    public function testUpgradePathFixturePinsHead(): void
    {
        $path = __DIR__ . '/../bin/upgrade-path-fixture.php';
        self::assertFileExists($path, 'clinic-practice-management/tests/bin/upgrade-path-fixture.php must exist');
        $src = (string) file_get_contents($path);
        self::assertStringContainsString(
            '$expectedCandidateVersion = \'' . self::derivedHead() . '\';',
            $src,
            'clinic-practice-management/tests/bin/upgrade-path-fixture.php must pin the derived schema head'
        );
    }

    /**
     * Reached guard: wp-activation-schema-proof.php expects the derived head in
     * the candidate stage, counts that migration's row, and echoes the head's
     * short form on both ACTIVATION_PROOF proof lines.
     * Fails without: the literal reverted to 2026_11_20_0032.
     */
    public function testActivationProofPinsHead(): void
    {
        $path = __DIR__ . '/../bin/wp-activation-schema-proof.php';
        self::assertFileExists($path, 'clinic-practice-management/tests/bin/wp-activation-schema-proof.php must exist');
        $src = (string) file_get_contents($path);
        $head = self::derivedHead();
        $short = substr($head, -4);
        $where = 'clinic-practice-management/tests/bin/wp-activation-schema-proof.php must pin the derived schema head';
        self::assertMatchesRegularExpression(
            '/\$expect\(\$schema === \'' . preg_quote($head, '/') . '\',/',
            $src,
            $where . ' (candidate expectation)'
        );
        self::assertMatchesRegularExpression(
            '/WHERE version = %s\',\s*\[\'' . preg_quote($head, '/') . '\'\]/',
            $src,
            $where . ' (migration row count)'
        );
        self::assertSame(
            2,
            substr_count($src, 'schema=' . $short),
            $where . ' (both ACTIVATION_PROOF echo lines)'
        );
    }

    /**
     * Reached guard: rwp-first-practice.py checks its schema precondition under
     * label precondition.schema_<short head> against the derived head value.
     * Fails without: the literal reverted to 2026_10_31_0031.
     */
    public function testFirstPracticeHarnessPinsHead(): void
    {
        $path = __DIR__ . '/../../bin/rwp-first-practice.py';
        self::assertFileExists($path, 'clinic-practice-management/bin/rwp-first-practice.py must exist');
        $src = (string) file_get_contents($path);
        $head = self::derivedHead();
        self::assertStringContainsString(
            'check("precondition.schema_' . substr($head, -4) . '", baseline.get("schema") == "' . $head . '"',
            $src,
            'clinic-practice-management/bin/rwp-first-practice.py must pin the derived schema head'
        );
    }

    /**
     * Reached guard: tests/disposable-site/wp-cli/provision.php requires
     * currentVersion() to equal the derived head in the comparison and names
     * the derived head in the SCHEMA_VERSION failure message.
     * Fails without: the literal reverted to 2026_10_31_0031.
     */
    public function testDisposableProvisionPinsHead(): void
    {
        $path = __DIR__ . '/../../../tests/disposable-site/wp-cli/provision.php';
        self::assertFileExists($path, 'tests/disposable-site/wp-cli/provision.php must exist');
        $src = (string) file_get_contents($path);
        $head = self::derivedHead();
        self::assertStringContainsString(
            'currentVersion() !== \'' . $head . '\'',
            $src,
            'tests/disposable-site/wp-cli/provision.php must require the derived schema head'
        );
        self::assertStringContainsString(
            'migration set through ' . $head . ' is required',
            $src,
            'tests/disposable-site/wp-cli/provision.php failure message must name the derived schema head'
        );
    }
}
