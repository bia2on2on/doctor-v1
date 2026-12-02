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
}
