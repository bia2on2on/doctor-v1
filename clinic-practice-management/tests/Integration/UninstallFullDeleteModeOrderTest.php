<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

/**
 * UNINSTALL-GAPS-1 — ترتیبِ حذفِ Option حالت (بند A-ii): `cpms_delete_mode`
 * باید آخرین گامِ execute_full حذف شود — پس از بازبینی دوبارهٔ حالت و پس از
 * گام‌های دیگر — تا یک نصب دوباره، حالتِ «حذف کامل»ِ ذخیره‌شده را به‌ارث
 * نیاورد.
 *
 * سنجهٔ ترتیب با دو قلابِ هستهٔ وردپرس (WP 7.1.3):
 *  - اکشن `deleted_option` (option.php:1273): توالیِ نام‌های ردیف‌های حذف‌شده
 *    در حین اجرا ثبت می‌شود؛ `cpms_delete_mode` باید آخرین عضو باشد.
 *  - فیلتر `option_cpms_delete_mode` (option.php:256): در هر خوانشِ
 *    get_option، وجودِ ردیف با SQL مستقیم ثبت می‌شود؛ در بازبینی دوبارهٔ
 *    حالت ردیف باید موجود باشد (وگرنه resolve به keep برمی‌گشت و اجرا
 *    حالتِ کامل را نشان نمی‌داد).
 *
 * کنترلِ مثبت: در همان اجرا یک Option مالک (cpms_backup_enabled) و ردیف‌های
 * transient حذف می‌شوند — اگر گام‌های گزینه/transient اجرا نمی‌شدند، توالی
 * کامل نمی‌شد و تست fail می‌گرفت. نامِ شبیه (cpms_foreign_probe) می‌ماند.
 *
 * جداسازی: پیشوند جدول/کرون ساختگی است؛ هیچ DDL اجرا نمی‌شود؛ هیچ sleep
 * واقعی وجود ندارد.
 */
final class UninstallFullDeleteModeOrderTest extends WP_UnitTestCase
{
    private string $unique = '';
    private string $tablePrefix = '';
    private string $cronPrefix = '';
    private string $optionPrefix = '';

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
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOptions as $name) {
            delete_option($name);
        }

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testFullModeDeletesModeSettingLastAfterRecheckAndOtherSteps(): void
    {
        global $wpdb;

        // fixtureها
        $owned   = 'cpms_backup_enabled';
        $foreign = 'cpms_foreign_probe';
        $notice  = 'cpms_sys_notice';

        update_option($owned, 'v-' . $this->unique, false);
        $this->createdOptions[] = $owned;
        update_option($foreign, 'v-' . $this->unique, false);
        $this->createdOptions[] = $foreign;
        set_transient($notice, 'v-' . $this->unique, 60);
        $this->createdOptions[] = '_transient_' . $notice;
        $this->createdOptions[] = '_transient_timeout_' . $notice;

        // ذخیرهٔ حالت از مسیرِ واقعیِ صفحهٔ تنظیمات (DeleteModeStore::save_setting)
        // و با خوانشِ تأییدی — پیش‌شرطِ fixture، نه فرض.
        ( new DeleteModeStore() )->save_setting(DeleteModeResolver::MODE_FULL);
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            get_option(DeleteModeResolver::OPTION_SETTING, null),
            'the mode fixture must be persisted before the run; actual: ' . var_export(get_option(DeleteModeResolver::OPTION_SETTING, null), true)
        );

        self::assertSame('v-' . $this->unique, get_option($owned, null), 'owned row fixture actual: ' . var_export(get_option($owned, null), true));
        self::assertSame('v-' . $this->unique, get_option($foreign, null), 'look-alike fixture actual: ' . var_export(get_option($foreign, null), true));
        self::assertSame('v-' . $this->unique, get_transient($notice), 'transient fixture actual: ' . var_export(get_transient($notice), true));

        $deletedRows = [];
        $readerSeen  = [];

        $record = static function (string $name) use (&$deletedRows): void {
            $deletedRows[] = $name;
        };
        $probe = static function ($value) use (&$readerSeen): mixed {
            global $wpdb;
            $row = $wpdb->get_var($wpdb->prepare(
                'SELECT 1 FROM ' . $wpdb->options . ' WHERE option_name = %s LIMIT 1',
                DeleteModeResolver::OPTION_SETTING
            ));
            $readerSeen[] = '' !== $row && null !== $row;
            return $value;
        };

        add_action('deleted_option', $record);
        add_filter('option_' . DeleteModeResolver::OPTION_SETTING, $probe);

        try {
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
        } finally {
            remove_action('deleted_option', $record);
            remove_filter('option_' . DeleteModeResolver::OPTION_SETTING, $probe);
        }

        // (1) بازبینی دوبارهٔ حالت ردیف را دید — وگرنه اجرا به keep برمی‌گشت.
        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        self::assertGreaterThanOrEqual(2, count($readerSeen), 'the mode option must be read at the run resolve and at the re-check; reads actual: ' . var_export($readerSeen, true));
        self::assertSame([], array_values(array_filter($readerSeen, static fn (bool $present): bool => ! $present)), 'the mode row must exist at the re-check read; reads actual: ' . var_export($readerSeen, true));

        // (2) گام‌های گزینه و transient واقعاً اجرا شدند (کنترلِ مثبت).
        self::assertFalse(get_option($owned, false), 'the owned option must be deleted in the same run, actual: ' . var_export(get_option($owned, false), true));
        self::assertFalse(get_transient($notice), 'the transient must be deleted in the same run, actual: ' . var_export(get_transient($notice), true));
        self::assertSame('v-' . $this->unique, get_option($foreign, null), 'the look-alike must survive, actual: ' . var_export(get_option($foreign, null), true));

        // (3) توالیِ حذف ردیف‌ها: نامِ حالت آخرین عضو است و یک‌بار دیده می‌شود.
        $position = array_search(DeleteModeResolver::OPTION_SETTING, $deletedRows, true);
        self::assertNotFalse($position, 'the mode setting row must appear in the deletion sequence; sequence actual: ' . var_export($deletedRows, true));
        self::assertSame(1, count(array_keys($deletedRows, DeleteModeResolver::OPTION_SETTING, true)), 'the mode setting must appear once; sequence actual: ' . var_export($deletedRows, true));
        // آخرین عضوِ توالی = آخرین ایندکس؛ `$position` همان ایندکسِ نامِ حالت است.
        self::assertSame(
            count($deletedRows) - 1,
            (int) $position,
            'the mode setting must be the last row deleted; sequence actual: ' . var_export($deletedRows, true)
        );

        foreach ([$owned, '_transient_' . $notice, '_transient_timeout_' . $notice] as $before) {
            $at = array_search($before, $deletedRows, true);
            self::assertNotFalse($at, $before . ' must appear in the deletion sequence; sequence actual: ' . var_export($deletedRows, true));
            self::assertLessThan(
                (int) $position,
                (int) $at,
                $before . ' must be deleted before the mode setting; sequence actual: ' . var_export($deletedRows, true)
            );
        }

        // (4) پس از اجرا: ردیفِ حالت رفته است — نصب دوباره حالتِ مسلح‌شده
        //     به‌ارث نمی‌آورد.
        self::assertFalse(
            get_option(DeleteModeResolver::OPTION_SETTING, false),
            'the mode setting row must be gone after the run, actual: ' . var_export(get_option(DeleteModeResolver::OPTION_SETTING, false), true)
        );
    }
}
