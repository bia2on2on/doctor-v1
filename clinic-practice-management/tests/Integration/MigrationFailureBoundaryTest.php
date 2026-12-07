<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate;
use ClinicCore\Migrations\MigrationRunner;
use RuntimeException;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

final class MigrationFailureBoundaryTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const MIGRATION_VERSION = '2099_01_01_9999';

    private const FAILURE_EVENT = 'CPMS_MIGRATION_FAILURE';

    private const LEAK_MARKER = 'LEAKMARKER-q7x2';

    private string $migrationDir;

    private ?string $recoveryDir = null;

    private int $logWatermark = 0;

    private MigrationRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        App::set_migrations_for_tests(null);
        App::reset_database_compatibility_state_for_tests();
        App::reset_migration_failure_state_for_tests();
        delete_transient('cpms_migrate_lock');
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        App::set_db_compatibility_probe_for_tests(
            static fn (): array => DatabaseCompatibilityGate::check(
                '8.0.36',
                'MySQL Community Server - GPL'
            )
        );
        $this->logWatermark = (int) App::db()->fetchValue(
            'SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_operational_logs')
        );
        $this->migrationDir = sys_get_temp_dir()
            . '/cpms-migration-boundary-'
            . bin2hex(random_bytes(6));
        mkdir($this->migrationDir, 0700, true);
        $this->writeMigration(true);
        $this->runner = new MigrationRunner(App::db(), App::op(), $this->migrationDir);
        App::set_migrations_for_tests($this->runner);
    }

    protected function tearDown(): void
    {
        try {
            App::set_migrations_for_tests(null);
            App::reset_database_compatibility_state_for_tests();
            App::reset_migration_failure_state_for_tests();
            delete_transient('cpms_migrate_lock');
            $this->withRealTables(function (): void {
                App::db()->query(
                    'DELETE FROM ' . App::db()->table('cpms_schema_migrations')
                        . ' WHERE version = %s',
                    [self::MIGRATION_VERSION]
                );
                App::db()->query(
                    'DELETE FROM ' . App::db()->table('cpms_operational_logs')
                        . ' WHERE id > %d AND message = %s',
                    [$this->logWatermark, self::FAILURE_EVENT]
                );
                App::migrations()->migrate();
            });
        } finally {
            foreach ([$this->migrationDir, $this->recoveryDir] as $directory) {
                if ($directory === null) {
                    continue;
                }
                foreach (glob($directory . '/*.php') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($directory);
            }
            wp_set_current_user(0);
            parent::tearDown();
        }
    }

    /**
     * Reached guard: ensureMigrated catches the runner exception and releases its lock.
     * Fails without: the caught migration-failure boundary in ensureMigrated.
     */
    public function testFailedMigrationDoesNotFatalEnsureMigrated(): void
    {
        $before = $this->runner->applied();

        $this->withRealTables(function (): void {
            $this->invokeEnsureMigrated();
        });

        self::assertSame(
            $before,
            $this->runner->applied(),
            'the failed migration leaves the schema ledger unchanged'
        );
        self::assertFalse(
            (bool) get_transient('cpms_migrate_lock'),
            'the request lock is released after the failure'
        );
    }

    /**
     * Reached guard: two failed calls retain one row, class metadata and no fixture text.
     * Fails without: prior reporting stored exception text, so the marker assertion fails.
     */
    public function testFailureLogsOncePerWindowAndShowsNotice(): void
    {
        $this->withRealTables(function (): void {
            $this->invokeEnsureMigrated();
            $requestGuard = new \ReflectionProperty(App::class, 'migration_failure_reported');
            $requestGuard->setAccessible(true);
            self::assertTrue($requestGuard->getValue(), 'the request log guard is set after the first failure');
            $requestGuard->setValue(null, false);
            $this->invokeEnsureMigrated();
        });

        $count = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs')
                . ' WHERE id > %d AND message = %s',
            [$this->logWatermark, self::FAILURE_EVENT]
        );
        self::assertSame(1, $count, 'two failures in one throttle window add one operational row');
        $stored = App::db()->fetchRow(
            'SELECT message, context_json FROM ' . App::db()->table('cpms_operational_logs')
                . ' WHERE id > %d AND message = %s ORDER BY id DESC LIMIT 1',
            [$this->logWatermark, self::FAILURE_EVENT]
        );
        self::assertIsArray($stored);
        $storedMessage = (string) ($stored['message'] ?? '');
        $storedContext = (string) ($stored['context_json'] ?? '');
        self::assertStringContainsString(RuntimeException::class, $storedContext);
        self::assertStringNotContainsString(self::LEAK_MARKER, $storedMessage);
        self::assertStringNotContainsString(self::LEAK_MARKER, $storedContext);
        $notice = get_transient('cpms_migration_failure_notice');
        self::assertIsArray($notice);
        self::assertSame(RuntimeException::class, $notice['exception_class'] ?? null);

        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);
        ob_start();
        App::render_migration_failure_notice();
        $html = (string) ob_get_clean();
        self::assertStringContainsString('notice-error', $html);
        self::assertStringContainsString('ادامه می‌دهد', $html);
    }

    /**
     * Reached guard: the success branch clears a stored failure notice after migration applies.
     * Fails without: clearing the notice on successful migration.
     */
    public function testSuccessClearsNoticeAndApplies(): void
    {
        $this->withRealTables(function (): void {
            $this->invokeEnsureMigrated();
        });
        self::assertIsArray(get_transient('cpms_migration_failure_notice'));

        $this->recoveryDir = sys_get_temp_dir()
            . '/cpms-migration-recovery-'
            . bin2hex(random_bytes(6));
        mkdir($this->recoveryDir, 0700, true);
        $this->writeMigration(false, $this->recoveryDir);
        $this->runner = new MigrationRunner(App::db(), App::op(), $this->recoveryDir);
        App::set_migrations_for_tests($this->runner);
        $this->withRealTables(function (): void {
            $this->invokeEnsureMigrated();
        });

        self::assertContains(self::MIGRATION_VERSION, $this->runner->applied());
        self::assertFalse(get_transient('cpms_migration_failure_notice'));
    }

    /**
     * Reached guard: MigrationRunner propagates an exception from a pending migration.
     * Fails without: the runner's fail-loud transaction boundary.
     */
    public function testRunnerStillFailsLoud(): void
    {
        $thrown = false;
        $this->withRealTables(function () use (&$thrown): void {
            try {
                $this->runner->migrate();
            } catch (RuntimeException $exception) {
                $thrown = true;
            }
        });

        self::assertTrue($thrown, 'a direct runner call propagates the migration exception');
        self::assertNotContains(self::MIGRATION_VERSION, $this->runner->applied());
    }

    private function invokeEnsureMigrated(): void
    {
        $method = new \ReflectionMethod(App::class, 'ensureMigrated');
        $method->setAccessible(true);
        $method->invoke(null);
    }

    private function writeMigration(bool $fail, ?string $directory = null): void
    {
        $failure = "throw new RuntimeException('" . self::LEAK_MARKER . " Migration "
            . self::MIGRATION_VERSION
            . " fixture failure.');";
        $up = $fail
            ? 'static function (CpmsDb $db): void { ' . $failure . ' }'
            : 'static function (CpmsDb $db): void {}';
        $source = <<<'PHP'
<?php
declare(strict_types=1);
use ClinicCore\Infrastructure\Db\CpmsDb;
return [
    'version' => '__VERSION__',
    'description' => 'Migration boundary fixture',
    'up' => __UP__,
    'down' => static function (CpmsDb $db): void {},
];
PHP;
        $source = str_replace(
            ['__VERSION__', '__UP__'],
            [self::MIGRATION_VERSION, $up],
            $source
        );
        $directory = $directory ?? $this->migrationDir;
        file_put_contents(
            $directory . '/' . self::MIGRATION_VERSION . '_boundary_fixture.php',
            $source
        );
    }
}
