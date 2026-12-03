<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T6 — حذف فایل‌ها در حالت کامل (D5f) + ایمنی ریشهٔ F2.
 *
 * خودِ ریشهٔ خصوصیِ پیکربندی‌شده/پیش‌فرض هرگز حذف نمی‌شود و بیرون از آن چیزی
 * حذف نمی‌شود. فقط پوشه‌های per-clinic (نام = شناسهٔ درمانگاهِ خوانده‌شده از
 * پایگاه داده) و پوشه‌های بکاپ به نام شناسهٔ ثبت‌شده (الگوی ساخت + backup_id
 * مانیفست) حذف می‌شوند؛ هر هدف از DeletePathGuard عبور می‌کند. ورودی‌های
 * ناشناس/بیگانه می‌مانند و در files_kept گزارش می‌شوند. همهٔ پوشه‌ها در یک
 * پوشهٔ موقتِ همین تست ساخته می‌شوند و DDL فقط داخل withRealTables است.
 */
final class UninstallExecutorFilesTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $base = '';
    private string $unique = '';
    private string $optionPrefix = '';
    private string $tablePrefix = '';

    /** @var array<string, array<string, string>|null> */
    private array $savedSharedOptions = [];

    private function saveSharedOptions(): void
    {
        global $wpdb;
        foreach ([DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::LEGACY_WIPE_OPTION] as $name) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ), ARRAY_A);
            $this->savedSharedOptions[$name] = is_array($row) ? $row : null;
            delete_option($name);
        }
    }

    private function restoreSharedOptions(): void
    {
        global $wpdb;
        foreach ($this->savedSharedOptions as $name => $row) {
            delete_option($name);
            if ($row !== null) {
                $wpdb->insert($wpdb->options, [
                    'option_name' => $name,
                    'option_value' => $row['option_value'],
                    'autoload' => $row['autoload'],
                ]);
            }
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveSharedOptions();

        global $wpdb;

        $this->unique       = bin2hex(random_bytes(6));
        $this->optionPrefix = 'cpms_' . $this->unique . '_';
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
        $this->base         = sys_get_temp_dir() . '/cpms-files-' . $this->unique;

        mkdir($this->base, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->base);

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testPrivateRootSurvivesAndOnlyRecordedClinicAndBackupTargetsGo(): void
    {
        $root = $this->base . '/cpms-private';
        mkdir($root . '/clinic-files/7/ab', 0777, true);
        file_put_contents($root . '/clinic-files/7/ab/scan.pdf', 'phi');
        mkdir($root . '/clinic-files/999', 0777, true);
        file_put_contents($root . '/clinic-files/999/foreign.txt', 'foreign');
        $backupId = 'cpms-backup-20260101-120000-abcd1234';
        mkdir($root . '/cpms-backups/' . $backupId . '/storage', 0777, true);
        file_put_contents($root . '/cpms-backups/' . $backupId . '/db.sql', 'dump');
        file_put_contents($root . '/cpms-backups/' . $backupId . '/manifest.json', (string) json_encode(['backup_id' => $backupId]));
        mkdir($root . '/unknown-dir', 0777, true);
        file_put_contents($root . '/unknown-dir/keep.txt', 'keep');

        self::assertDirectoryExists($root, 'root fixture must exist');
        self::assertFileExists($root . '/clinic-files/7/ab/scan.pdf', 'clinic file fixture must exist');
        self::assertFileExists($root . '/clinic-files/999/foreign.txt', 'foreign clinic-dir fixture must exist');
        self::assertFileExists($root . '/cpms-backups/' . $backupId . '/db.sql', 'backup fixture must exist');
        self::assertFileExists($root . '/unknown-dir/keep.txt', 'unknown dir fixture must exist');

        $report = $this->runFullWithClinics([['path' => $root, 'kind' => 'private']], [7]);

        // F2: خودِ ریشهٔ خصوصی هرگز حذف نمی‌شود.
        self::assertDirectoryExists($root, 'the configured private root itself must survive');
        self::assertDirectoryDoesNotExist($root . '/clinic-files/7', 'the clinic-id dir named by the DB must be removed');
        self::assertFileDoesNotExist($root . '/clinic-files/7/ab/scan.pdf', 'clinic file must be removed');
        self::assertDirectoryDoesNotExist($root . '/cpms-backups/' . $backupId, 'the recorded backup dir must be removed');
        self::assertFileDoesNotExist($root . '/cpms-backups/' . $backupId . '/db.sql', 'the backup dump must be removed');
        // کنترل مثبتِ حذفِ بالا + ماندنِ ناشناخته‌ها.
        self::assertDirectoryExists($root . '/clinic-files/999', 'a clinic dir not named by a DB clinic id must stay');
        self::assertFileExists($root . '/clinic-files/999/foreign.txt', 'foreign content must stay');
        self::assertFileExists($root . '/unknown-dir/keep.txt', 'an unknown root entry must stay');
        self::assertSame(2, (int) $report['files'], 'removed target count actual: ' . var_export($report['files'], true));
        self::assertSame(0, (int) $report['roots_skipped'], 'roots skipped actual: ' . var_export($report['roots_skipped'], true));
        $kept = (array) $report['files_kept'];
        self::assertContains($root . '/clinic-files/999', $kept, 'kept list actual: ' . var_export($kept, true));
        self::assertContains($root . '/unknown-dir', $kept, 'kept list actual: ' . var_export($kept, true));
    }

    public function testCustomFilesAndBackupRootsOnlyLoseRecordedTargets(): void
    {
        $filesRoot  = $this->base . '/files-custom';
        $backupRoot = $this->base . '/backups-custom';
        mkdir($filesRoot . '/42', 0777, true);
        file_put_contents($filesRoot . '/42/x.pdf', 'phi');
        mkdir($filesRoot . '/manual', 0777, true);
        file_put_contents($filesRoot . '/manual/keep.txt', 'keep');
        $goodId     = 'cpms-backup-20260203-040506-aabbccdd';
        $mismatchId = 'cpms-backup-20260203-040507-aabbccde';
        mkdir($backupRoot . '/' . $goodId, 0777, true);
        file_put_contents($backupRoot . '/' . $goodId . '/manifest.json', (string) json_encode(['backup_id' => $goodId]));
        mkdir($backupRoot . '/' . $mismatchId, 0777, true);
        file_put_contents($backupRoot . '/' . $mismatchId . '/manifest.json', (string) json_encode(['backup_id' => 'cpms-backup-19990101-000000-00000000']));
        mkdir($backupRoot . '/foreign', 0777, true);
        file_put_contents($backupRoot . '/foreign/keep.txt', 'keep');

        self::assertFileExists($filesRoot . '/42/x.pdf', 'clinic file fixture must exist');
        self::assertFileExists($filesRoot . '/manual/keep.txt', 'manual dir fixture must exist');
        self::assertFileExists($backupRoot . '/' . $goodId . '/manifest.json', 'recorded backup fixture must exist');
        self::assertFileExists($backupRoot . '/' . $mismatchId . '/manifest.json', 'mismatched backup fixture must exist');
        self::assertFileExists($backupRoot . '/foreign/keep.txt', 'foreign backup fixture must exist');

        $report = $this->runFullWithClinics(
            [
                ['path' => $filesRoot, 'kind' => 'files'],
                ['path' => $backupRoot, 'kind' => 'backups'],
            ],
            [42]
        );

        self::assertDirectoryExists($filesRoot, 'a configured custom files root must survive');
        self::assertDirectoryDoesNotExist($filesRoot . '/42', 'the clinic-id dir under the custom files root must be removed');
        self::assertDirectoryExists($filesRoot . '/manual', 'a manual dir under the files root must stay');
        self::assertFileExists($filesRoot . '/manual/keep.txt', 'manual content must stay');
        self::assertDirectoryExists($backupRoot, 'a configured custom backups root must survive');
        self::assertDirectoryDoesNotExist($backupRoot . '/' . $goodId, 'the recorded backup dir must be removed');
        self::assertDirectoryExists($backupRoot . '/' . $mismatchId, 'a backup dir whose manifest id mismatches must stay');
        self::assertDirectoryExists($backupRoot . '/foreign', 'a foreign dir under the backups root must stay');
        self::assertFileExists($backupRoot . '/foreign/keep.txt', 'foreign backup content must stay');
        self::assertSame(2, (int) $report['files'], 'removed target count actual: ' . var_export($report['files'], true));
        $kept = (array) $report['files_kept'];
        self::assertContains($filesRoot . '/manual', $kept, 'kept list actual: ' . var_export($kept, true));
        self::assertContains($backupRoot . '/' . $mismatchId, $kept, 'kept list actual: ' . var_export($kept, true));
        self::assertContains($backupRoot . '/foreign', $kept, 'kept list actual: ' . var_export($kept, true));
    }

    public function testGuardedRootsAreSkippedAndTheirContentsSurvive(): void
    {
        $symlinkTarget = $this->base . '/symlink-target';
        mkdir($symlinkTarget, 0777, true);
        file_put_contents($symlinkTarget . '/phi.txt', 'phi');
        $symlink = $this->base . '/symlink-root';
        symlink($symlinkTarget, $symlink);

        self::assertTrue(is_link($symlink), 'symlink fixture must exist at ' . $symlink);
        self::assertTrue(is_dir(ABSPATH), 'ABSPATH must exist: ' . ABSPATH);

        $report = $this->runFullWithClinics(
            [
                ['path' => ABSPATH, 'kind' => 'private'],
                ['path' => $symlink, 'kind' => 'private'],
                ['path' => '', 'kind' => 'private'],
                ['path' => 'relative/dir', 'kind' => 'private'],
                ['path' => $this->base . '/../' . basename($this->base), 'kind' => 'private'],
            ],
            []
        );

        self::assertTrue(is_dir(ABSPATH), 'ABSPATH must still exist');
        self::assertFileExists($symlinkTarget . '/phi.txt', 'a symlinked root must not be followed');
        self::assertSame(4, (int) $report['roots_skipped'], 'guard rejections actual: ' . var_export($report['roots_skipped'], true) . ' (the empty-path root is dropped by collect_file_roots before the guard)');
        self::assertSame(0, (int) $report['files'], 'no root may be removed when each root is refused');
    }

    public function testSymlinkInsideRecordedClinicDirIsNotFollowed(): void
    {
        $root    = $this->base . '/cpms-private';
        $outside = $this->base . '/outside';
        mkdir($root . '/clinic-files/5', 0777, true);
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/keep.txt', 'keep');
        symlink($outside, $root . '/clinic-files/5/link-out');

        self::assertTrue(is_link($root . '/clinic-files/5/link-out'), 'inner symlink fixture must exist');
        self::assertFileExists($outside . '/keep.txt', 'outside fixture must exist');

        $report = $this->runFullWithClinics([['path' => $root, 'kind' => 'private']], [5]);

        self::assertDirectoryExists($root, 'the private root itself must survive');
        self::assertDirectoryDoesNotExist($root . '/clinic-files/5', 'the recorded clinic dir must be removed');
        self::assertFileExists($outside . '/keep.txt', 'a symlink target outside the root must survive');
        self::assertSame(1, (int) $report['files'], 'removed target count actual: ' . var_export($report['files'], true));
    }

    /**
     * @param list<array{path:string, kind:string}> $roots
     * @param list<int>                             $clinicIds
     *
     * @return array<string, mixed>
     */
    private function runFullWithClinics(array $roots, array $clinicIds): array
    {
        global $wpdb;

        return $this->withRealTables(function () use ($wpdb, $roots, $clinicIds): array {
            $clinics = $this->tablePrefix . 'clinics';
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $clinics . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'clinics table creation: ' . (string) $wpdb->last_error
            );

            try {
                foreach ($clinicIds as $clinicId) {
                    self::assertNotFalse(
                        $wpdb->query($wpdb->prepare('INSERT INTO `' . $clinics . '` (id) VALUES (%d)', $clinicId)),
                        'clinic id insert: ' . (string) $wpdb->last_error
                    );
                }

                update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

                return (new UninstallExecutor($wpdb, new DeleteModeStore(), [
                    'table_prefix'     => $this->tablePrefix,
                    'option_prefix'    => $this->optionPrefix,
                    'cron_prefix'      => 'cpms_un' . $this->unique . '_',
                    'file_roots'       => $roots,
                    'page_options'     => [],
                    'user_link_tables' => [],
                    'delete_users'     => false,
                    'role_names'       => [],
                    'cap_names'        => [],
                ]))->run();
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $clinics . '`');
            }
        });
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }

        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;
            if (is_link($child) || is_file($child)) {
                unlink($child);
                continue;
            }

            $this->removeTree($child);
        }

        rmdir($path);
    }
}
