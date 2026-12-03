<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

/**
 * UNINSTALL-GAPS-1 — ردیف‌های Option که پیش از این PR از حذفِ حالتِ کامل
 * می‌گریختند (بند A-ii/A-iii).
 *
 * نام‌های صریح (هرگز با پیشوند/LIKE):
 *  - چهار ردیف page-id پورتال (DeleteTargets::PAGE_OPTIONS — کلیدهای
 *    page_options پیش‌فرضِ Executor؛ ردیفِ Option مستقل از نشانِ صفحه حذف
 *    می‌شود، خودِ صفحه‌ها فقط با قاعدهٔ نشانِ موجود).
 *  - cpms_restore_barrier (RestoreBarrierStore.php:12)،
 *    cpms_nid_hmac_key_previous (PatientNidHmac.php:24) و
 *    cpms_schema_version (uninstall.phpِ پیش از PR #49 — commit f67cfb5c خط 20).
 *  - نام‌های شبیه (cpms_foreign_probe، cpmsx_probe) در حالت کامل می‌مانند؛
 *    در همان اجرا یک ردیفِ مالکِ حذف‌شده نیز سنجیده می‌شود تا سنجهٔ بقا
 *    تهی نباشد.
 *  - حالت keep هیچ‌کدام از این ردیف‌ها را حذف نمی‌کند.
 *
 * جداسازی: پیشوند جدول/کرون ساختگی است؛ هیچ DDL اجرا نمی‌شود؛ هیچ sleep
 * واقعی وجود ندارد. ردیف‌های واقعیِ Option به‌صورت fixture ساخته و در
 * tearDown پاک می‌شوند (و transaction هر تست آن‌ها را rollback می‌کند).
 */
final class UninstallFullOptionRowsTest extends WP_UnitTestCase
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
     * Executor با پیکربندیِ پیش‌فرضِ page_options (نقشهٔ واقعیِ
     * DeleteTargets::PAGE_OPTIONS) — همان مسیری که uninstall.php می‌سازد.
     *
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
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();
    }

    private function createRowFixture(string $name, string $value): void
    {
        update_option($name, $value, false);
        $this->createdOptions[] = $name;

        self::assertSame($value, get_option($name, null), 'row fixture actual for ' . $name . ': ' . var_export(get_option($name, null), true));
    }

    /**
     * یک ردیفِ Option با نامِ صریح: در keep می‌ماند و در full حذف می‌شود.
     */
    private function assertRowRemovedInFullKeptInKeep(string $name): void
    {
        $this->createRowFixture($name, 'v-' . $this->unique);

        $keepReport = $this->runMode(DeleteModeResolver::MODE_KEEP);
        self::assertSame(DeleteModeResolver::MODE_KEEP, $keepReport['mode'], 'keep reported mode actual: ' . var_export($keepReport['mode'], true));
        self::assertSame(
            'v-' . $this->unique,
            get_option($name, null),
            'keep mode must keep ' . $name . ', actual: ' . var_export(get_option($name, null), true)
        );

        $fullReport = $this->runMode(DeleteModeResolver::MODE_FULL);
        self::assertSame(DeleteModeResolver::MODE_FULL, $fullReport['mode'], 'full reported mode actual: ' . var_export($fullReport['mode'], true));
        self::assertFalse(
            get_option($name, false),
            'full mode must remove ' . $name . ', actual: ' . var_export(get_option($name, false), true)
        );
        self::assertGreaterThanOrEqual(1, (int) $fullReport['options'], 'the removal must be counted; options actual: ' . var_export($fullReport['options'], true));
    }

    public function testFullModeRemovesPatientPortalPageIdRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_patient_portal_page_id');
    }

    public function testFullModeRemovesStaffPortalPageIdRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_staff_portal_page_id');
    }

    public function testFullModeRemovesManagementPortalPageIdRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_management_portal_page_id');
    }

    public function testFullModeRemovesDoctorPortalPageIdRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_doctor_portal_page_id');
    }

    public function testFullModeRemovesRestoreBarrierRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_restore_barrier');
    }

    public function testFullModeRemovesNidHmacKeyPreviousRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_nid_hmac_key_previous');
    }

    public function testFullModeRemovesLegacySchemaVersionRowAndKeepModeKeepsIt(): void
    {
        $this->assertRowRemovedInFullKeptInKeep('cpms_schema_version');
    }

    public function testFullModeLookAlikeProbesSurviveWhileOwnedRowIsRemoved(): void
    {
        // سنجهٔ منفی + کنترلِ مثبت در یک اجرا: اگر گامِ حذفِ نام‌های صریح
        // نبود، ردیفِ مالک هم حذف نمی‌شد و تست fail می‌گرفت.
        $foreign = 'cpms_foreign_probe';
        $cpmsx   = 'cpmsx_probe';
        $owned   = 'cpms_restore_barrier';

        $this->createRowFixture($foreign, 'v-' . $this->unique);
        $this->createRowFixture($cpmsx, 'v-' . $this->unique);
        $this->createRowFixture($owned, 'v-' . $this->unique);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        self::assertSame(
            'v-' . $this->unique,
            get_option($foreign, null),
            'look-alike ' . $foreign . ' must survive full mode, actual: ' . var_export(get_option($foreign, null), true)
        );
        self::assertSame(
            'v-' . $this->unique,
            get_option($cpmsx, null),
            'look-alike ' . $cpmsx . ' must survive full mode, actual: ' . var_export(get_option($cpmsx, null), true)
        );
        self::assertFalse(
            get_option($owned, false),
            'the owned row must be removed in the same run, actual: ' . var_export(get_option($owned, false), true)
        );
    }

    public function testFullModeKeepsUnmarkedRecordedPageAndRemovesItsOptionRow(): void
    {
        // صفحهٔ ثبت‌شده ولی بی‌نشان (سرکن‌گرفته): صفحه می‌ماند و در
        // pages_kept گزارش می‌شود؛ ردیفِ Option مستقل از نشان حذف می‌شود.
        $name   = 'cpms_patient_portal_page_id';
        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Unmarked recorded portal ' . $this->unique,
            'post_name'   => 'cpms-patient-portal',
        ]);

        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);
        self::assertSame(
            '',
            get_post_meta($pageId, \ClinicCore\Application\Uninstall\DeleteTargets::PAGE_CREATED_META, true),
            'fixture must start unmarked, actual: ' . var_export(get_post_meta($pageId, \ClinicCore\Application\Uninstall\DeleteTargets::PAGE_CREATED_META, true), true)
        );

        $this->createRowFixture($name, (string) $pageId);

        $report = $this->runMode(DeleteModeResolver::MODE_FULL);

        self::assertSame(DeleteModeResolver::MODE_FULL, $report['mode'], 'reported mode actual: ' . var_export($report['mode'], true));
        self::assertSame(0, (int) $report['pages'], 'no page may be deleted without the marker; pages actual: ' . var_export($report['pages'], true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'the unmarked recorded page must survive');
        self::assertContains($pageId, (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
        self::assertFalse(
            get_option($name, false),
            'the page-id option row must be removed regardless of the page marker, actual: ' . var_export(get_option($name, false), true)
        );
    }
}
