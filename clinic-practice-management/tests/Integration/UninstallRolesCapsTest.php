<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T10 — نقش‌ها و قابلیت‌ها در حالت کامل (D5c).
 *
 * پنج نقشِ CPMS حذف می‌شوند و قابلیت‌های CPMS از هر نقشی که آن‌ها را گرفته
 * برداشته می‌شود؛ قابلیت‌های بیگانه و نقش‌های بیگانه دست‌نخورده می‌مانند.
 */
final class UninstallRolesCapsTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const CPMS_ROLES = ['cpms_patient', 'cpms_secretary', 'cpms_doctor', 'cpms_accountant', 'cpms_manager'];

    private string $tablePrefix = '';
    private string $optionPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;

        $unique             = bin2hex(random_bytes(6));
        $this->tablePrefix  = $wpdb->prefix . 'un' . $unique . '_cpms_';
        $this->optionPrefix = 'cpms_' . $unique . '_';
    }

    protected function tearDown(): void
    {
        delete_option(DeleteModeResolver::OPTION_SETTING);
        delete_option(DeleteModeResolver::OPTION_ARMED);

        parent::tearDown();
    }

    public function testFiveRolesAreRemovedAndCpmsCapsAreStrippedEverywhereElse(): void
    {
        global $wpdb;

        foreach (self::CPMS_ROLES as $role) {
            if (get_role($role) === null) {
                add_role($role, $role, [RolesAndCapabilities::PATIENT_READ]);
            }
        }

        $administrator = get_role('administrator');
        self::assertNotNull($administrator, 'the administrator role must exist');
        $administrator->add_cap(RolesAndCapabilities::CONFIG);
        $administrator->add_cap(RolesAndCapabilities::SMS_CONFIG);

        $editor = get_role('editor');
        self::assertNotNull($editor, 'the editor role must exist');
        $editor->add_cap(RolesAndCapabilities::APPT_READ);

        // پیش‌شرط‌ها: نقش‌ها و قابلیت‌ها واقعاً وجود دارند.
        foreach (self::CPMS_ROLES as $role) {
            self::assertNotNull(get_role($role), 'role fixture ' . $role . ' must exist before the run');
        }
        self::assertTrue($administrator->has_cap(RolesAndCapabilities::CONFIG), 'administrator cpms_config before');
        self::assertTrue($administrator->has_cap('manage_options'), 'administrator manage_options before');
        self::assertTrue($editor->has_cap(RolesAndCapabilities::APPT_READ), 'editor cpms_appt_read before');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . bin2hex(random_bytes(4)) . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
        ]))->run();

        foreach (self::CPMS_ROLES as $role) {
            self::assertNull(get_role($role), 'role ' . $role . ' must be removed');
        }
        self::assertGreaterThanOrEqual(5, (int) $report['roles'], 'removed role count');

        $administratorAfter = get_role('administrator');
        self::assertNotNull($administratorAfter, 'the administrator role must stay');
        self::assertFalse(
            $administratorAfter->has_cap(RolesAndCapabilities::CONFIG),
            'cpms_config must be removed from administrator'
        );
        self::assertFalse(
            $administratorAfter->has_cap(RolesAndCapabilities::SMS_CONFIG),
            'cpms_sms_config must be removed from administrator'
        );
        self::assertFalse(
            $administratorAfter->has_cap(RolesAndCapabilities::PATIENT_READ),
            'cpms_patient_read must be removed from administrator'
        );
        self::assertTrue(
            $administratorAfter->has_cap('manage_options'),
            'an unrelated capability must stay on administrator'
        );

        $editorAfter = get_role('editor');
        self::assertNotNull($editorAfter, 'the editor role must stay');
        self::assertFalse($editorAfter->has_cap(RolesAndCapabilities::APPT_READ), 'cpms_appt_read must be removed from editor');
        self::assertTrue($editorAfter->has_cap('edit_posts'), 'an unrelated capability must stay on editor');
        self::assertGreaterThanOrEqual(3, (int) $report['caps'], 'removed capability count');
    }
}
