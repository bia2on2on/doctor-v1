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
 * T8 — صفحه‌های پورتال در حالت کامل (D5e).
 *
 * فقط صفحه‌ای حذف می‌شود که Option به آن اشاره دارد، منتشرشده است و اسلاگش با
 * اسلاگِ ثبت‌شدهٔ افزونه یکی است. صفحهٔ بیگانه (اسلاگ دیگر) و صفحهٔ منتشرنشده
 * می‌مانند.
 */
final class UninstallExecutorPagesTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $tablePrefix = '';
    private string $optionPrefix = '';

    /** @var list<string> */
    private array $createdOptions = [];

    protected function setUp(): void
    {
        parent::setUp();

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
        delete_option(DeleteModeResolver::OPTION_SETTING);
        delete_option(DeleteModeResolver::OPTION_ARMED);

        parent::tearDown();
    }

    public function testOnlyThePluginPortalPageIsForceDeletedAndForeignPagesStay(): void
    {
        global $wpdb;

        $portalOption = 'cpms_patient_portal_page_id';
        $staffOption = 'cpms_staff_portal_page_id';
        $this->createdOptions[] = $portalOption;
        $this->createdOptions[] = $staffOption;

        $portalId = self::factory()->post->create([
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Patient Portal ' . $this->unique,
            'post_name'   => 'cpms-patient-portal',
        ]);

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
        update_option('cpms_doctor_portal_page_id', $draftId, false);
        $this->createdOptions[] = 'cpms_doctor_portal_page_id';

        self::assertInstanceOf(\WP_Post::class, get_post($portalId), 'portal page fixture must exist');
        self::assertInstanceOf(\WP_Post::class, get_post($foreignId), 'foreign page fixture must exist');
        self::assertInstanceOf(\WP_Post::class, get_post($draftId), 'draft page fixture must exist');
        self::assertSame('publish', get_post_status($portalId), 'portal page must be published');
        self::assertSame('draft', get_post_status($draftId), 'draft page must not be published');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => DeleteTargets::PAGE_OPTIONS,
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertSame(1, (int) $report['pages'], 'exactly the matching portal page must be deleted');
        self::assertFalse(get_post($portalId), 'the portal page must be force-deleted');
        self::assertFalse(
            get_post_meta($portalId, '_wp_trash_meta_status', true),
            'the portal page must not be trashed first'
        );
        self::assertInstanceOf(\WP_Post::class, get_post($foreignId), 'a page with a foreign slug must stay');
        self::assertInstanceOf(\WP_Post::class, get_post($draftId), 'an unpublished page must stay');
    }
}
