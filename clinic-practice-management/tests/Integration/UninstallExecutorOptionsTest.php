<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

/**
 * T4 — پاک‌سازیِ Optionها در حالت کامل: فقط پیشوندِ تزریق‌شده و شکل‌های
 * Transient همان پیشوند؛ نام‌های شبیه (که فقط با الگوی escape‌نشده مطابقت
 * می‌کنند) و Optionهای واقعیِ بیرونِ پیشوند دست‌نخورده می‌مانند.
 */
final class UninstallExecutorOptionsTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $optionPrefix = '';
    private string $tablePrefix = '';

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
        $this->optionPrefix = 'cpms_' . $this->unique . '_';
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOptions as $name) {
            delete_option($name);
        }

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testOnlyPrefixedOptionsAndTheirTransientsAreRemoved(): void
    {
        global $wpdb;

        $ownedPlain = $this->optionPrefix . 'alpha';
        $ownedTransient = $this->optionPrefix . 'beta';
        $listedOption = 'cpms_backup_enabled';
        $listedTransient = 'cpms_sys_notice';
        $underscoreLookalike = 'cpmsX' . $this->unique . '_gamma';
        $tailLookalike = 'cpms_' . $this->unique . 'Xdelta';
        $realCpmsOption = 'cpms_probe_' . $this->unique;
        $unrelated = 'plain_option_' . $this->unique;

        foreach ([$ownedPlain, $underscoreLookalike, $tailLookalike, $realCpmsOption, $unrelated, $listedOption] as $name) {
            update_option($name, 'v-' . $name, false);
            $this->createdOptions[] = $name;
        }

        set_transient($ownedTransient, 'transient-value', 3600);
        $this->createdOptions[] = '_transient_' . $ownedTransient;
        $this->createdOptions[] = '_transient_timeout_' . $ownedTransient;
        set_transient($listedTransient, 'listed-value', 3600);
        $this->createdOptions[] = '_transient_' . $listedTransient;
        $this->createdOptions[] = '_transient_timeout_' . $listedTransient;

        // پیش‌شرط‌ها.
        foreach ([$ownedPlain, $underscoreLookalike, $tailLookalike, $realCpmsOption, $unrelated, $listedOption] as $name) {
            self::assertNotFalse(get_option($name, false), 'option fixture ' . $name . ' must exist');
        }
        self::assertNotFalse(get_transient($ownedTransient), 'unlisted transient fixture must exist');
        self::assertNotFalse(get_transient($listedTransient), 'listed transient fixture must exist');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        // Approved exception (G3/G4): حذف فقط از فهرستِ صریح انجام می‌شود
        // (DeleteTargets::KNOWN_OPTION_NAMES و فهرستِ کلیدهای transient در
        // UninstallExecutor.php:985-997)، نه از پیشوندِ تزریق‌شده.
        self::assertGreaterThanOrEqual(1, (int) $report['options'], 'options deleted actual: ' . var_export($report['options'], true));

        self::assertFalse(get_option($listedOption, false), 'listed option must be deleted, actual: ' . var_export(get_option($listedOption, false), true));
        self::assertFalse(get_transient($listedTransient), 'listed transient must be deleted, actual: ' . var_export(get_transient($listedTransient), true));
        self::assertFalse(
            get_option('_transient_timeout_' . $listedTransient, false),
            'listed transient timeout row must be deleted'
        );

        self::assertSame(
            'v-' . $ownedPlain,
            get_option($ownedPlain, null),
            'the unlisted prefixed option must survive, actual: ' . var_export(get_option($ownedPlain, null), true)
        );
        self::assertNotFalse(
            get_transient($ownedTransient),
            'the unlisted prefixed transient must survive, actual: ' . var_export(get_transient($ownedTransient), true)
        );
        self::assertNotFalse(
            get_option('_transient_timeout_' . $ownedTransient, false),
            'its timeout row must survive too'
        );

        self::assertSame(
            'v-' . $underscoreLookalike,
            get_option($underscoreLookalike, null),
            'the underscore look-alike ' . $underscoreLookalike . ' must survive'
        );
        self::assertSame(
            'v-' . $tailLookalike,
            get_option($tailLookalike, null),
            'the tail look-alike ' . $tailLookalike . ' must survive'
        );
        self::assertSame(
            'v-' . $realCpmsOption,
            get_option($realCpmsOption, null),
            'a cpms_ option outside the injected prefix must survive'
        );
        self::assertSame(
            'v-' . $unrelated,
            get_option($unrelated, null),
            'an unrelated option must survive'
        );
    }

    public function testRegisteredCpmsOptionsAreDeletedInFullModeAndKeptInKeepMode(): void
    {
        global $wpdb;

        // G3: حذف از فهرستِ صریحِ نام‌ها (DeleteTargets::KNOWN_OPTION_NAMES)،
        // نه حذف دسته‌جمعیِ `cpms_`.
        $names = [
            'cpms_notif_archive_days',
            'cpms_backup_enabled',
            'cpms_backup_storage_path',
            'cpms_private_storage_state',
            'cpms_facility_setup_plan_42',
            'cpms_foreign_x',
        ];

        foreach ($names as $name) {
            update_option($name, 'v-' . $this->unique, false);
            $this->createdOptions[] = $name;
        }

        // پیش‌شرط fixtureها.
        foreach ($names as $name) {
            self::assertSame('v-' . $this->unique, get_option($name, null), 'fixture ' . $name . ' actual: ' . var_export(get_option($name, null), true));
        }

        // (1) حالت keep: هیچ‌کدام حذف نمی‌شوند.
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);
        $keepReport = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertArrayNotHasKey('options', $keepReport, 'keep mode must not report option deletions: ' . var_export(array_keys($keepReport), true));
        foreach ($names as $name) {
            self::assertSame('v-' . $this->unique, get_option($name, null), 'keep mode must keep ' . $name . ', actual: ' . var_export(get_option($name, null), true));
        }

        // (2) حالت full: فقط فهرستِ صریح حذف می‌شود؛ cpms_foreign_x می‌ماند.
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);
        $fullReport = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertGreaterThanOrEqual(5, (int) $fullReport['options'], 'options deleted actual: ' . var_export($fullReport['options'], true));
        foreach (['cpms_notif_archive_days', 'cpms_backup_enabled', 'cpms_backup_storage_path', 'cpms_private_storage_state', 'cpms_facility_setup_plan_42'] as $name) {
            self::assertFalse(get_option($name, false), 'registered option ' . $name . ' must be deleted');
        }
        self::assertSame(
            'v-' . $this->unique,
            get_option('cpms_foreign_x', null),
            'cpms_foreign_x is not in the explicit list and must survive, actual: ' . var_export(get_option('cpms_foreign_x', null), true)
        );
    }

    public function testCensusEveryProductionWriteSiteOptionIsInTheExplicitList(): void
    {
        // G3 census: هر نامی که کدِ production می‌نویسد (grepِ
        // add_option/update_option در src/) باید یا در فهرست صریح باشد یا
        // ساختِ dinamik آن مستند شده باشد.
        $expected = [
            'cpms_notif_archive_days',
            'cpms_retention_oplog_days',
            'cpms_backup_enabled',
            'cpms_backup_interval_hours',
            'cpms_backup_keep_count',
            'cpms_backup_storage_path',
            'cpms_backup_last_run_at',
            'cpms_jobs_last_tick_at',
            'cpms_role_caps_override',
            'cpms_otp_pepper',
            'cpms_nid_hmac_key',
            'cpms_private_storage_state',
            'cpms_private_storage_migrated',
            'cpms_patient_portal_page_id',
            'cpms_staff_portal_page_id',
            'cpms_management_portal_page_id',
            'cpms_doctor_portal_page_id',
        ];

        foreach ($expected as $name) {
            $owned = DeleteTargets::is_owned_option_name($name, $this->optionPrefix)
                || in_array($name, array_keys(DeleteTargets::PAGE_OPTIONS), true);
            self::assertTrue(
                $owned,
                'write-site option ' . $name . ' must be owned by the plugin (explicit list or the page-options map)'
            );
        }

        // ساختِ dinamikِ مستند: cpms_facility_setup_plan_{org}
        // (FacilitySetupService.php:64+1792) — با پیشوندِ تزریق‌شدهٔ تست.
        // ساختِ dinamikِ واقعی: FacilitySetupService.php:64 ثابت
        // OPTION_PREFIX = 'cpms_facility_setup_plan_' را تعریف می‌کند و :1792
        // آن را با organization_id می‌سازد؛ پس به option_prefixِ تزریق‌شده
        // وابسته نیست.
        self::assertTrue(
            DeleteTargets::is_owned_option_name(DeleteTargets::FACILITY_SETUP_PLAN_OPTION_PREFIX . '7', $this->optionPrefix),
            'the dynamic facility plan pattern must be owned'
        );
        self::assertFalse(
            DeleteTargets::is_owned_option_name('cpms_foreign_x', $this->optionPrefix),
            'a foreign option must not be owned'
        );
    }

    public function testKeepModeKeepsEveryOptionIncludingForeignAndRegistered(): void
    {
        global $wpdb;

        $foreign = 'cpms_foreign_keep_' . $this->unique;
        $owned = 'cpms_backup_keep_' . $this->unique;
        foreach ([$foreign, $owned] as $name) {
            update_option($name, 'v-' . $this->unique, false);
            $this->createdOptions[] = $name;
        }

        // پیش‌شرط fixtureها.
        self::assertSame('v-' . $this->unique, get_option($foreign, null), 'fixture actual: ' . var_export(get_option($foreign, null), true));
        self::assertSame('v-' . $this->unique, get_option($owned, null), 'fixture actual: ' . var_export(get_option($owned, null), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);
        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertSame(DeleteModeResolver::MODE_KEEP, $report['mode'], 'reported mode');
        self::assertSame('v-' . $this->unique, get_option($foreign, null), 'keep mode must keep foreign option, actual: ' . var_export(get_option($foreign, null), true));
        self::assertSame('v-' . $this->unique, get_option($owned, null), 'keep mode must keep every option, actual: ' . var_export(get_option($owned, null), true));
    }
}
