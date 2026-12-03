<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T8 — صفحه‌های پورتال در حالت کامل (D5e) + نشانِ ساخت (F3).
 *
 * فقط صفحه‌ای حذف می‌شود که Option به آن اشاره دارد، post_type آن page است،
 * نشانِ ساخت cpms_created_page='1' را دارد، منتشرشده است و اسلاگش با اسلاگِ
 * ثبت‌شدهٔ افزونه یکی است. صفحهٔ ثبت‌شده ولی بی‌نشان (سرکن‌گرفته)، صفحهٔ
 * بیگانه (اسلاگ دیگر) و صفحهٔ منتشرنشده می‌مانند و در pages_kept گزارش
 * می‌شوند.
 */
final class UninstallExecutorPagesTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $tablePrefix = '';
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
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOptions as $name) {
            delete_option($name);
        }

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testOnlyThePluginPortalPageIsForceDeletedAndForeignPagesStay(): void
    {
        global $wpdb;

        $portalOption = $this->optionPrefix . 'patient_portal_page_id';
        $staffOption = $this->optionPrefix . 'staff_portal_page_id';
        $draftOption = $this->optionPrefix . 'doctor_portal_page_id';
        $this->createdOptions[] = $portalOption;
        $this->createdOptions[] = $staffOption;

        $portalId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Patient Portal ' . $this->unique,
            'post_name'   => 'cpms-patient-portal',
        ]);
        // F3: شاخهٔ ساختِ پوسته‌ها این نشان را می‌نویسد؛ بدون آن صفحه حذف نمی‌شود.
        update_post_meta($portalId, DeleteTargets::PAGE_CREATED_META, '1');

        $foreignId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'About ' . $this->unique,
            'post_name'   => 'about-' . $this->unique,
        ]);

        $draftId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'draft',
            'post_title'  => 'Staff Portal Draft ' . $this->unique,
            'post_name'   => 'cpms-staff-portal',
        ]);

        update_option($portalOption, $portalId, false);
        update_option($staffOption, $foreignId, false);
        update_option($draftOption, $draftId, false);
        $this->createdOptions[] = $draftOption;

        self::assertInstanceOf(\WP_Post::class, get_post($portalId), 'portal page fixture must exist');
        self::assertInstanceOf(\WP_Post::class, get_post($foreignId), 'foreign page fixture must exist');
        self::assertInstanceOf(\WP_Post::class, get_post($draftId), 'draft page fixture must exist');
        self::assertSame('publish', get_post_status($portalId), 'portal page must be published');
        self::assertSame('draft', get_post_status($draftId), 'draft page must not be published');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $trashed = 0;
        $onTrash = static function ($postId) use (&$trashed, $portalId): void {
            if ((int) $postId === $portalId) {
                ++$trashed;
            }
        };
        add_action('wp_trash_post', $onTrash);
        try {
            $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
                'table_prefix'     => $this->tablePrefix,
                'option_prefix'    => $this->optionPrefix,
                'cron_prefix'      => 'cpms_un' . $this->unique . '_',
                'file_roots'       => [],
                'page_options'     => [
                    $portalOption => 'cpms-patient-portal',
                    $staffOption => 'cpms-staff-portal',
                    $draftOption => 'cpms-doctor-portal',
                ],
                'user_link_tables' => [],
                'delete_users'     => false,
                'role_names'       => [],
                'cap_names'        => [],
            ]))->run();
        } finally {
            remove_action('wp_trash_post', $onTrash);
        }
        self::assertSame(0, $trashed, 'trash hook count: ' . $trashed);

        self::assertSame(1, (int) $report['pages'], 'exactly the matching portal page must be deleted');
        self::assertNull(get_post($portalId), 'the portal page must be force-deleted');
        $trashMeta = get_post_meta($portalId, '_wp_trash_meta_status', true);
        self::assertSame('', $trashMeta, 'trash meta actual: ' . var_export($trashMeta, true));
        self::assertInstanceOf(\WP_Post::class, get_post($foreignId), 'a page with a foreign slug must stay');
        self::assertInstanceOf(\WP_Post::class, get_post($draftId), 'an unpublished page must stay');
    }

    public function testRecordedButUnmarkedPageSurvivesFullMode(): void
    {
        $option = $this->optionPrefix . 'patient_portal_page_id';
        $this->createdOptions[] = $option;

        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Unmarked Portal ' . $this->unique,
            'post_name'   => 'cpms-patient-portal',
        ]);

        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);
        self::assertSame(
            '',
            get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true),
            'fixture must start unmarked, actual: ' . var_export(get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true), true)
        );
        update_option($option, $pageId, false);

        $report = $this->runFullModeWithPages([$option => 'cpms-patient-portal']);

        self::assertSame(0, (int) $report['pages'], 'deleted pages actual: ' . var_export($report['pages'], true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'a recorded but unmarked page must survive');
        self::assertContains($pageId, (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
    }

    public function testMarkedButUnrecordedPageSurvivesTheRecordedIdGate(): void
    {
        $option = $this->optionPrefix . 'staff_portal_page_id';
        $this->createdOptions[] = $option;

        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Marked Unrecorded Portal ' . $this->unique,
            'post_name'   => 'cpms-staff-portal',
        ]);
        update_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, '1');

        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);
        self::assertSame(
            '1',
            get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true),
            'marked fixture actual: ' . var_export(get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true), true)
        );
        // شناسه در هیچ Option ثبت نمی‌شود — دروازهٔ «شناسهٔ ثبت‌شده» باید نگهبان باشد.

        $report = $this->runFullModeWithPages([$option => 'cpms-staff-portal']);

        self::assertSame(0, (int) $report['pages'], 'deleted pages actual: ' . var_export($report['pages'], true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'a marked but unrecorded page must survive');
        self::assertNotContains($pageId, (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
    }

    public function testRecordedAndMarkedPageIsDeleted(): void
    {
        $option = $this->optionPrefix . 'management_portal_page_id';
        $this->createdOptions[] = $option;

        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Recorded Marked Portal ' . $this->unique,
            'post_name'   => 'cpms-management-portal',
        ]);
        update_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, '1');

        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);
        update_option($option, $pageId, false);

        $report = $this->runFullModeWithPages([$option => 'cpms-management-portal']);

        self::assertSame(1, (int) $report['pages'], 'deleted pages actual: ' . var_export($report['pages'], true));
        self::assertNull(get_post($pageId), 'a recorded and marked page must be force-deleted');
        self::assertSame([], (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
    }

    /**
     * @param array<string, string> $page_options
     *
     * @return array<string, mixed>
     */
    public function testRecordedAndMarkedPageOfWrongTypeSurvivesFullMode(): void
    {
        // G7(f): دروازهٔ post_type — صفحه‌ای با post_type غیرِ page حتی اگر
        // ثبت و mark شده باشد حذف نمی‌شود (UninstallExecutor.php:557).
        $option = $this->optionPrefix . 'doctor_portal_page_id';
        $this->createdOptions[] = $option;

        $postId = self::factory()->post->create([
            'post_type'   => 'post',
            'post_status' => 'publish',
            'post_title'  => 'Wrong type portal ' . $this->unique,
            'post_name'   => 'cpms-doctor-portal',
        ]);

        self::assertInstanceOf(\WP_Post::class, get_post($postId), 'post fixture must exist for ' . $postId);
        self::assertSame('post', (string) get_post($postId)->post_type, 'post type fixture actual: ' . var_export(get_post($postId)->post_type, true));
        update_post_meta($postId, DeleteTargets::PAGE_CREATED_META, '1');
        self::assertSame('1', get_post_meta($postId, DeleteTargets::PAGE_CREATED_META, true), 'marked fixture actual');
        update_option($option, $postId, false);

        $report = $this->runFullModeWithPages([$option => 'cpms-doctor-portal']);

        self::assertSame(0, (int) $report['pages'], 'deleted pages actual: ' . var_export($report['pages'], true));
        self::assertInstanceOf(\WP_Post::class, get_post($postId), 'a recorded+marked post of the wrong type must survive');
        self::assertContains($postId, (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
    }

    public function testRecordedAndMarkedPageOfDraftStatusSurvivesFullMode(): void
    {
        // G7(f): دروازهٔ post_status — صفحهٔ ثبت‌شده و mark شده با وضعیت
        // publish نیست حذف نمی‌شود (UninstallExecutor.php:568).
        $option = $this->optionPrefix . 'patient_portal_page_id';
        $this->createdOptions[] = $option;

        $pageId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'draft',
            'post_title'  => 'Draft portal ' . $this->unique,
            'post_name'   => 'cpms-patient-portal',
        ]);

        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'page fixture must exist for ' . $pageId);
        self::assertSame('draft', (string) get_post($pageId)->post_status, 'status fixture actual: ' . var_export(get_post($pageId)->post_status, true));
        update_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, '1');
        self::assertSame('1', get_post_meta($pageId, DeleteTargets::PAGE_CREATED_META, true), 'marked fixture actual');
        update_option($option, $pageId, false);

        $report = $this->runFullModeWithPages([$option => 'cpms-patient-portal']);

        self::assertSame(0, (int) $report['pages'], 'deleted pages actual: ' . var_export($report['pages'], true));
        self::assertInstanceOf(\WP_Post::class, get_post($pageId), 'a recorded+marked draft page must survive');
        self::assertContains($pageId, (array) $report['pages_kept'], 'kept list actual: ' . var_export($report['pages_kept'], true));
    }

    private function runFullModeWithPages(array $page_options): array
    {
        global $wpdb;

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        return (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => $page_options,
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();
    }
}
