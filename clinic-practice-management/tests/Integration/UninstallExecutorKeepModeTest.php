<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T2 و T9 — حالت «حذف موقت» (D4): فقط اقلام موقت پاک می‌شوند.
 *
 * جداسازی: پیشوند جدول/Option/Cron ساختگی است و ریشهٔ فایل در یک پوشهٔ موقت
 * ساخته می‌شود؛ DDL فقط داخل `withRealTables()` اجرا و در همان پنجره حذف می‌شود.
 */
final class UninstallExecutorKeepModeTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $tablePrefix = '';
    private string $optionPrefix = '';
    private string $cronPrefix = '';
    private string $fileRoot = '';

    /** @var list<string> */
    private array $createdOptions = [];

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
        $this->fileRoot     = sys_get_temp_dir() . '/cpms-keep-' . $this->unique;

        mkdir($this->fileRoot . '/nested', 0777, true);
        file_put_contents($this->fileRoot . '/nested/clinical.txt', 'x');
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOptions as $name) {
            delete_option($name);
        }

        $this->removeTree($this->fileRoot);

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testKeepModeRemovesTemporaryItemsAndLeavesDurableFixtures(): void
    {
        global $wpdb;

        $table = $this->tablePrefix . 'keep_table';
        $plainOption = $this->optionPrefix . 'keep_opt';
        $transient = $this->optionPrefix . 'keep_tr';
        $lookalike = 'cpmsX' . $this->unique . '_alpha';
        $probe = 'cpms_probe_' . $this->unique;

        update_option($plainOption, 'value', false);
        $this->createdOptions[] = $plainOption;
        update_option($lookalike, 'value', false);
        $this->createdOptions[] = $lookalike;
        update_option($probe, 'value', false);
        $this->createdOptions[] = $probe;
        update_option(DeleteModeResolver::LEGACY_WIPE_OPTION, '1', false);
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);

        (new DeleteModeStore())->arm(DeleteModeResolver::MODE_KEEP, (int) get_current_user_id(), time());

        set_transient($transient, 'value', 3600);
        $this->createdOptions[] = '_transient_' . $transient;
        $this->createdOptions[] = '_transient_timeout_' . $transient;

        $recurring = $this->cronPrefix . 'tick';
        $oneOff = $this->cronPrefix . 'wake';
        $foreign = 'other_plugin_' . $this->unique . '_tick';
        wp_schedule_event(time() + 3600, 'hourly', $recurring);
        wp_schedule_single_event(time() + 3600, $oneOff, [['job_id' => 7]]);
        wp_schedule_single_event(time() + 3600, $foreign, [['job_id' => 9]]);

        $userId = self::factory()->user->create(['role' => 'subscriber', 'user_login' => 'keeper' . $this->unique]);
        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Keep me ' . $this->unique,
        ]);

        // پیش‌شرط fixtureها.
        self::assertSame('value', get_option($lookalike, null), 'look-alike fixture actual: ' . var_export(get_option($lookalike, null), true));
        self::assertSame('value', get_option($probe, null), 'probe fixture actual: ' . var_export(get_option($probe, null), true));
        self::assertSame('1', get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), 'legacy fixture actual: ' . var_export(get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), true));
        $optionBefore = get_option($plainOption, null);
        self::assertSame('value', $optionBefore, 'option fixture actual: ' . var_export($optionBefore, true));
        $transientBefore = get_transient($transient);
        self::assertSame('value', $transientBefore, 'transient fixture actual: ' . var_export($transientBefore, true));
        $cronBefore = wp_next_scheduled($recurring);
        self::assertNotFalse($cronBefore, 'recurring cron fixture actual: ' . var_export($cronBefore, true));
        $armedBefore = get_option(DeleteModeResolver::OPTION_ARMED, null);
        self::assertIsArray($armedBefore, 'armed fixture actual: ' . var_export($armedBefore, true));
        self::assertNotFalse(wp_next_scheduled($oneOff, [['job_id' => 7]]), 'one-off cron fixture must exist');
        self::assertNotFalse(wp_next_scheduled($foreign, [['job_id' => 9]]), 'foreign cron fixture must exist');
        self::assertInstanceOf(\WP_User::class, get_userdata($userId), 'user fixture must exist');
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist');
        self::assertFileExists($this->fileRoot . '/nested/clinical.txt', 'file fixture must exist');

        $report = $this->withRealTables(function () use ($wpdb, $table): array {
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $table . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'table fixture creation: ' . (string) $wpdb->last_error
            );

            try {
                $executor = new UninstallExecutor($wpdb, new DeleteModeStore(), [
                    'table_prefix'     => $this->tablePrefix,
                    'option_prefix'    => $this->optionPrefix,
                    'cron_prefix'      => $this->cronPrefix,
                    'file_roots'       => [['path' => $this->fileRoot, 'wholesale' => true]],
                    'page_options'     => [],
                    'user_link_tables' => [],
                    'delete_users'     => false,
                    'role_names'       => [],
                    'cap_names'        => [],
                ]);

                $result = $executor->run();

                $still = $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $table
                ));

                return ['report' => $result, 'table_still_there' => (int) $still];
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');
            }
        });

        self::assertSame(DeleteModeResolver::MODE_KEEP, $report['report']['mode'], 'reported mode');
        self::assertSame(1, $report['table_still_there'], 'the plugin table must remain in keep mode');

        $actualOption = get_option($plainOption, null);
        self::assertSame('value', $actualOption, 'kept option actual: ' . var_export($actualOption, true));
        $transientAfter = get_transient($transient);
        self::assertFalse($transientAfter, 'transient actual: ' . var_export($transientAfter, true));
        $armedAfter = get_option(DeleteModeResolver::OPTION_ARMED, null);
        self::assertNull($armedAfter, 'armed option actual: ' . var_export($armedAfter, true));
        self::assertFalse(
            get_option('_transient_timeout_' . $transient, false),
            'the transient timeout row must be removed'
        );
        self::assertSame('value', get_option($lookalike, null), 'look-alike option ' . $lookalike . ' must stay');
        self::assertSame('value', get_option($probe, null), 'a cpms_-prefixed option outside the synthetic prefix must stay');

        $cronAfter = wp_next_scheduled($recurring);
        self::assertFalse($cronAfter, 'recurring cron actual: ' . var_export($cronAfter, true));
        self::assertFalse(wp_next_scheduled($oneOff, [['job_id' => 7]]), 'one-off hook ' . $oneOff . ' must be unscheduled');
        self::assertNotFalse(wp_next_scheduled($foreign, [['job_id' => 9]]), 'foreign hook ' . $foreign . ' must stay scheduled');

        self::assertInstanceOf(\WP_User::class, get_userdata($userId), 'the user must remain');
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'the page must remain');
        self::assertFileExists($this->fileRoot . '/nested/clinical.txt', 'the private file must remain');
        self::assertSame('1', get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), 'the legacy flag is not rewritten in keep mode');

        self::assertGreaterThanOrEqual(2, (int) $report['report']['cron'], 'cron removals reported');
        self::assertGreaterThanOrEqual(2, (int) $report['report']['transients'], 'transient removals reported');
    }

    public function testArmedKeepBeatsPersistedFullAndNoTableIsDropped(): void
    {
        global $wpdb;

        $table = $this->tablePrefix . 'armed_table';
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $store = new DeleteModeStore();
        $store->arm(DeleteModeResolver::MODE_KEEP, (int) get_current_user_id(), time());

        $outcome = $this->withRealTables(function () use ($wpdb, $table): array {
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $table . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'table fixture creation: ' . (string) $wpdb->last_error
            );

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

                $result = $executor->run();

                $still = $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                    $table
                ));

                return ['report' => $result, 'table_still_there' => (int) $still];
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $table . '`');
            }
        });

        self::assertSame(DeleteModeResolver::MODE_KEEP, $outcome['report']['mode'], 'the armed keep must win over persisted full');
        self::assertSame(1, $outcome['table_still_there'], 'no plugin table must be dropped');
        self::assertNull((new DeleteModeStore())->armed(), 'the armed value must be cleared by keep mode');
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
