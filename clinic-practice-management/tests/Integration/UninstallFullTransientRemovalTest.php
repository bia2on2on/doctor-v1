<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

/**
 * UNINSTALL-GAPS-1 — پاک‌سازی Transientها در حالت «حذف کامل» (بند A-i).
 *
 * پیش از این PR، execute_full() هرگز delete_plugin_transients() را صدا
 * نمی‌زد و کلید گزارشِ 'transients' روی ۰ می‌ماند. این تست‌ها می‌سنجند:
 *  - حالت کامل کلیدهای فهرستِ مشترک را می‌برد (پایه، خانوادهٔ per-actor برای
 *    دو شناسهٔ کاربری، و کشِ بررسیِ به‌روزرسانی) با هر دو ردیف
 *    _transient_<key> و _transient_timeout_<key>.
 *  - گزارشِ 'transients' برابرِ شمارشِ واقعیِ حذف‌هاست.
 *  - کلیدهای بیرونِ فهرست (نام‌های شبیه، گونهٔ مرزدارِ until-) می‌مانند.
 *  - افزودن کلیدهای cpms_update_check_*_none به فهرستِ مشترک، حالت keep را
 *    هم پوشش می‌دهد (قصدِ مأموریت؛ Transientها اقلام موقت‌اند).
 *
 * جداسازی: پیشوند جدول/کرون ساختگی است؛ هیچ DDL اجرا نمی‌شود (بدون
 * withRealTables — گامِ جدول‌ها فقط نام‌های ساختگیِ ناموجود را می‌بیند)؛
 * هیچ sleep واقعی وجود ندارد.
 */
final class UninstallFullTransientRemovalTest extends WP_UnitTestCase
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

    /**
     * @return array<string, mixed>
     */
    private function runMode(string $mode): array
    {
        global $wpdb;

        update_option(DeleteModeResolver::OPTION_SETTING, $mode, false);

        return (new UninstallExecutor($wpdb, new DeleteModeStore(), [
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
    }

    private function setTransientFixture(string $key): void
    {
        set_transient($key, 'v-' . $this->unique, 3600);
        $this->createdOptions[] = '_transient_' . $key;
        $this->createdOptions[] = '_transient_timeout_' . $key;

        self::assertSame('v-' . $this->unique, get_transient($key), 'transient fixture actual for ' . $key . ': ' . var_export(get_transient($key), true));
    }

    /**
     * هر دو ردیفِ مقدار و timeout باید رفته باشند؛ پیام‌ها مقدارِ واقعی را
     * چاپ می‌کنند.
     */
    private function assertTransientRowsGone(string $key, string $context): void
    {
        self::assertFalse(get_transient($key), $context . '; transient value actual: ' . var_export(get_transient($key), true));
        self::assertFalse(get_option('_transient_' . $key, false), $context . '; value row actual: ' . var_export(get_option('_transient_' . $key, false), true));
        self::assertFalse(get_option('_transient_timeout_' . $key, false), $context . '; timeout row actual: ' . var_export(get_option('_transient_timeout_' . $key, false), true));
    }

    public function testFullModeRemovesBaseListTransientKeysWithTimeoutRows(): void
    {
        $base     = 'cpms_sys_notice';
        $lock     = 'cpms_migrate_lock';
        $lookalike = 'cpms_wizard_noticex';

        $this->setTransientFixture($base);
        $this->setTransientFixture($lock);
        $this->setTransientFixture($lookalike);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        $this->assertTransientRowsGone($base, 'base-list transient must be removed in full mode');
        $this->assertTransientRowsGone($lock, 'second base-list transient must be removed in full mode');
        self::assertSame(
            'v-' . $this->unique,
            get_transient($lookalike),
            'a key outside the list (prefix look-alike) must survive, actual: ' . var_export(get_transient($lookalike), true)
        );
    }

    public function testFullModeRemovesPerActorTransientFamilyForTwoUserIds(): void
    {
        $uid1 = self::factory()->user->create(['role' => 'subscriber']);
        $uid2 = self::factory()->user->create(['role' => 'subscriber']);

        $key1 = 'cpms_clinic_management_notice_' . $uid1;
        $key2 = 'cpms_facility_notice_' . $uid2;
        $key3 = 'cpms_mp_form_state_' . $uid1;

        $this->setTransientFixture($key1);
        $this->setTransientFixture($key2);
        $this->setTransientFixture($key3);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        $this->assertTransientRowsGone($key1, 'per-actor notice for user ' . $uid1 . ' must be removed');
        $this->assertTransientRowsGone($key2, 'per-actor facility notice for user ' . $uid2 . ' must be removed');
        $this->assertTransientRowsGone($key3, 'per-actor form state for user ' . $uid1 . ' must be removed');
    }

    public function testFullModeRemovesUpdateCheckTransientKeys(): void
    {
        // نام‌های دقیق از UpdateService.php:28+114 (channel=stable|beta از
        // SystemPage.php:621/:647 و fingerprint='none' از
        // UpdateRightsBoundary.php:62-64).
        $stable = 'cpms_update_check_stable_none';
        $beta   = 'cpms_update_check_beta_none';

        $this->setTransientFixture($stable);
        $this->setTransientFixture($beta);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        $this->assertTransientRowsGone($stable, 'update-check cache (stable) must be removed in full mode');
        $this->assertTransientRowsGone($beta, 'update-check cache (beta) must be removed in full mode');
    }

    public function testFullModeLeavesRightsBoundedUpdateCheckVariantInPlace(): void
    {
        // گونهٔ مرزدار: cpms_update_check_<channel>_until-<عددِ مرزِ حقوقی> —
        // شمارهٔ مرز دینامیک است، پس این نام در فهرستِ کلیدهای صریح نیست و در
        // حالت کامل می‌ماند (RECORD-ONLY در گزارش PR؛ این تست همان بقا را
        // می‌سنجد تا مرزِ پوشش صریح بماند).
        $bounded = 'cpms_update_check_stable_until-7';

        $this->setTransientFixture($bounded);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        self::assertSame(
            'v-' . $this->unique,
            get_transient($bounded),
            'the rights-bounded variant is outside the explicit list and must survive, actual: ' . var_export(get_transient($bounded), true)
        );
    }

    public function testKeepModeAlsoRemovesUpdateCheckTransientKeys(): void
    {
        // افزودن کلیدهای update_check به فهرستِ مشترک، حالت keep را هم
        // پوشش می‌دهد (قصدِ مأموریت؛ Transientها اقلام موقت‌اند).
        $stable = 'cpms_update_check_stable_none';
        $beta   = 'cpms_update_check_beta_none';

        $this->setTransientFixture($stable);
        $this->setTransientFixture($beta);

        $report = $this->runMode(DeleteModeResolver::MODE_KEEP);

        self::assertSame(DeleteModeResolver::MODE_KEEP, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        $this->assertTransientRowsGone($stable, 'update-check cache (stable) must be removed in keep mode too');
        $this->assertTransientRowsGone($beta, 'update-check cache (beta) must be removed in keep mode too');
    }

    public function testFullModeReportTransientCountEqualsRealRemovals(): void
    {
        global $wpdb;

        // خطِ پایه: هر ردیفِ transientِ cpms_* (خودِ ردیف و timeout، شبکه‌ای و
        // سایتی) پاک می‌شود تا شمارشِ گزارش دقیقاً برابرِ fixtureها باشد.
        foreach ([
            '_transient_cpms_',
            '_transient_timeout_cpms_',
            '_site_transient_cpms_',
            '_site_transient_timeout_cpms_',
        ] as $prefix) {
            $rows = (array) $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like($prefix) . '%'
                )
            );
            foreach ($rows as $name) {
                delete_option((string) $name);
            }
        }

        $keys = ['cpms_sys_notice', 'cpms_roles_notice', 'cpms_update_check_beta_none'];
        foreach ($keys as $key) {
            $this->setTransientFixture($key);
        }

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        self::assertSame(
            count($keys),
            (int) $report['transients'],
            'report transient count must equal the real removals; actual: ' . var_export($report['transients'], true)
        );
        foreach ($keys as $key) {
            $this->assertTransientRowsGone($key, 'counted transient ' . $key . ' must be removed');
        }
    }
}
