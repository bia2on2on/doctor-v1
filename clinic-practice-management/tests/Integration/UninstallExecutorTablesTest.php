<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use ClinicCore\Infrastructure\Db\CpmsDb;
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

    /** @var list<string> */
    private array $registryTables = [];

    /** سقفِ ۶۴ نویسه‌ایِ نامِ جدول در MySQL/MariaDB. */
    private const MAX_TABLE_NAME_LENGTH = 64;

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
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
        $this->optionPrefix = 'cpms_' . $this->unique . '_';
        $this->cronPrefix   = 'cpms_un' . $this->unique . '_';

        // G1: جدول‌های رجیستریِ خودِ افزونه (فهرستِ خوانده‌شده از Migrations)
        // با همان پیشوندِ تزریق‌شده ساخته می‌شوند تا «در فهرست + موجود»
        // واقعاً صدق کند؛ حذفشان در finallyِ هر test.
        $registry = self::registryTableNames();
        $this->registryTables = $registry;
    }

    /**
     * نام فیزیکی از نگاشتِ production. رشته در آزمون بازسازی نمی‌شود؛ همان
     * متدِ UninstallExecutor::registry_table_name() روی نمونه‌ای با همان
     * پیشوندِ تزریق‌شده صدا زده می‌شود.
     */
    private function registryName(string $suffix): string
    {
        global $wpdb;

        $probe = new UninstallExecutor($wpdb, new DeleteModeStore(), ['table_prefix' => $this->tablePrefix]);

        return $probe->registry_table_name($suffix);
    }

    /**
     * @return list<string>
     */
    private function registryTableNames(): array
    {
        $names = [];
        foreach (DeleteTargets::KNOWN_TABLE_SUFFIXES as $suffix) {
            $name = $this->registryName($suffix);
            // نامِ بلندتر از سقفِ MySQL ساخته نمی‌شود؛ CREATE TABLE آن خطا
            // می‌دهد و طولِ نام در پیامِ خطا چاپ می‌شود.
            if (strlen($name) > self::MAX_TABLE_NAME_LENGTH) {
                continue;
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * ساختِ جدول‌های رجیستری داخل پنجرهٔ withRealTables (DDL هرگز بیرون نیست).
     */
    private function createRegistryTables(): void
    {
        global $wpdb;

        foreach ($this->registryTables as $name) {
            $length = strlen($name);
            self::assertLessThanOrEqual(
                self::MAX_TABLE_NAME_LENGTH,
                $length,
                'registry table name must fit the MySQL limit, name ' . $name . ' length ' . $length
            );

            self::assertNotFalse(
                $wpdb->query('CREATE TABLE IF NOT EXISTS `' . $name . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'registry table creation ' . $name . ' length ' . $length . ': ' . (string) $wpdb->last_error
            );

            self::assertSame(
                1,
                (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $name
                )),
                'registry table ' . $name . ' must exist before the act'
            );
        }
    }

    private function dropRegistryTables(): void
    {
        global $wpdb;

        foreach ($this->registryTables as $name) {
            $wpdb->query('DROP TABLE IF EXISTS `' . $name . '`');
        }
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

                // G1: جدول‌های رجیستریِ خودِ افزونه (فقط اینها DROP می‌شوند).
                $this->createRegistryTables();
                $registered = $this->registryName(DeleteTargets::KNOWN_TABLE_SUFFIXES[0]);
                self::assertSame(
                    1,
                    (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $registered
                    )),
                    'registered table fixture ' . $registered . ' must exist before the run'
                );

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

                $registered_after = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $registered
                ));

                return [
                    'report'      => $report,
                    'remaining'   => $remaining,
                    'lookalikes'  => $lookalikes,
                    'registered_after' => $registered_after,
                    'fk_after'    => (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'),
                ];
            } finally {
                foreach ([$child, $parent, $plain, $underscoreLookalike, $stemLookalike] as $name) {
                    $wpdb->query('DROP TABLE IF EXISTS `' . $name . '`');
                }
                $this->dropRegistryTables();
            }
        });

        self::assertSame(DeleteModeResolver::MODE_FULL, $outcome['report']['mode'], 'reported mode');
        self::assertGreaterThanOrEqual(3, (int) $outcome['report']['tables'], 'dropped table count');
        self::assertSame(
            count($this->registryTables),
            (int) $outcome['report']['tables'],
            'every created registry table must drop, actual: ' . var_export($outcome['report']['tables'], true)
        );
        self::assertSame(
            [],
            $outcome['report']['errors'],
            'the FK-linked drop must not raise an error: ' . var_export($outcome['report']['errors'], true)
        );
        foreach ($outcome['remaining'] as $name => $count) {
            self::assertSame(1, $count, 'synthetic table ' . $name . ' is not in the plugin registry and must survive');
            self::assertContains(
                $name,
                (array) $outcome['report']['tables_left_behind'],
                'a surviving prefixed table must be listed as left behind, actual: '
                    . var_export($outcome['report']['tables_left_behind'], true)
            );
        }
        foreach ($outcome['lookalikes'] as $name => $count) {
            self::assertSame(1, $count, 'look-alike table ' . $name . ' must survive');
            self::assertNotContains(
                $name,
                (array) $outcome['report']['tables_left_behind'],
                'a look-alike outside the injected prefix must not be listed, actual: '
                    . var_export($outcome['report']['tables_left_behind'], true)
            );
        }
        self::assertSame(0, $outcome['registered_after'], 'registered table must be dropped: ' . var_export($outcome['registered_after'], true));
        self::assertSame('1', $outcome['fk_after'], 'FOREIGN_KEY_CHECKS must be restored to its previous value');
    }

    public function testForeignTableWithPluginPrefixSurvivesAndIsListed(): void
    {
        global $wpdb;

        $foreign = $this->tablePrefix . 'foreign_table';
        $registered = $this->registryName(DeleteTargets::KNOWN_TABLE_SUFFIXES[1]);

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $outcome = $this->withRealTables(function () use ($wpdb, $foreign, $registered): array {
            try {
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $foreign . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'foreign table creation: ' . (string) $wpdb->last_error
                );
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $registered . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'registered table creation: ' . (string) $wpdb->last_error
                );

                // پیش‌شرط fixture.
                foreach ([$foreign, $registered] as $name) {
                    self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $name
                    )), 'fixture table ' . $name . ' must exist before the run');
                }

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

                return [
                    'report'   => $report,
                    'foreign_after' => (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $foreign
                    )),
                    'registered_after' => (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $registered
                    )),
                ];
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $foreign . '`');
                $wpdb->query('DROP TABLE IF EXISTS `' . $registered . '`');
            }
        });

        self::assertSame(
            1,
            $outcome['foreign_after'],
            'foreign table ' . $foreign . ' must survive, actual: ' . var_export($outcome['foreign_after'], true)
        );
        self::assertSame(
            0,
            $outcome['registered_after'],
            'registered table must be dropped, actual: ' . var_export($outcome['registered_after'], true)
        );
        self::assertContains(
            $foreign,
            (array) $outcome['report']['tables_left_behind'],
            'left-behind list actual: ' . var_export($outcome['report']['tables_left_behind'], true)
        );
    }

    public function testForeignKeyChecksAreDisabledAndRestoredWhenTheInitialValueIsZero(): void
    {
        global $wpdb;

        $registered = $this->registryName(DeleteTargets::KNOWN_TABLE_SUFFIXES[2]);

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $outcome = $this->withRealTables(function () use ($wpdb, $registered): array {
            try {
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $registered . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'registered table creation: ' . (string) $wpdb->last_error
                );
                self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $registered
                )), 'registered fixture must exist before the run');

                // حالت اولیهٔ FK: خاموش.
                self::assertNotFalse($wpdb->query('SET FOREIGN_KEY_CHECKS=0'), 'disabling FK checks: ' . (string) $wpdb->last_error);
                self::assertSame('0', (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'), 'FK checks before must be 0');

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

                return [
                    'report'  => $report,
                    'fk_after' => (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'),
                ];
            } finally {
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                $wpdb->query('DROP TABLE IF EXISTS `' . $registered . '`');
            }
        });

        self::assertSame(1, (int) $outcome['report']['tables'], 'registered table must drop: ' . var_export($outcome['report']['tables'], true));
        self::assertSame('0', $outcome['fk_after'], 'FK checks must be restored to their initial value 0, actual: ' . var_export($outcome['fk_after'], true));
    }

    public function testForeignKeyChecksAreRestoredEvenWhenTheDropStepThrows(): void
    {
        global $wpdb;

        $child = $this->tablePrefix . 'aafk_child';
        $registered = $this->registryName(DeleteTargets::KNOWN_TABLE_SUFFIXES[3]);
        $parent = $this->tablePrefix . 'zzfk_parent';

        // مسیرِ خطا: گامِ حذفِ جدول با پرتابِ عمدی شکست می‌خورد. چون
        // UninstallExecutor final است (خط ۲۴)، شکاف با فیلترِ `query` ساخته
        // می‌شود. این فیلتر تنها یک آرگومان می‌گیرد (class-wpdb.php:2230؛
        // class-wp-hook.php:352-353)، پس ناسازگاریِ تعدادِ پارامترها
        // ArgumentCountError می‌دهد و کلِ گام را از guard() بیرون می‌برد.
        $throwing = static function ($query) {
            if (is_string($query) && str_contains($query, 'DROP')) {
                throw new \RuntimeException('forced drop failure');
            }

            return $query;
        };

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $outcome = $this->withRealTables(function () use ($wpdb, $child, $parent, $registered, $throwing): array {
            try {
                // جدول‌های والد/فرزند نگه داشته می‌شوند تا ثابت شود مسیرِ خطا
                // از finally بی‌بازگشتِ FK عبور نمی‌کند.
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $parent . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'parent table creation: ' . (string) $wpdb->last_error
                );
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $child . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL, '
                        . 'CONSTRAINT fk_' . $this->unique . ' FOREIGN KEY (parent_id) REFERENCES `' . $parent . '` (id)) ENGINE=InnoDB'),
                    'child table creation: ' . (string) $wpdb->last_error
                );

                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $registered . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'registered table creation: ' . (string) $wpdb->last_error
                );

                // پیش‌شرط fixtureها.
                foreach ([$parent, $child, $registered] as $name) {
                    self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                        $name
                    )), 'fixture table ' . $name . ' must exist before the run');
                }

                self::assertSame('1', (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'), 'FK checks before must be 1');

                add_filter('query', $throwing, 10, 1);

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

                // وجودِ جدول باید داخل همین پنجرهٔ DDL سنجیده شود؛ بلوکِ
                // finally آن را پیش از هر سنجهٔ بیرونی DROP می‌کند.
                $registered_still = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $registered
                ));

                return [
                    'report'           => $report,
                    'fk_after'         => (string) $wpdb->get_var('SELECT @@SESSION.foreign_key_checks'),
                    'registered_still' => $registered_still,
                ];
            } finally {
                remove_filter('query', $throwing, 10);
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1');
                $wpdb->query('DROP TABLE IF EXISTS `' . $child . '`');
                $wpdb->query('DROP TABLE IF EXISTS `' . $parent . '`');
                $wpdb->query('DROP TABLE IF EXISTS `' . $registered . '`');
            }
        });

        // مسیر خطا: DROP والد با FK=1 شکست می‌خورد، FK برمی‌گردد و خطا ثبت می‌شود.
        self::assertNotEmpty(
            (array) $outcome['report']['errors'],
            'the failing drop must be listed, errors actual: ' . var_export($outcome['report']['errors'], true)
        );
        self::assertSame(
            0,
            (int) $outcome['report']['tables'],
            'the DROP never executed because the filter threw first, actual: ' . var_export($outcome['report']['tables'], true)
        );
        self::assertSame(
            1,
            (int) $outcome['registered_still'],
            'the registered table must still exist after the failed step, actual: ' . var_export($outcome['registered_still'], true)
        );
        self::assertSame('1', $outcome['fk_after'], 'FK checks must be restored to 1 even on the exception path, actual: ' . var_export($outcome['fk_after'], true));
    }

    public function testForcedStepFailureIsListedAndLaterStepsStillRun(): void
    {
        // G7(g)/F5: throw عمدی در گامِ حذفِ جدول‌ها از طریق فیلترِ `query`
        // (روی هر DROP throw می‌کند) — بدون زیرکلاس، چون UninstallExecutor
        // final است. خطا در errors ثبت می‌شود و گام‌های بعدی
        // (options/roles/cron) واقعاً اجرا می‌شوند (سازوکار guard()).
        global $wpdb;

        $option = 'cpms_backup_enabled';
        $saved = get_option($option, null);
        update_option($option, 'v-' . $this->unique, false);
        self::assertSame('v-' . $this->unique, get_option($option, null), 'option fixture actual: ' . var_export(get_option($option, null), true));

        $recurring = $this->cronPrefix . 'forced_tick';
        wp_schedule_single_event(time() + 3600, $recurring, [['job_id' => 11]]);
        self::assertNotFalse(wp_next_scheduled($recurring, [['job_id' => 11]]), 'cron fixture must exist');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $registered = $this->registryName(DeleteTargets::KNOWN_TABLE_SUFFIXES[4]);

        $outcome = $this->withRealTables(function () use ($wpdb, $registered): array {
            try {
                self::assertNotFalse(
                    $wpdb->query('CREATE TABLE `' . $registered . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                    'registered table creation: ' . (string) $wpdb->last_error
                );
                self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $registered
                )), 'registered fixture must exist before the run');

                // فیلترِ `query` یک آرگومان می‌گیرد (class-wpdb.php:2230؛
                // class-wp-hook.php:352-353)، پس دو پارامترِ واجب درست نیست.
                $throwing = static function ($query) {
                    if (is_string($query) && str_contains($query, 'DROP')) {
                        throw new \RuntimeException('forced tables step failure');
                    }

                    return $query;
                };
                add_filter('query', $throwing, 10, 1);

                try {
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

                    return [
                        'report'     => $report,
                        'table_still' => (int) $wpdb->get_var($wpdb->prepare(
                            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                            $registered
                        )),
                    ];
                } finally {
                    remove_filter('query', $throwing, 10);
                }
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $registered . '`');
            }
        });

        $report = $outcome['report'];

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode');
        self::assertNotEmpty(
            (array) $report['errors'],
            'the forced failure must be listed, errors actual: ' . var_export($report['errors'], true)
        );
        self::assertContains(
            'RuntimeException:forced tables step failure',
            (array) $report['errors'],
            'errors actual: ' . var_export($report['errors'], true)
        );
        self::assertSame(
            1,
            $outcome['table_still'],
            'the DROP never executed (the filter threw first), actual: ' . var_export($outcome['table_still'], true)
        );
        self::assertGreaterThanOrEqual(1, (int) $report['options'], 'later steps must still run: options actual ' . var_export($report['options'], true));
        self::assertFalse(get_option($option, false), 'the owned option must be deleted by the later options step');
        self::assertGreaterThanOrEqual(1, (int) $report['cron'], 'later steps must still run: cron actual ' . var_export($report['cron'], true));
        self::assertFalse(wp_next_scheduled($recurring, [['job_id' => 11]]), 'the later cron step must unschedule the hook');
    }
    /**
     * F2 — نگاشتِ نام با پیکربندی پیش‌فرضِ production.
     *
     * executor دقیقاً همان‌طور ساخته می‌شود که uninstall.php:40 می‌سازد
     * (بدون table_prefix). نام فیزیکی از نگاشتِ production خوانده می‌شود و
     * مقدارِ انتظار از CpmsDb::table()، نه از الحاقِ رشته در آزمون. هیچ DDL
     * اجرا نمی‌شود و هیچ جدولِ نصب لمس نمی‌شود؛ فقط نام‌ها و وجودشان در
     * information_schema سنجیده می‌شوند.
     */
    public function testProductionDefaultConfigMapsRegistrySuffixesToCpmsDbNames(): void
    {
        global $wpdb;

        $executor = new UninstallExecutor($wpdb, new DeleteModeStore());
        $cpmsDb   = new CpmsDb($wpdb);

        $found   = 0;
        $missing = [];

        foreach (DeleteTargets::KNOWN_TABLE_SUFFIXES as $suffix) {
            $physical = $executor->registry_table_name($suffix);
            $expected = $cpmsDb->table($suffix);

            self::assertSame(
                $expected,
                $physical,
                'the production mapping must agree with CpmsDb::table() for ' . $suffix
                    . ', physical ' . var_export($physical, true)
                    . ', expected ' . var_export($expected, true)
            );

            $exists = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                $physical
            ));

            if ($exists === 1) {
                ++$found;
            } else {
                $missing[] = $suffix;
            }
        }

        // نگاشت نباید بی‌اثر باشد: دستِ‌کم یک نام باید به جدولِ نصب‌شده برسد.
        self::assertGreaterThanOrEqual(
            1,
            $found,
            'at least one registry name must resolve to an installed table, missing: ' . implode(', ', $missing)
        );
    }
}
