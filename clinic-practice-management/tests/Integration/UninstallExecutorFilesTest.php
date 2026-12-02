<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T6 — حذف فایل‌ها در حالت کامل (D5f): ریشهٔ پیش‌فرض یک‌جا حذف می‌شود، ریشهٔ
 * سفارشیِ ادمین فقط زیرشاخه‌های شناخته‌شده را از دست می‌دهد، و ریشه‌های رد‌شده
 * توسط دروازهٔ مسیر دست‌نخورده می‌مانند. همهٔ پوشه‌ها در یک پوشهٔ موقتِ همین
 * تست ساخته می‌شوند.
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
        foreach ([DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::OPTION_ARMED, DeleteModeResolver::LEGACY_WIPE_OPTION] as $name) {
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

    public function testDefaultRootIsRemovedWholesale(): void
    {
        $root = $this->base . '/cpms-private';
        mkdir($root . '/clinic-files/2026', 0777, true);
        file_put_contents($root . '/clinic-files/2026/scan.pdf', 'phi');
        mkdir($root . '/cpms-backups', 0777, true);
        file_put_contents($root . '/cpms-backups/db-1.sql', 'dump');

        self::assertFileExists($root . '/clinic-files/2026/scan.pdf', 'fixture file must exist before the run');

        $report = $this->runFull([['path' => $root, 'wholesale' => true]]);

        self::assertDirectoryDoesNotExist($root, 'the plugin-owned default root must be removed');
        self::assertFileDoesNotExist($root . '/clinic-files/2026/scan.pdf', 'private file must be removed');
        self::assertGreaterThanOrEqual(1, (int) $report['files'], 'removed root count');
        self::assertSame(0, (int) $report['roots_skipped'], 'no root must be skipped here');
    }

    public function testCustomRootKeepsTheRootAndRemovesKnownSubdirectoriesOnly(): void
    {
        $root = $this->base . '/custom-storage';
        mkdir($root . '/clinic-files', 0777, true);
        mkdir($root . '/cpms-backups', 0777, true);
        mkdir($root . '/admin-not-ours', 0777, true);
        file_put_contents($root . '/clinic-files/a.txt', 'phi');
        file_put_contents($root . '/cpms-backups/b.sql', 'dump');
        file_put_contents($root . '/admin-not-ours/keep.txt', 'keep');

        self::assertFileExists($root . '/admin-not-ours/keep.txt', 'fixture file must exist before the run');

        $report = $this->runFull([['path' => $root, 'wholesale' => false]]);

        self::assertDirectoryExists($root, 'a configured custom root must survive');
        self::assertDirectoryDoesNotExist($root . '/clinic-files', 'known subdirectory clinic-files must be removed');
        self::assertDirectoryDoesNotExist($root . '/cpms-backups', 'known subdirectory cpms-backups must be removed');
        self::assertFileExists($root . '/admin-not-ours/keep.txt', 'a directory the plugin did not create must survive');
        self::assertGreaterThanOrEqual(2, (int) $report['files'], 'removed subdirectory count');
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

        $report = $this->runFull([
            ['path' => ABSPATH, 'wholesale' => true],
            ['path' => $symlink, 'wholesale' => true],
            ['path' => '', 'wholesale' => true],
            ['path' => 'relative/dir', 'wholesale' => true],
            ['path' => $this->base . '/../' . basename($this->base), 'wholesale' => true],
        ]);

        self::assertTrue(is_dir(ABSPATH), 'ABSPATH must still exist');
        self::assertFileExists($symlinkTarget . '/phi.txt', 'a symlinked root must not be followed');
        self::assertGreaterThanOrEqual(5, (int) $report['roots_skipped'], 'skipped root count');
        self::assertSame(0, (int) $report['files'], 'no root may be removed when each root is refused');
    }

    public function testSymlinksInsideARemovedRootAreNotFollowed(): void
    {
        $root = $this->base . '/cpms-private';
        $outside = $this->base . '/outside';
        mkdir($root, 0777, true);
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/keep.txt', 'keep');
        symlink($outside, $root . '/link-out');

        self::assertTrue(is_link($root . '/link-out'), 'inner symlink fixture must exist');

        $this->runFull([['path' => $root, 'wholesale' => true]]);

        self::assertDirectoryDoesNotExist($root, 'the wholesale root must be removed');
        self::assertFileExists($outside . '/keep.txt', 'a symlink target outside the root must survive');
    }

    /**
     * @param list<array{path:string, wholesale:bool}> $roots
     *
     * @return array<string, mixed>
     */
    private function runFull(array $roots): array
    {
        global $wpdb;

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
