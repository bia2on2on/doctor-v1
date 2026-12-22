<?php
/**
 * C3 — the owner's wording rule: no user-visible text says «سازمان» and the
 * manager role label does not use «مدیر کلینیک».
 *
 * Contract under test: the management portal shell, the five hidden
 * organization/clinic pages and the roles page render, as a manager and as an
 * administrator, without either phrase in the returned HTML. Product wording is
 * asserted on the real render paths (no string tables, no mocks): a regression
 * re-introducing the words fails here and names the page.
 *
 * Stored row data is out of scope: an Organization row name that a site itself
 * entered is data, not product text (the historical migration seeds
 * «سازمان پیش‌فرض» only when the first Clinic had no name).
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicManagementPage;
use ClinicCore\Admin\FacilitySetupPage;
use ClinicCore\Admin\OrganizationManagerBootstrapPage;
use ClinicCore\Admin\OrganizationManagerMembershipPage;
use ClinicCore\Admin\OrganizationManagerPage;
use ClinicCore\Admin\RoleCapabilitiesPage;
use ClinicCore\Application\Onboarding\FacilitySetupService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\ManagementPortalShell;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

final class VisibleTextNoOrganizationTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const FORBIDDEN = array('سازمان', 'مدیر کلینیک');

    /** @var list<int> */
    private array $orgs = array();

    private int $admin_id = 0;

    private int $manager_id = 0;

    private int $org = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();

        $this->admin_id   = self::factory()->user->create(array('role' => 'administrator'));
        $this->manager_id = $this->make_user('c3_visible_mgr');
        cpms_test_seed_membership($this->manager_id, 1, RolesAndCapabilities::ROLE_MANAGER);
        $this->org = $this->fresh_org('کلینیک نمونه');
        $this->seed_org_membership($this->org, $this->manager_id);
    }

    protected function tearDown(): void
    {
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        App::settingsFactory()->reset();
        wp_set_current_user(0);
        $_GET = array();
        foreach ($this->orgs as $org) {
            $this->purge_organization($org);
        }
        $this->orgs = array();
        parent::tearDown();
    }

    public function test_management_portal_shell_uses_the_new_words(): void
    {
        $html = $this->render_portal($this->manager_id, array(ManagementPortalShell::ORG_PARAM => (string) $this->org));
        $this->assert_no_forbidden_words($html, 'management portal shell');
    }

    public function test_hidden_organization_pages_use_the_new_words(): void
    {
        // The bootstrap page is administrator-only by design (manage_options);
        // the other hidden pages are reachable by the manager as well.
        $pages = array(
            'cpms-organizations'                  => array(static fn () => OrganizationManagerPage::render(), true),
            'cpms-organization-managers'          => array(static fn () => OrganizationManagerMembershipPage::render(), true),
            'cpms-organization-manager-bootstrap' => array(static fn () => OrganizationManagerBootstrapPage::render(), false),
            'cpms-clinic-management'              => array(static fn () => ClinicManagementPage::render(), true),
            'cpms-facility-setup'                 => array(static fn () => FacilitySetupPage::render(), true),
        );
        foreach ($pages as $slug => $spec) {
            list($render, $manager_can_open) = $spec;
            $html = $this->render_as($this->admin_id, $render, array('organization_id' => (string) $this->org));
            $this->assert_no_forbidden_words($html, 'page ' . $slug . ' (administrator)');

            if (!$manager_can_open) {
                continue;
            }
            $html = $this->render_as($this->manager_id, $render, array('organization_id' => (string) $this->org));
            $this->assert_no_forbidden_words($html, 'page ' . $slug . ' (manager)');
        }
    }

    public function test_roles_page_uses_the_new_words(): void
    {
        $html = $this->render_as($this->admin_id, static fn () => RoleCapabilitiesPage::render());
        $this->assert_no_forbidden_words($html, 'page cpms-roles (administrator)');
        self::assertStringNotContainsString(
            'مدیر کلینیک',
            wp_roles()->role_names[RolesAndCapabilities::ROLE_MANAGER] ?? '',
            'the stored manager role label must be «مدیر درمانگاه»'
        );
        self::assertSame(
            'مدیر درمانگاه',
            wp_roles()->role_names[RolesAndCapabilities::ROLE_MANAGER] ?? '',
            'cpms_manager label'
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assert_no_forbidden_words(string $html, string $where): void
    {
        foreach (self::FORBIDDEN as $word) {
            self::assertStringNotContainsString(
                $word,
                $html,
                sprintf('Visible text on %s must not contain «%s»', $where, $word)
            );
        }
    }

    /**
     * @param array<string, string> $get
     */
    private function render_as(int $user_id, callable $render, array $get = array()): string
    {
        wp_set_current_user($user_id);
        ScopeContext::clear();
        App::resetScope();
        $_GET = $get;
        ob_start();
        try {
            $render();
        } finally {
            $html = (string) ob_get_clean();
            $_GET = array();
            ScopeContext::clear();
            App::resetScope();
        }

        return $html;
    }

    /**
     * @param array<string, string> $get
     */
    private function render_portal(int $user_id, array $get): string
    {
        ManagementPortalShell::ensure_portal_page();
        $_GET = $get;
        wp_set_current_user($user_id);
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/templates/management-portal-shell.php';
        } finally {
            $html = (string) ob_get_clean();
            wp_set_current_user(0);
            $_GET = array();
        }

        return $html;
    }

    private function make_user(string $login): int
    {
        $id = self::factory()->user->create(
            array(
                'role'       => 'subscriber',
                'user_login' => $login . '_' . bin2hex(random_bytes(3)),
            )
        );
        self::assertGreaterThan(0, $id, 'precondition: user created');

        return (int) $id;
    }

    private function fresh_org(string $label): int
    {
        $now      = App::db()->nowUtcSql();
        $unique   = bin2hex(random_bytes(5));
        App::db()->insert(
            'cpms_organizations',
            array(
                'name'       => $label . ' ' . $unique,
                'slug'       => 'c3-visible-org-' . $unique,
                'status'     => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            )
        );
        $org = (int) App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $org, 'precondition: organization inserted');
        $this->orgs[] = $org;

        return $org;
    }

    private function purge_organization(int $org): void
    {
        global $wpdb;
        if ($org <= 0) {
            return;
        }
        $p = $wpdb->prefix;
        $clinics = 'SELECT id FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org;
        $clinic_tables = [
            'cpms_schedule_slots',
            'cpms_schedule_exceptions',
            'cpms_schedule',
        ];
        foreach ($clinic_tables as $table) {
            $sql = 'DELETE t FROM ' . $p . $table . ' t WHERE t.clinic_id IN (' . $clinics . ')';
            $wpdb->query($sql); // phpcs:ignore
        }
        $wpdb->query( // phpcs:ignore
            'DELETE t FROM ' . $p . 'cpms_clinician_locations t JOIN ' . $p
            . 'cpms_locations l ON l.id = t.location_id JOIN ' . $p
            . 'cpms_clinics c ON c.id = l.clinic_id WHERE c.organization_id = ' . $org
        );
        $wpdb->query( // phpcs:ignore
            'DELETE mc FROM ' . $p . 'cpms_membership_capabilities mc JOIN ' . $p
            . 'cpms_clinic_memberships m ON m.id = mc.membership_id JOIN ' . $p
            . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org
        );
        $wpdb->query( // phpcs:ignore
            'DELETE ml FROM ' . $p . 'cpms_membership_locations ml JOIN ' . $p
            . 'cpms_clinic_memberships m ON m.id = ml.membership_id JOIN ' . $p
            . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org
        );
        $wpdb->query( // phpcs:ignore
            'DELETE m FROM ' . $p . 'cpms_clinic_memberships m JOIN ' . $p
            . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org
        );
        foreach (['cpms_clinicians', 'cpms_settings', 'cpms_locations'] as $table) {
            $sql = 'DELETE t FROM ' . $p . $table . ' t WHERE t.clinic_id IN (' . $clinics . ')';
            $wpdb->query($sql); // phpcs:ignore
        }
        $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- runtime-prefixed teardown SQL.
            'DELETE FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org
        );
        $wpdb->query( // phpcs:ignore
            'DELETE c FROM ' . $p . 'cpms_organization_membership_capabilities c JOIN ' . $p
            . 'cpms_organization_memberships m ON m.id = c.membership_id '
            . 'WHERE m.organization_id = ' . $org
        );
        $org_sql = 'DELETE FROM ' . $p . 'cpms_organization_memberships '
            . 'WHERE organization_id = ' . $org;
        $wpdb->query($org_sql); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $p . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore
        delete_option(FacilitySetupService::OPTION_PREFIX . $org);
    }

    private function seed_org_membership(int $org, int $user_id): void
    {
        $now = App::db()->nowUtcSql();
        App::db()->insert(
            'cpms_organization_memberships',
            array(
                'organization_id'      => $org,
                'wp_user_id'           => $user_id,
                'role_key'             => 'organization_manager',
                'status'               => 'active',
                'created_by_wp_user_id' => $user_id,
                'created_at'           => $now,
                'updated_at'           => $now,
            )
        );
        self::assertGreaterThan(0, (int) App::db()->wpdb_last_insert_id(), 'precondition: organization membership');
    }
}
