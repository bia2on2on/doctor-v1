<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T3 — تطابق دقیق فیلتر جدول (وارثِ PR #34: زیرخط در LIKE باید escape شود).
 *
 * همهٔ DDLها — ساختِ شبکه‌های ساختگی، اجرا، و حذف — داخل یک پنجرهٔ
 * `withRealTables()` هستند؛ هیچ جدول واقعیِ نصب لمس نمی‌شود.
 */
final class UninstallExecutorTablesTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $tablePrefix = '';
    private string $optionPrefix = '';
    private string $cronPrefix = '';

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
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
        $this->optionPrefix = 'cpms_' . $this->unique . '_';
        $this->cronPrefix   = 'cpms_un' . $this->unique . '_';
    }

    protected function tearDown(): void
    {

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testOnlySyntheticCpmsTablesDropAndForeignKeyChecksAreRestored(): void
    {
        global $wpdb;

        $parent = $this->tablePrefix . 'aafk_parent';
        $child = $this->tablePrefix . 'zzfk_child';
        $plain = $this->tablePrefix . 'plain';
        $underscoreLookalike = $wpdb->prefix . 'un' . $this->unique . 'Xcpms_lookalike';
        $stemLookalike = $wpdb->prefix . 'un' . $this->unique . '_cpmsx';

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $outcome = $this->withRealTables(function () use (
            $wpdb,
            $parent,
            $child,
            $plain,
            $underscoreLookalike,
            $stemLookalike
        ): array {
            $ddl = [
                'CREATE TABLE `' . $parent . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB',
                'CREATE TABLE `' . $child . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL, '
                    . 'KEY idx_parent (parent_id), CONSTRAINT fk_' . $this->unique . ' FOREIGN KEY (parent_id) REFERENCES `' . $parent . '` (id)) ENGINE=InnoDB',
                'CREATE TABLE `' . $plain . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB',
                'CREATE TABLE `' . $underscoreLookalike . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB',
                'CREATE TABLE `' . $stemLookalike . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB',
            ];

            try {
                foreach ($ddl as $statement) {
                    self::assertNotFalse($wpdb->query($statement), 'DDL failed: ' . (string) $wpdb->last_error);
                }

                // پیش‌شرط: هر پنج جدول واقعاً ساخته شده‌اند.
                foreach ([$parent, $child, $plain, $underscoreLookalike, $stemLookalike] as $name) {
                    $exists = $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $name
                    ));
                    self::assertSame(1, (int) $exists, 'fixture table ' . $name . ' must exist before the run');
                }

                // پیش‌شرط: FK واقعاً فعال است و ترتیبِ نام‌ها والد را اول می‌آورد.
                self::assertSame('1', (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'), 'FK checks before');

                $executor = new UninstallExecutor($wpdb, new DeleteModeStore(), [
                    'table_prefix'     => $this->tablePrefix,
                    'option_prefix'    => $this->optionPrefix,
                    'cron_prefix'      => $this->cronPrefix,
                    'file_roots'       => [],
                    'page_options'     => [],
                    'user_link_tables' => [],
                    'delete_users'     => false,
                    'role_names'       => [],
                    'cap_names'        => [],
                ]);

                $report = $executor->run();

                $remaining = [];
                foreach ([$parent, $child, $plain] as $name) {
                    $remaining[$name] = (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $name
                    ));
                }

                $lookalikes = [];
                foreach ([$underscoreLookalike, $stemLookalike] as $name) {
                    $lookalikes[$name] = (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $name
                    ));
                }

                return [
                    'report'      => $report,
                    'remaining'   => $remaining,
                    'lookalikes'  => $lookalikes,
                    'fk_after'    => (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'),
                ];
            } finally {
                foreach ([$child, $parent, $plain, $underscoreLookalike, $stemLookalike] as $name) {
                    $wpdb->query('DROP TABLE IF EXISTS `' . $name . '`');
                }
            }
        });

        self::assertSame(DeleteModeResolver::MODE_FULL, $outcome['report']['mode'], 'reported mode');
        self::assertGreaterThanOrEqual(3, (int) $outcome['report']['tables'], 'dropped table count');
        self::assertSame(
            [],
            $outcome['report']['errors'],
            'the FK-linked drop must not raise an error: ' . var_export($outcome['report']['errors'], true)
        );
        foreach ($outcome['remaining'] as $name => $count) {
            self::assertSame(0, $count, 'synthetic table ' . $name . ' must be dropped');
        }
        foreach ($outcome['lookalikes'] as $name => $count) {
            self::assertSame(1, $count, 'look-alike table ' . $name . ' must survive');
        }
        self::assertSame('1', $outcome['fk_after'], 'FOREIGN_KEY_CHECKS must be restored to its previous value');
    }
}
