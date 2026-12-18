<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicManagementPage;
use ClinicCore\Admin\Compatibility\WooCommerceAdminAccess;
use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\CustomRoleDefinitionsPage;
use ClinicCore\Admin\FacilitySetupPage;
use ClinicCore\Admin\FinanceDelegationPage;
use ClinicCore\Admin\OrganizationManagerMembershipPage;
use ClinicCore\Admin\OrganizationManagerPage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * M13 coexistence — the shared landing page and the Organization/Clinic-scoped screens.
 *
 * Live evidence on main 9301a2e0 with WooCommerce 11.4.1 active:
 *  - the shared landing slug cpms-dashboard answered 302 to My Account for secretary,
 *    doctor and accountant, while the same URL answered 200 without WooCommerce (the
 *    landing row is registered top-level with the container capability 'read', but the
 *    allowlist maps the slug to the page capability, which those roles do not hold);
 *  - six screens registered with 'read' (finance-delegation, organizations,
 *    clinic-management, organization-managers, facility-setup, custom-roles) were
 *    redirected as well, because the allowlist does not carry them.
 *
 * Contract proven here: the landing page is relaxed for an account that holds a
 * capability gating a menu page, and only there; each scoped screen is relaxed for a
 * durable Organization or Clinic membership that the page's own service already
 * recognizes, and only there; a shop customer, an anonymous request, an unknown
 * selector, an unregistered row and a failed probe keep WooCommerce's verdict.
 */
final class WooCommerceAdminAccessScopedPagesTest extends WP_UnitTestCase
{
    /** slug => the class::menu() that registers it (production registration). */
    private const MENU_OWNER = [
        'cpms-organizations'         => [OrganizationManagerPage::class, 'menu'],
        'cpms-clinic-management'     => [ClinicManagementPage::class, 'menu'],
        'cpms-organization-managers' => [OrganizationManagerMembershipPage::class, 'menu'],
        'cpms-facility-setup'        => [FacilitySetupPage::class, 'menu'],
        'cpms-finance-delegation'    => [FinanceDelegationPage::class, 'menu'],
        'cpms-custom-roles'          => [CustomRoleDefinitionsPage::class, 'menu'],
    ];

    /** @var array<string,mixed> */
    private array $globals_backup = [];

    private int $organization_id = 0;

    /** @var list<int> */
    private array $clinic_ids = [];

    /** @var list<int> */
    private array $membership_ids = [];

    /** @var list<int> */
    private array $organization_membership_ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();

        foreach ([
            'pagenow', '_GET', 'menu', 'submenu', 'admin_page_hooks',
            '_registered_pages', '_parent_pages', '_wp_submenu_nopriv', '_wp_real_parent_file',
        ] as $key) {
            $this->globals_backup[$key] = $GLOBALS[$key] ?? null;
        }

        global $wpdb;
        $this->organization_id = (int) $wpdb->get_var(
            'SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics LIMIT 1'
        );
        self::assertGreaterThan(0, $this->organization_id, 'organization must exist for the scoped fixtures');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($_GET['page'], $GLOBALS['pagenow']);

        $db = App::db();
        foreach ($this->organization_membership_ids as $membership_id) {
            $db->query('DELETE FROM ' . $db->table('cpms_organization_memberships') . ' WHERE id = %d', [$membership_id]);
        }
        foreach ($this->membership_ids as $membership_id) {
            $db->query('DELETE FROM ' . $db->table('cpms_clinic_memberships') . ' WHERE id = %d', [$membership_id]);
        }
        foreach ($this->clinic_ids as $clinic_id) {
            $db->query('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinic_id]);
        }

        App::resetScope();

        foreach ($this->globals_backup as $key => $value) {
            if (null === $value) {
                unset($GLOBALS[$key]);
                continue;
            }
            $GLOBALS[$key] = $value;
        }

        parent::tearDown();
    }

    // ============================ helpers ============================

    /**
     * Throwaway role/user holding `read` plus exactly the listed capabilities.
     *
     * @param list<string> $capabilities
     */
    private function user_holding(array $capabilities): int
    {
        sort($capabilities);
        $role_key = 'cpms_scope_probe_' . substr(md5(implode(',', $capabilities)), 0, 8);
        if (null === get_role($role_key)) {
            $caps = ['read' => true];
            foreach ($capabilities as $capability) {
                $caps[$capability] = true;
            }
            add_role($role_key, 'CPMS scoped probe', $caps);
        }

        return (int) self::factory()->user->create(['role' => $role_key]);
    }

    /** A shop customer: the WordPress customer role carries `read` and nothing else CPMS. */
    private function customer(): int
    {
        return (int) self::factory()->user->create(['role' => 'customer']);
    }

    private function resetMenuGlobals(): void
    {
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['_wp_submenu_nopriv'] = [];
        CpmsAdminMenu::reset_hidden_rows();
    }

    /**
     * Simulates the wp-admin request the policy evaluates, with the real page registration.
     *
     * @param mixed $page
     * @param list<string> $slugs
     */
    private function serve_admin_request(string $screen, $page, array $slugs): void
    {
        $GLOBALS['pagenow'] = $screen;
        if (is_string($page)) {
            $_GET['page'] = $page;
        } else {
            unset($_GET['page']);
        }

        $this->resetMenuGlobals();
        // The shared container (top-level menu row) is part of each wp-admin request.
        CpmsAdminMenu::menu();
        foreach ($slugs as $slug) {
            call_user_func(self::MENU_OWNER[$slug]);
        }
    }

    /** WooCommerce's own call site: apply_filters( 'woocommerce_prevent_admin_access', $prevent ). */
    private function verdict(): bool
    {
        return (bool) apply_filters(WooCommerceAdminAccess::FILTER, true);
    }

    /** Active Organization membership for an organization manager. */
    private function organization_manager(int $user_id, string $status = 'active'): void
    {
        $db = App::db();
        $now = $db->nowUtcSql();
        $db->insert('cpms_organization_memberships', [
            'organization_id'       => $this->organization_id,
            'wp_user_id'            => $user_id,
            'role_key'              => 'organization_manager',
            'status'                => $status,
            'created_by_wp_user_id' => $user_id,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);
        $this->organization_membership_ids[] = (int) $db->wpdb_last_insert_id();
    }

    /** Clinic row used by the Clinic-scoped fixtures. */
    private function make_clinic(): int
    {
        $db = App::db();
        $now = $db->nowUtcSql();
        $slug = 'scope-' . bin2hex(random_bytes(4));
        $db->query(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [$this->organization_id, 'Scope Clinic ' . $slug, $slug, 'Asia/Tehran', $now, $now]
        );
        $clinic_id = (int) $db->wpdb_last_insert_id();
        $this->clinic_ids[] = $clinic_id;

        return $clinic_id;
    }

    /** Active Clinic membership carrying the manager preset (which holds the page capability). */
    private function clinic_manager(int $user_id): int
    {
        $clinic_id = $this->make_clinic();
        $membership_id = (int) App::membership_service()->create_membership(
            $clinic_id,
            $user_id,
            RolesAndCapabilities::ROLE_MANAGER
        );
        $this->membership_ids[] = $membership_id;

        return $clinic_id;
    }

    // ============================ landing page ============================

    public function testSecretaryLandingIsRelaxedWhileTheThirdPartyPolicyIsActive(): void
    {
        $user = $this->user_holding([RolesAndCapabilities::QUEUE_READ, RolesAndCapabilities::PATIENT_READ]);
        wp_set_current_user($user);
        $this->serve_admin_request('admin.php', 'cpms-dashboard', []);

        self::assertFalse(
            $this->verdict(),
            'a staff account holding a capability that gates a menu page must reach the shared landing page'
        );
    }

    public function testCustomerLandingKeepsTheThirdPartyVerdict(): void
    {
        wp_set_current_user($this->customer());
        $this->serve_admin_request('admin.php', 'cpms-dashboard', []);

        self::assertTrue($this->verdict(), 'an account holding the container capability only keeps the policy verdict');
    }

    public function testAnonymousLandingKeepsTheThirdPartyVerdict(): void
    {
        wp_set_current_user(0);
        $this->serve_admin_request('admin.php', 'cpms-dashboard', []);

        self::assertTrue($this->verdict());
    }

    public function testLandingOnAnotherScreenKeepsTheThirdPartyVerdict(): void
    {
        wp_set_current_user($this->user_holding([RolesAndCapabilities::QUEUE_READ]));
        $this->serve_admin_request('edit.php', 'cpms-dashboard', []);

        self::assertTrue($this->verdict(), 'the exception is limited to the admin.php screen');
    }

    public function testDecideLandingKeepsTheVerdictWhileTheRowIsNotRegistered(): void
    {
        self::assertTrue(
            WooCommerceAdminAccess::decide_landing(true, 'admin.php', 'cpms-dashboard', true, false, true, false)
        );
        self::assertFalse(
            WooCommerceAdminAccess::decide_landing(true, 'admin.php', 'cpms-dashboard', true, false, true, true)
        );
        self::assertTrue(
            WooCommerceAdminAccess::decide_landing(true, 'admin.php', 'cpms-dashboard', true, false, false, true)
        );
        self::assertTrue(
            WooCommerceAdminAccess::decide_landing(true, 'admin.php', 'cpms-dashboard', false, false, true, true)
        );
    }

    // ============================ scoped screens ============================

    /**
     * @return array<string,array{0:string}>
     */
    public static function scopedSlugProvider(): array
    {
        $cases = [];
        foreach (['cpms-organizations', 'cpms-clinic-management', 'cpms-organization-managers', 'cpms-facility-setup', 'cpms-finance-delegation', 'cpms-custom-roles'] as $slug) {
            $cases[$slug] = [$slug];
        }

        return $cases;
    }

    /** @dataProvider scopedSlugProvider */
    public function testCustomerKeepsTheVerdictOnScopedScreens(string $slug): void
    {
        wp_set_current_user($this->customer());
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertTrue($this->verdict(), 'a shop customer with no membership keeps the third-party verdict on ' . $slug);
    }

    /** @dataProvider scopedSlugProvider */
    public function testScopedScreenWithoutMembershipKeepsTheVerdictForAPlainSubscriber(string $slug): void
    {
        wp_set_current_user((int) self::factory()->user->create(['role' => 'subscriber']));
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertTrue($this->verdict());
    }

    /** @dataProvider scopedSlugProvider */
    public function testScopedScreenWithAnUnknownSelectorKeepsTheVerdict(string $slug): void
    {
        wp_set_current_user($this->customer());
        $this->serve_admin_request('admin.php', 'cpms-not-a-page', [$slug]);

        self::assertTrue($this->verdict(), 'a selector outside the closed registry keeps the verdict');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function organizationScopedSlugProvider(): array
    {
        return [
            'cpms-organizations'         => ['cpms-organizations'],
            'cpms-clinic-management'     => ['cpms-clinic-management'],
            'cpms-organization-managers' => ['cpms-organization-managers'],
            'cpms-facility-setup'        => ['cpms-facility-setup'],
        ];
    }

    /** @dataProvider organizationScopedSlugProvider */
    public function testOrganizationManagerReachesTheOrganizationScopedScreen(string $slug): void
    {
        $user = $this->user_holding([]);
        $this->organization_manager($user);
        wp_set_current_user($user);
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertFalse(
            $this->verdict(),
            'an active Organization manager membership must reach ' . $slug
        );
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function clinicScopedSlugProvider(): array
    {
        return [
            'cpms-finance-delegation' => ['cpms-finance-delegation'],
            'cpms-custom-roles'       => ['cpms-custom-roles'],
        ];
    }

    /** @dataProvider clinicScopedSlugProvider */
    public function testClinicManagerReachesTheClinicScopedScreen(string $slug): void
    {
        $user = $this->user_holding([]);
        $this->clinic_manager($user);
        wp_set_current_user($user);
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertFalse($this->verdict(), 'an active Clinic manager membership must reach ' . $slug);
    }

    /** @dataProvider organizationScopedSlugProvider */
    public function testSuspendedOrganizationMembershipKeepsTheVerdict(string $slug): void
    {
        $user = $this->user_holding([]);
        $this->organization_manager($user, 'suspended');
        wp_set_current_user($user);
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertTrue($this->verdict(), 'a deactivated Organization membership keeps the verdict on ' . $slug);
    }

    /** @dataProvider clinicScopedSlugProvider */
    public function testClinicMembershipInAnotherScopeKeepsTheVerdict(string $slug): void
    {
        // A membership whose preset carries no page capability: the Clinic staff preset.
        $user = $this->user_holding([]);
        $clinic_id = $this->make_clinic();
        $membership_id = (int) App::membership_service()->create_membership(
            $clinic_id,
            $user,
            RolesAndCapabilities::ROLE_SECRETARY
        );
        $this->membership_ids[] = $membership_id;
        wp_set_current_user($user);
        $this->serve_admin_request('admin.php', $slug, [$slug]);

        self::assertTrue($this->verdict(), 'a membership without the page capability keeps the verdict on ' . $slug);
    }

    public function testScopedDecisionKeepsTheVerdictWhenTheProbeFails(): void
    {
        self::assertTrue(
            WooCommerceAdminAccess::decide_scoped(true, 'admin.php', 'cpms-organizations', true, true, false)
        );
        self::assertTrue(
            WooCommerceAdminAccess::decide_scoped(true, 'admin.php', 'cpms-organizations', true, false, true)
        );
        self::assertFalse(
            WooCommerceAdminAccess::decide_scoped(true, 'admin.php', 'cpms-organizations', true, true, true)
        );
    }

    public function testProbeOfAnAnonymousAccountIsClosed(): void
    {
        self::assertFalse(WooCommerceAdminAccess::scoped_authority('cpms-organizations', 0));
        self::assertFalse(WooCommerceAdminAccess::scoped_authority('cpms-dashboard', 1));
    }

    // ============================ registry shape ============================

    public function testScopedRegistryHoldsTheSixScreensAndTheAllowlistIsUnchanged(): void
    {
        self::assertSame(
            [
                'cpms-finance-delegation',
                'cpms-organizations',
                'cpms-clinic-management',
                'cpms-organization-managers',
                'cpms-facility-setup',
                'cpms-custom-roles',
            ],
            array_keys(WooCommerceAdminAccess::SCOPED_PAGES)
        );
        self::assertCount(17, WooCommerceAdminAccess::PAGES);
        self::assertArrayNotHasKey('cpms-dashboard', WooCommerceAdminAccess::SCOPED_PAGES);
        self::assertSame('cpms-dashboard', WooCommerceAdminAccess::LANDING_SLUG);
    }
}
