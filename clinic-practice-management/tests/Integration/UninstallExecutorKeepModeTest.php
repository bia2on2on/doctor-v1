<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteTargets;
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
        $this->fileRoot     = sys_get_temp_dir() . '/cpms-keep-' . $this->unique;

        mkdir($this->fileRoot . '/nested', 0777, true);
        file_put_contents($this->fileRoot . '/nested/clinical.txt', 'x');
    }

    /**
     * G4: پاک‌سازیِ transientهای واقعی (کلیدهای صریحِ فهرستِ G4) در tearDown —
     * چون حذف با delete_transient() انجام می‌شود، ردیفِ timeout هم می‌رود و
     * چیزی در DB نمی‌ماند؛ اگر تستی fail شود، تست‌های بعد آلوده نمی‌شوند.
     *
     * @param list<string> $keys
     */
    private function cleanupTransients(array $keys): void
    {
        foreach ($keys as $key) {
            delete_transient($key);
            delete_site_transient($key);
        }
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

    public function testLegacyFlagWithKeepModeDeletesNothing(): void
    {
        // G5/B15: پرچم قدیمی cpms_wipe_on_uninstall هیچ اختیاری برای حذف
        // نمی‌دهد (DeleteModeResolver.php:31 فقط تعریف شده؛ هیچ production
        // line آن را نمی‌خواند). fixtureها اول بررسی می‌شوند.
        global $wpdb;

        $plainOption = 'cpms_legacy_keep_' . $this->unique;
        $transient = 'cpms_legacy_keep_tr_' . $this->unique;
        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Legacy keep ' . $this->unique,
        ]);

        update_option($plainOption, 'value', false);
        $this->createdOptions[] = $plainOption;
        update_option(DeleteModeResolver::LEGACY_WIPE_OPTION, '1', false);
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);
        set_transient($transient, 'value', 3600);
        $this->createdOptions[] = '_transient_' . $transient;

        // پیش‌شرط fixtureها.
        self::assertSame('value', get_option($plainOption, null), 'option fixture actual: ' . var_export(get_option($plainOption, null), true));
        self::assertSame('value', get_transient($transient), 'transient fixture actual: ' . var_export(get_transient($transient), true));
        self::assertSame('1', get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), 'legacy fixture actual: ' . var_export(get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => $this->cronPrefix,
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        $this->cleanupTransients([$transient]);

        // هیچ‌کدام از fixtureها حذف نشده‌اند؛ پرچم هم دست‌نخورده مانده.
        self::assertSame(DeleteModeResolver::MODE_KEEP, $report['mode'], 'reported mode');
        self::assertSame('value', get_option($plainOption, null), 'option must stay, actual: ' . var_export(get_option($plainOption, null), true));
        self::assertSame('1', get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), 'legacy flag actual: ' . var_export(get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'the page must stay');
        self::assertFalse(get_transient($transient), 'the plugin transient row is temporary and IS removed even in keep mode (UninstallExecutor.php keep branch); actual: ' . var_export(get_transient($transient), true));
    }

    public function testLegacyFlagDoesNotPreventDeletionInFullMode(): void
    {
        // G5/B15 positive control: همان fixtureها در حالت full واقعاً حذف
        // می‌شوند؛ پرچم قدیمی نه مانعی است نه مسیری.
        global $wpdb;

        $plainOption = 'cpms_legacy_full_' . $this->unique;
        $ownedOption = 'cpms_backup_enabled';
        $savedOwned = get_option($ownedOption, null);
        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Legacy full ' . $this->unique,
        ]);

        update_option($plainOption, 'value', false);
        $this->createdOptions[] = $plainOption;
        update_option($ownedOption, 'value', false);
        update_option(DeleteModeResolver::LEGACY_WIPE_OPTION, '0', false);
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        // پیش‌شرط fixtureها.
        self::assertSame('value', get_option($plainOption, null), 'option fixture actual: ' . var_export(get_option($plainOption, null), true));
        self::assertSame('value', get_option($ownedOption, null), 'owned fixture actual: ' . var_export(get_option($ownedOption, null), true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => $this->cronPrefix,
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode');
        // شمارشِ options از UninstallExecutor.php:202 می‌آید که
        // delete_plugin_options() را می‌پوشاند؛ این تابع به‌ازای هر حذفِ
        // موفق یک‌ واحد می‌شمارد، و cpms_backup_enabled در فهرستِ صریح است
        // (DeleteTargets.php:117). پس کرانِ پایین ۱ است، نه ۰.
        self::assertGreaterThanOrEqual(1, (int) $report['options'], 'options deleted actual: ' . var_export($report['options'], true));
        self::assertFalse(get_option($ownedOption, false), 'the owned option must be deleted');
        self::assertSame('value', get_option($plainOption, null), 'the non-owned option must stay, actual: ' . var_export(get_option($plainOption, null), true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'the page must stay');
        self::assertSame('0', get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), 'the legacy flag is not rewritten, actual: ' . var_export(get_option(DeleteModeResolver::LEGACY_WIPE_OPTION, null), true));

        // بازگردانیِ Option اشتراکی که Executor حذف کرد.
        if ($savedOwned === null) {
            delete_option($ownedOption);
        } else {
            update_option($ownedOption, $savedOwned, false);
        }
    }

    public function testKeepModeRemovesTemporaryItemsAndLeavesDurableFixtures(): void
    {
        global $wpdb;

        $table = $this->tablePrefix . 'keep_table';
        $plainOption = $this->optionPrefix . 'keep_opt';
        // G4: پاک‌سازیِ transient در حالت keep با کلیدِ صریح انجام می‌شود
        // (UninstallExecutor.php:1013/1016)، پس کلید باید از همان فهرست باشد.
        $transient  = 'cpms_clinic_management_notice_0';
        $transient2 = 'cpms_sys_notice';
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

        set_transient($transient, 'value', 3600);
        $this->createdOptions[] = '_transient_' . $transient;
        $this->createdOptions[] = '_transient_timeout_' . $transient;
        set_transient($transient2, 'value', 3600);
        $this->createdOptions[] = '_transient_' . $transient2;
        $this->createdOptions[] = '_transient_timeout_' . $transient2;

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
        self::assertSame('value', get_transient($transient2), 'second transient fixture actual: ' . var_export(get_transient($transient2), true));
        $cronBefore = wp_next_scheduled($recurring);
        self::assertNotFalse($cronBefore, 'recurring cron fixture actual: ' . var_export($cronBefore, true));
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
        self::assertFalse(
            get_option('_transient_timeout_' . $transient, false),
            'the transient timeout row must be removed'
        );
        self::assertFalse(get_transient($transient2), 'second listed transient actual: ' . var_export(get_transient($transient2), true));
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

    public function testKeepModeTransientCleanupUsesDeleteTransientAndKeepsForeignKeys(): void
    {
        // G4/B7: حذف transientها با کلید صریح و delete_transient()/
        // delete_site_transient() (امن با object-cache خارجی). کلیدهای واقعی
        // از grepِ set_transient در src/ (کلاس‌های همسایه، فقط خوانده‌شده):
        // noticeهای admin + throttles + update-check + form-state.
        global $wpdb;

        $realKey = 'cpms_clinic_management_notice_' . get_current_user_id();
        $throttle = 'cpms_db_engine_unsupported_throttle';
        $foreign = 'cpms_foreign_transient_' . $this->unique;

        set_transient($realKey, 'notice', 60);
        set_transient($throttle, 1, 60);
        set_transient($foreign, 'foreign', 3600);

        // پیش‌شرط fixtureها.
        self::assertSame('notice', get_transient($realKey), 'real key fixture actual: ' . var_export(get_transient($realKey), true));
        self::assertSame(1, (int) get_transient($throttle), 'throttle fixture actual: ' . var_export(get_transient($throttle), true));
        self::assertSame('foreign', get_transient($foreign), 'foreign fixture actual: ' . var_export(get_transient($foreign), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);
        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => $this->cronPrefix,
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertFalse(get_transient($realKey), 'the real plugin transient must be removed, actual: ' . var_export(get_transient($realKey), true));
        self::assertFalse(get_transient($throttle), 'the real plugin throttle must be removed, actual: ' . var_export(get_transient($throttle), true));
        self::assertSame('foreign', get_transient($foreign), 'cpms_foreign_transient must survive, actual: ' . var_export(get_transient($foreign), true));
        self::assertGreaterThanOrEqual(2, (int) $report['transients'], 'plugin transient removals reported: ' . var_export($report['transients'], true));

        // پاک‌سازی پس از سنجه‌ها؛ پیش از این پاک‌سازی، سنجهٔ بقا را از بین
        // می‌برد. خانوادهٔ update-check در این تست سنجیده نمی‌شود: نامش
        // دینامیک است (UpdateService.php:114) و با کلیدِ صریح حذف نمی‌شود.
        $this->cleanupTransients([$realKey, $throttle, $foreign]);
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
