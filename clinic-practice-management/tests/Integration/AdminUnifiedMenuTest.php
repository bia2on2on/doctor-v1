<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicManagementPage;
use ClinicCore\Admin\ClinicReceptionRecoveryPage;
use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Admin\CustomRoleDefinitionsPage;
use ClinicCore\Admin\DoctorDashboardPage;
use ClinicCore\Admin\DoctorHandwritingPage;
use ClinicCore\Admin\FacilitySetupPage;
use ClinicCore\Admin\FinanceDelegationPage;
use ClinicCore\Admin\FirstPracticeSetupPage;
use ClinicCore\Admin\LocationAdminPage;
use ClinicCore\Admin\OrganizationManagerBootstrapPage;
use ClinicCore\Admin\OrganizationManagerMembershipPage;
use ClinicCore\Admin\OrganizationManagerPage;
use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Admin\PatientCsvImportPage;
use ClinicCore\Admin\PrescriptionPrintPage;
use ClinicCore\Admin\PublicShortcodeAdminPage;
use ClinicCore\Admin\RoleCapabilitiesPage;
use ClinicCore\Admin\SecretaryFinancePage;
use ClinicCore\Admin\SecretaryQueuePage;
use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\SmsSettingsPage;
use ClinicCore\Admin\StaffManagementPage;
use ClinicCore\Admin\SystemPage;
use ClinicCore\Admin\Compatibility\WooCommerceAdminAccess;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * B-1 — «یک منوی واحد» و رَجیستری صفحات CPMS.
 *
 * قراردادهای تثبیت‌شده:
 *  1. دقیقاً **یک** Top-Level برای CPMS در wp-admin وجود دارد («مدیریت مطب»).
 *  2. هر صفحهٔ ثبت‌شدهٔ CPMS (طبق `CpmsAdminMenu::PAGES`) زیرِ همان والد ثبت
 *     می‌شود؛ هیچ صفحه‌ای در «تنظیمات»/«ابزارها» ثبت نمی‌شود.
 *  3. capability والد (ظرف) هرگز جای capability صفحه را نمی‌گیرد.
 *  4. رَجیستری (برچسب/بخش/capability) با ثبتِ واقعیِ هر صفحه یکی است.
 *  5. زیرمنوی قابل‌مشاهده کوتاه و بخش‌محور است؛ صفحات جزئی ثبت‌شده‌اند اما
 *     از «ناوبری بخش‌ها» و URL مستقیم در دسترس‌اند.
 */
final class AdminUnifiedMenuTest extends WP_UnitTestCase
{
    /**
     * صفحهٔ پورتال مستقل بیمار در wp-admin — عمداً بیرونِ منوی مدیریتی.
     *
     * این تنها اسلاگِ cpms- است که Top-Level می‌ماند چون ورودیِ نقشِ بیمار در
     * wp-admin است (portal، نه صفحهٔ مدیریتی). هر اسلاگِ دیگر باید عضو رَجیستری
     * و زیرِ «مدیریت مطب» باشد.
     *
     * @var list<string>
     */
    private const NON_ADMIN_PORTAL_SLUGS = ['cpms-patient'];

    /**
     * The three pages that register through CpmsAdminMenu::doctor_page_capability().
     * The wrapper widens a page for a manager who practises, so it is accepted for
     * these slugs and refused anywhere else (access review 011, Q4).
     *
     * @var list<string>
     */
    private const DOCTOR_PAGE_SLUGS = ['cpms-doctor', 'cpms-handwriting', 'cpms-prescription-print'];

    /** @var array<string, mixed> */
    private array $backup = [];

    private int $admin = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (get_role('no_caps_probe') === null) {
            add_role('no_caps_probe', 'no caps', []);
        }
        foreach (['menu', 'submenu', '_parent_pages', '_registered_pages', '_wp_submenu_nopriv'] as $key) {
            $this->backup[$key] = $GLOBALS[$key] ?? null;
        }
        $this->admin = (int) self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($_GET['page']);
        foreach ($this->backup as $key => $value) {
            if ($value === null) {
                unset($GLOBALS[$key]);
                continue;
            }
            $GLOBALS[$key] = $value;
        }
        parent::tearDown();
    }

    /**
     * کاربری که **همهٔ** capabilityهای رَجیستری را دارد.
     *
     * WordPress برای هر زیرمنو capability همان آیتم را می‌سنجد و اگر کاربر آن را
     * نداشته باشد هیچ ردیفی ثبت نمی‌کند (`$_wp_submenu_nopriv`). پس برای سنجشِ
     * کاملِ ثبت‌ها، کاربرِ جامع لازم است — نه Administratorِ خالی (که عمداً
     * `cpms_patient_read` و مانند آن را ندارد).
     */
    private function signInWithAllCapabilities(): int
    {
        $capabilities = ['read' => true];
        foreach (CpmsAdminMenu::PAGES as $page) {
            $capabilities[(string) $page[2]] = true;
        }
        $role = 'cpms_all_pages_' . substr(md5((string) wp_rand()), 0, 8);
        add_role($role, 'CPMS all pages', $capabilities);
        $user = (int) self::factory()->user->create(['role' => $role]);
        wp_set_current_user($user);

        return $user;
    }

    private function registerEveryCpmsPage(bool $full_access = true): void
    {
        if ($full_access) {
            $this->signInWithAllCapabilities();
        }

        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['_parent_pages'] = [];
        $GLOBALS['_registered_pages'] = [];
        CpmsAdminMenu::reset_hidden_rows();

        CpmsAdminMenu::menu();
        CpmsSetupWizard::menu();
        StaffManagementPage::menu();
        FirstPracticeSetupPage::menu();
        OrganizationManagerPage::menu();
        OrganizationManagerBootstrapPage::menu();
        OrganizationManagerMembershipPage::menu();
        FacilitySetupPage::menu();
        ClinicManagementPage::menu();
        LocationAdminPage::menu();
        SettingsAdmin::menu();
        SystemPage::menu();
        ClinicianAdminPage::menu();
        RoleCapabilitiesPage::menu();
        FinanceDelegationPage::menu();
        CustomRoleDefinitionsPage::menu();
        PrescriptionPrintPage::menu();
        SmsSettingsPage::menu();
        SecretaryQueuePage::menu();
        SecretaryFinancePage::menu();
        \ClinicCore\Admin\ReportsAdminPage::menu();
        DoctorDashboardPage::menu();
        DoctorHandwritingPage::menu();
        PatientAdminPage::menu();
        PatientCsvImportPage::menu();
        ClinicReceptionRecoveryPage::menu();
        PublicShortcodeAdminPage::menu();
        CpmsAdminMenu::order_submenu();
        // پنهان‌سازیِ نمایشی در محیطِ واقعی روی `admin_head` انجام می‌شود؛ همان
        // گامِ هستهٔ محصول را عیناً صدا می‌زنیم تا ادعای «زیرمنوی کوتاه» با رفتارِ
        // واقعی سنجیده شود، نه با یک وضعیتِ ساختگیِ تست.
        CpmsAdminMenu::prune_hidden_submenu_rows();
    }

    /** @return list<string> */
    private function cpmsTopLevelSlugs(): array
    {
        $slugs = [];
        foreach ((array) $GLOBALS['menu'] as $item) {
            $slug = is_array($item) ? (string) ($item[2] ?? '') : '';
            if (str_starts_with($slug, 'cpms-')) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /** @return list<string> */
    private function submenuSlugs(string $parent): array
    {
        $slugs = [];
        foreach ((array) ($GLOBALS['submenu'][$parent] ?? []) as $row) {
            $slugs[] = (string) ($row[2] ?? '');
        }

        return $slugs;
    }

    // ------------------------------------------------------------------
    // 1) یک Top-Level
    // ------------------------------------------------------------------

    public function testReceptionRecoveryRegistersItsHooksDuringBootstrap(): void
    {
        self::assertNotFalse(has_action('admin_menu', [ClinicReceptionRecoveryPage::class, 'menu']));
        self::assertNotFalse(has_action('admin_post_cpms_reception_recovery_assign', [ClinicReceptionRecoveryPage::class, 'handle_assign']));
    }

    public function testRoleMenusOnlyShowCapabilitiesHeldByTheActor(): void
    {
        RolesAndCapabilities::register();
        foreach ([RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_ACCOUNTANT, RolesAndCapabilities::ROLE_MANAGER] as $role) {
            $user = (int) self::factory()->user->create(['role' => $role]);
            wp_set_current_user($user);
            $GLOBALS['_wp_submenu_nopriv'] = [];
            $this->registerEveryCpmsPage(false);
            foreach ((array) ($GLOBALS['menu'] ?? []) as $row) {
                if (is_array($row) && ($row[2] ?? '') === CpmsAdminMenu::parent_slug()) {
                    self::assertTrue(current_user_can((string) $row[1]));
                }
            }
            foreach ((array) ($GLOBALS['submenu'][CpmsAdminMenu::parent_slug()] ?? []) as $row) {
                if (is_array($row) && isset(CpmsAdminMenu::PAGES[$row[2] ?? ''])) {
                    self::assertTrue(current_user_can((string) $row[1]));
                }
            }

            $target = $this->topLevelClickTarget();
            self::assertNotNull($target, "{$role}: the container needs a submenu target");
            $old_plugin_page = $GLOBALS['plugin_page'] ?? null;
            $old_pagenow = $GLOBALS['pagenow'] ?? null;
            $GLOBALS['plugin_page'] = $target;
            $GLOBALS['pagenow'] = 'admin.php';
            $opens = user_can_access_admin_page();
            $GLOBALS['plugin_page'] = $old_plugin_page;
            $GLOBALS['pagenow'] = $old_pagenow;
            self::assertTrue($opens, "{$role}: the top-level click target must open");
            self::assertArrayHasKey($target, WooCommerceAdminAccess::PAGES, "{$role}: the top-level click target must be a registry page");
            self::assertFalse($this->wooCommerceVerdict($target), "{$role}: WooCommerce must not redirect the top-level click");

            if (current_user_can(RolesAndCapabilities::CONFIG)) {
                self::assertSame(CpmsAdminMenu::PAGE_SLUG, $target, "{$role}: a config actor lands on the dashboard");

                continue;
            }

            ob_start();
            CpmsAdminMenu::render_landing();
            $html = (string) ob_get_clean();
            self::assertStringContainsString('مدیریت مطب', $html, "{$role}: the landing page must render");
            self::assertStringNotContainsString('دسترسی ندارید', $html, "{$role}: the landing page must not deny");
        }
    }

    private function wooCommerceVerdict(string $slug): bool
    {
        return WooCommerceAdminAccess::decide(
            true,
            'admin.php',
            $slug,
            true,
            WooCommerceAdminAccess::PAGES,
            static fn (string $capability): bool => current_user_can($capability),
            static fn (string $page, string $capability): bool => WooCommerceAdminAccess::is_registered_page($page, $capability)
        );
    }

    /**
     * menu-header.php links a top-level entry to $submenu[<parent>][0][2].
     */
    private function topLevelClickTarget(): ?string
    {
        $rows = $GLOBALS['submenu'][CpmsAdminMenu::parent_slug()] ?? [];
        if (!is_array($rows) || [] === $rows) {
            return null;
        }

        $first = array_values($rows)[0] ?? null;
        if (!is_array($first) || !isset($first[2]) || !is_string($first[2])) {
            return null;
        }

        return $first[2];
    }

    public function testAdministratorTopLevelClickLandsOnTheDashboard(): void
    {
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['_wp_submenu_nopriv'] = [];
        RolesAndCapabilities::register();
        wp_set_current_user((int) self::factory()->user->create(['role' => 'administrator']));
        CpmsAdminMenu::menu();

        self::assertSame(
            CpmsAdminMenu::PAGE_SLUG,
            $this->topLevelClickTarget(),
            'administrator top-level click target must be the dashboard'
        );

        $old_plugin_page = $GLOBALS['plugin_page'] ?? null;
        $old_pagenow = $GLOBALS['pagenow'] ?? null;
        $GLOBALS['plugin_page'] = $this->topLevelClickTarget();
        $GLOBALS['pagenow'] = 'admin.php';
        $opens = user_can_access_admin_page();
        $GLOBALS['plugin_page'] = $old_plugin_page;
        $GLOBALS['pagenow'] = $old_pagenow;
        self::assertTrue($opens, 'administrator top-level click target must open');
    }

    public function testReadOnlyUserStaysUnderTheWooCommercePolicyOnTheTopLevelClick(): void
    {
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['_wp_submenu_nopriv'] = [];
        RolesAndCapabilities::register();
        wp_set_current_user((int) self::factory()->user->create(['role' => 'subscriber']));
        CpmsAdminMenu::menu();
        OrganizationManagerPage::menu();
        CpmsAdminMenu::order_submenu();

        self::assertTrue($this->wooCommerceVerdict(CpmsAdminMenu::PAGE_SLUG), 'a read-only user must stay non-exempt on the landing slug');
        $target = $this->topLevelClickTarget();
        self::assertNotNull($target, 'a read-only user still gets the read-gated row as the click target');
        self::assertTrue($this->wooCommerceVerdict((string) $target), 'a read-only user must stay non-exempt on the click target');
    }

    public static function capture_admin_die(): array
    {
        return [self::class, 'throw_admin_die'];
    }

    public static function throw_admin_die($message): void
    {
        throw new \RuntimeException(is_string($message) ? $message : '');
    }

    public function testReadOnlyUserGetsNoLandingPage(): void
    {
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['_wp_submenu_nopriv'] = [];
        RolesAndCapabilities::register();
        wp_set_current_user((int) self::factory()->user->create(['role' => 'subscriber']));
        self::assertTrue(current_user_can('read'));
        self::assertFalse(current_user_can(RolesAndCapabilities::CONFIG));

        self::assertTrue(
            WooCommerceAdminAccess::decide(
                true,
                'admin.php',
                CpmsAdminMenu::PAGE_SLUG,
                true,
                WooCommerceAdminAccess::PAGES,
                static fn (string $capability): bool => current_user_can($capability),
                static fn (string $slug, string $capability): bool => true
            ),
            'a read-only user must stay under the WooCommerce policy'
        );

        $old_plugin_page = $GLOBALS['plugin_page'] ?? null;
        $old_pagenow = $GLOBALS['pagenow'] ?? null;
        $GLOBALS['plugin_page'] = CpmsAdminMenu::PAGE_SLUG;
        $GLOBALS['pagenow'] = 'admin.php';
        $message = null;
        add_filter('wp_die_handler', [self::class, 'capture_admin_die'], PHP_INT_MAX);
        ob_start();
        try {
            CpmsAdminMenu::render_landing();
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        ob_end_clean();
        remove_filter('wp_die_handler', [self::class, 'capture_admin_die'], PHP_INT_MAX);
        $GLOBALS['plugin_page'] = $old_plugin_page;
        $GLOBALS['pagenow'] = $old_pagenow;
        self::assertNotNull($message, 'a read-only user must not receive the landing page');
        self::assertStringContainsString('دسترسی ندارید', (string) $message);
    }

    public function testExactlyOneCpmsTopLevelMenuExists(): void
    {
        $this->registerEveryCpmsPage();

        self::assertSame(
            [CpmsAdminMenu::parent_slug()],
            $this->cpmsTopLevelSlugs(),
            'تنها یک منوی Top-Level مجاز است: «مدیریت مطب»'
        );

        $container = null;
        foreach ((array) $GLOBALS['menu'] as $item) {
            if (is_array($item) && ($item[2] ?? '') === CpmsAdminMenu::parent_slug()) {
                $container = $item;
            }
        }
        self::assertNotNull($container);
        self::assertSame('مدیریت مطب', $container[0], 'عنوان منوی واحد باید «مدیریت مطب» باشد');
        self::assertSame(CpmsAdminMenu::CONTAINER_CAPABILITY, $container[1]);
    }

    public function testNoCpmsPageRegistersUnderToolsOrSettings(): void
    {
        $this->registerEveryCpmsPage();

        foreach (['tools.php', 'options-general.php'] as $parent) {
            foreach ($this->submenuSlugs($parent) as $slug) {
                self::assertStringStartsNotWith(
                    'cpms-',
                    $slug,
                    "هیچ صفحهٔ CPMS نباید در {$parent} ثبت شود"
                );
            }
        }

        // و ثبت‌کننده‌های قدیمی هم واقعاً حذف شده‌اند (نه فقط پنهان).
        $root = dirname(__DIR__, 2) . '/src/Admin';
        foreach (glob($root . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            self::assertStringNotContainsString('add_management_page', $source, basename($file));
            self::assertStringNotContainsString('add_options_page', $source, basename($file));
        }
    }

    // ------------------------------------------------------------------
    // 2) همهٔ صفحات زیرِ همان والد
    // ------------------------------------------------------------------

    public function testEveryRegisteredCpmsPageSitsBeneathTheUnifiedMenu(): void
    {
        $this->registerEveryCpmsPage();
        $parent = CpmsAdminMenu::parent_slug();

        foreach (array_keys(CpmsAdminMenu::PAGES) as $slug) {
            self::assertSame(
                $parent,
                $GLOBALS['_parent_pages'][$slug] ?? null,
                "صفحهٔ {$slug} باید زیر «مدیریت مطب» ثبت شود"
            );
            self::assertArrayHasKey(
                get_plugin_page_hookname( $slug, $parent ),
                $GLOBALS['_registered_pages'],
                "صفحهٔ {$slug} باید واقعاً ثبت شده باشد (دسترسی از URL مستقیم حفظ می‌شود)"
            );
        }
    }

    public function testHiddenPagesAreRegisteredButNotCrowdingTheSubmenu(): void
    {
        $this->registerEveryCpmsPage();
        $visible = $this->submenuSlugs(CpmsAdminMenu::parent_slug());

        self::assertSame(
            CpmsAdminMenu::visible_slugs(),
            array_values(array_filter(
                $visible,
                static fn (string $slug): bool => isset(CpmsAdminMenu::PAGES[$slug])
            )),
            'ترتیب و مجموعهٔ زیرمنوی CPMS باید دقیقاً همان بخش‌های رَجیستری باشد'
        );

        foreach (['cpms-handwriting', 'cpms-prescription-print', 'cpms-first-practice-setup', 'cpms-finance-delegation', 'cpms-custom-roles', 'cpms-shortcodes', 'cpms-organization-manager-bootstrap', 'cpms-organization-managers', 'cpms-facility-setup', 'cpms-clinic-management', 'cpms-sms', 'cpms-organizations'] as $hidden) {
            self::assertNotContains($hidden, $visible, "صفحهٔ جزئی {$hidden} نباید زیرمنوی تخت بسازد");
            self::assertArrayHasKey(
                get_plugin_page_hookname( $hidden, CpmsAdminMenu::parent_slug() ),
                $GLOBALS['_registered_pages'],
                "صفحهٔ {$hidden} باید ثبت‌شده و از URL مستقیم در دسترس بماند"
            );
        }

        self::assertLessThanOrEqual(
            16,
            count($visible),
            'زیرمنو باید بخش‌محور و کوتاه بماند (نه یک فهرست تخت بیست‌وچندآیتمی)'
        );
    }

    /**
     * رگرسیونِ واقعیِ کشف‌شده در Runtime: حذفِ زودهنگامِ ردیفِ زیرمنو، والدِ صفحه را
     * از `get_admin_page_parent()` پاک می‌کند و WordPress در `user_can_access_admin_page()`
     * دسترسیِ URL مستقیم را 403 می‌کند. پس ردیف باید تا `admin_head` باقی بماند.
     */
    public function testHiddenPagesKeepTheirRegisteredParentUntilTheAdminHeadStep(): void
    {
        $this->registerEveryCpmsPage();
        $parent = CpmsAdminMenu::parent_slug();

        // ۱) هوکِ پنهان‌سازی واقعاً به admin_head وصل است (نه یک تابعِ بی‌مصرف).
        self::assertNotFalse(
            has_action('admin_head', [CpmsAdminMenu::class, 'prune_hidden_submenu_rows']),
            'پنهان‌سازیِ نمایشی باید روی admin_head وصل باشد'
        );

        // ۲) در گامِ admin_head ردیف‌ها حذف شده‌اند، اما هر صفحهٔ پنهان همچنان
        //    با hooknameِ والدِ خودش ثبت‌شده است — یعنی «ثبت‌شده، نامرئی».
        foreach (['cpms-handwriting', 'cpms-first-practice-setup', 'cpms-finance-delegation'] as $slug) {
            self::assertNotContains($slug, $this->submenuSlugs($parent), "{$slug} باید از نمایش حذف شود");
            self::assertArrayHasKey(
                get_plugin_page_hookname($slug, $parent),
                $GLOBALS['_registered_pages'],
                "{$slug} باید با hooknameِ والدِ واحد ثبت‌شده بماند (وگرنه 403)"
            );
            self::assertSame($parent, $GLOBALS['_parent_pages'][$slug] ?? null, "والدِ {$slug}");
        }

        // ۳) پیش از admin_head، ردیف‌ها باید هنوز موجود باشند تا هسته والد را پیدا کند.
        CpmsAdminMenu::reset_hidden_rows();
        $GLOBALS['submenu'] = [];
        $GLOBALS['submenu'][$parent] = [];
        FinanceDelegationPage::menu();
        self::assertContains(
            FinanceDelegationPage::PAGE_SLUG,
            $this->submenuSlugs($parent),
            'پیش از admin_head ردیف باید در آرایهٔ زیرمنو بماند تا user_can_access_admin_page() والد را بیابد'
        );
    }

    // ------------------------------------------------------------------
    // 3) capability والد ≠ مجوز فرزند
    // ------------------------------------------------------------------

    public function testContainerCapabilityNeverSubstitutesForAChildPagesCapability(): void
    {
        // کاربری که فقط `read` دارد (بدونِ هیچ capability اختصاصیِ CPMS).
        $role = 'cpms_container_only_' . substr(md5((string) wp_rand()), 0, 6);
        add_role($role, 'container only', ['read' => true]);
        wp_set_current_user((int) self::factory()->user->create(['role' => $role]));

        self::assertTrue((bool) current_user_can(CpmsAdminMenu::CONTAINER_CAPABILITY));

        // دقیقاً همان صفحاتی باز می‌شوند که capability خودشان `read` است؛ هیچ صفحهٔ
        // دیگری با capability ظرف باز نمی‌شود.
        $read_gated = [];
        foreach (CpmsAdminMenu::PAGES as $slug => $page) {
            if ('read' === (string) $page[2]) {
                $read_gated[] = $slug;
                continue;
            }
            self::assertFalse(
                (bool) current_user_can((string) $page[2]),
                "صفحهٔ {$slug} با capability ظرف باز شد — والد نباید مجوز بدهد"
            );
        }

        self::assertContains('cpms-finance-delegation', $read_gated);
        self::assertContains('cpms-organizations', $read_gated);
        self::assertNotContains('cpms-patients', $read_gated);
        self::assertNotContains('cpms-finance', $read_gated);
        self::assertNotContains('cpms-system', $read_gated);
        self::assertNotContains('cpms-staff', $read_gated);

        // کنترلِ مثبت: همان ظرف برای این کاربر «دسترسی‌پذیر» است چون خودِ این
        // صفحات `read`-gated هستند — یعنی منو دیده می‌شود اما فقط تا همین حد.
        self::assertTrue(CpmsAdminMenu::has_any_accessible_page());
        $sections = CpmsAdminMenu::accessible_sections();
        $reachable = [];
        foreach ($sections as $pages) {
            foreach (array_keys($pages) as $slug) {
                $reachable[] = $slug;
            }
        }
        sort($reachable);
        sort($read_gated);
        self::assertSame($read_gated, $reachable, 'مجموعهٔ صفحاتِ قابلِ‌دسترس باید دقیقاً همان صفحاتِ read-gated باشد');
    }

    public function testRoleScopedVisibilityFollowsTheRegistryCapabilities(): void
    {
        foreach (
            [
                RolesAndCapabilities::ROLE_DOCTOR,
                RolesAndCapabilities::ROLE_SECRETARY,
                RolesAndCapabilities::ROLE_ACCOUNTANT,
                RolesAndCapabilities::ROLE_MANAGER,
            ] as $role_key
        ) {
            wp_set_current_user((int) self::factory()->user->create(['role' => $role_key]));

            $expected = [];
            foreach (CpmsAdminMenu::PAGES as $slug => $page) {
                if (current_user_can((string) $page[2])) {
                    $expected[] = $slug;
                }
            }
            sort($expected);

            $observed = [];
            foreach (CpmsAdminMenu::accessible_sections() as $pages) {
                foreach (array_keys($pages) as $slug) {
                    $observed[] = $slug;
                }
            }
            sort($observed);

            self::assertSame($expected, $observed, "ناوبریِ بخش‌ها برای نقش {$role_key} باید دقیقاً از capabilityها پیروی کند");
            self::assertSame([] !== $expected, CpmsAdminMenu::has_any_accessible_page(), "نقش {$role_key}");
        }

        // هر کاربرِ واردشده `read` دارد و چند صفحه از رَجیستری عمداً `read`-gated
        // هستند (مدیرِ Clinic-scoped بدونِ capability وردپرسیِ CONFIG). پس ظرفِ منو
        // برای این کاربران دیده می‌شود — اما هیچ capability اختصاصی‌ای باز نمی‌شود و
        // مجوزِ هر صفحه همان capability خودش است (Clinic-scoped هم سمتِ سرویس‌ها).
        wp_set_current_user((int) self::factory()->user->create(['role' => 'subscriber']));
        self::assertTrue(CpmsAdminMenu::has_any_accessible_page());
        $read_only_reachable = [];
        foreach (CpmsAdminMenu::accessible_sections() as $pages) {
            foreach (array_keys($pages) as $slug) {
                $read_only_reachable[] = $slug;
            }
        }
        sort($read_only_reachable);
        $read_gated_only = [];
        foreach (CpmsAdminMenu::PAGES as $slug => $page) {
            if ('read' === (string) $page[2]) {
                $read_gated_only[] = $slug;
            }
        }
        sort($read_gated_only);
        self::assertSame($read_gated_only, $read_only_reachable, 'کاربر با read تنها همان صفحات read-gated را می‌بیند');

        // کاربرِ بدونِ `read` (نقشِ بدونِ هیچ capability): ظرف باید حذف شود.
        wp_set_current_user((int) self::factory()->user->create(['role' => 'no_caps_probe']));
        self::assertFalse(current_user_can('read'));
        self::assertFalse(CpmsAdminMenu::has_any_accessible_page());
        $GLOBALS['menu'] = [];
        CpmsAdminMenu::menu();
        CpmsAdminMenu::hide_when_unreachable();
        self::assertSame([], $this->cpmsTopLevelSlugs(), 'کاربر بی‌دسترسی نباید منوی «مدیریت مطب» را ببیند');
    }

    /**
     * مسیرهای قدیمیِ Tools/Settings همچنان باید کار کنند و **کوئریِ باقی‌مانده** را
     * از دست ندهند: فرمِ «کدهای کوتاه» با GET ارسال می‌شود و `clinic_id` را در URL
     * می‌آورد. حذفِ آن، کاربر را به صفحهٔ خالی برمی‌گرداند (رگرسیونِ observable در
     * Real WP Acceptance: admin.cpms-shortcodes.generated_registered_tag).
     */
    public function testLegacyRedirectKeepsTheRemainingQueryArguments(): void {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/CpmsAdminMenu.php');

        self::assertStringContainsString(
            "add_query_arg( \$args, admin_url( 'admin.php?page=' . \$page ) )",
            $source,
            'legacy redirect must forward the remaining query arguments'
        );
        self::assertStringContainsString(
            'unset( $forward[\'page\'] )',
            $source,
            'the page selector itself must not be duplicated'
        );
        foreach (['cpms-system', 'cpms-settings', 'cpms-shortcodes', 'cpms-clinicians', 'cpms-roles'] as $legacy) {
            self::assertArrayHasKey(
                $legacy,
                \ClinicCore\Admin\CpmsAdminMenu::PAGES,
                "{$legacy} must stay registered after the legacy re-home"
            );
        }
    }

    // ------------------------------------------------------------------
    // 4) رَجیستری ↔ ثبت واقعی (بدون drift)
    // ------------------------------------------------------------------

    public function testRegistryLabelsAndSectionsAreComplete(): void
    {
        foreach (CpmsAdminMenu::PAGES as $slug => $page) {
            self::assertMatchesRegularExpression('/^cpms-[a-z0-9-]+$/', (string) $slug);
            self::assertNotSame('', (string) $page[0], "برچسب {$slug} خالی است");
            self::assertArrayHasKey((string) $page[1], CpmsAdminMenu::SECTIONS, "بخش {$slug} ناشناخته است");
            self::assertNotSame('', (string) $page[2], "capability {$slug} خالی است");
        }
    }

    /**
     * capabilityِ هر صفحه در رَجیستری باید با capabilityِ ثبتِ واقعیِ همان صفحه
     * یکی باشد — از دلِ سورسِ add_submenu_page/add_menu_page استخراج می‌شود.
     */
    public function testRegistryCapabilitiesMatchTheRealRegistrations(): void
    {
        $observed = $this->capabilitiesFromSource();

        foreach (array_keys(CpmsAdminMenu::PAGES) as $slug) {
            self::assertArrayHasKey($slug, $observed, "صفحهٔ {$slug} هیچ ثبت واقعی نداشت (رَجیستری از ثبت جدا شده)");
            self::assertSame(
                (string) CpmsAdminMenu::PAGES[$slug][2],
                $observed[$slug],
                "capability رَجیستری برای {$slug} با ثبت واقعی یکی نیست"
            );
        }

        foreach (array_keys($observed) as $slug) {
            if (in_array($slug, self::NON_ADMIN_PORTAL_SLUGS, true)) {
                continue;
            }
            self::assertArrayHasKey($slug, CpmsAdminMenu::PAGES, "صفحهٔ ثبت‌شدهٔ {$slug} در رَجیستری نیست");
        }

        self::assertSame(
            [],
            array_values(array_diff(self::NON_ADMIN_PORTAL_SLUGS, ['cpms-patient'])),
            'فهرست استثناهای پورتال نباید گسترش یابد'
        );
        self::assertArrayNotHasKey('cpms-patient', CpmsAdminMenu::PAGES, 'پورتال بیمار صفحهٔ مدیریتی نیست');
    }

    /**
     * capability هر صفحه را از دلِ سورسِ ثبت واقعی استخراج می‌کند.
     *
     * چرا این‌جا سورس و نه `$GLOBALS['submenu']`: صفحاتِ «جزئی» عمداً از آرایهٔ
     * زیرمنو حذف می‌شوند (ثبت‌شده اما نامرئی)، پس آرایه نمی‌تواند مرجعِ parity
     * باشد. آرگومان‌ها با شمارشِ عمقِ پرانتز جدا می‌شوند تا comma داخلِ
     * `array( self::class, 'render' )` آرگومان‌ها را نشکند.
     *
     * @return array<string, string> slug => capability
     */
    private function capabilitiesFromSource(): array
    {
        $root = dirname(__DIR__, 2) . '/src/Admin';
        $observed = [];

        foreach (glob($root . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (!preg_match('/namespace\s+([^;]+);/', $source, $ns)) {
                continue;
            }
            if (!preg_match('/(?:final\s+)?class\s+(\w+)/', $source, $class_match)) {
                continue;
            }
            $class = trim($ns[1]) . '\\' . $class_match[1];
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new \ReflectionClass($class);

            foreach (['add_menu_page' => 2, 'add_submenu_page' => 3] as $function => $cap_index) {
                foreach ($this->callArguments($source, $function) as $args) {
                    if (!isset($args[$cap_index + 1])) {
                        continue;
                    }
                    $capability = $this->resolveCapability($args[$cap_index]);
                    $slug = $this->resolveSlug($reflection, $args[$cap_index + 1]);
                    if ($capability === null || $slug === null || !str_starts_with($slug, 'cpms-')) {
                        continue;
                    }
                    if ($this->wrapsDoctorPageCapability($args[$cap_index])
                        && !in_array($slug, self::DOCTOR_PAGE_SLUGS, true)) {
                        self::fail("doctor page capability wrapper outside the doctor pages: {$slug}");
                    }
                    $observed[$slug] = $capability;
                }
            }
        }

        return $observed;
    }

    /**
     * کارتِ «ناوبری بخش‌ها» عمداً حذف شده است: هیچ هوکی آن را چاپ نمی‌کند، متدش
     * وجود ندارد و هیچ فایلِ محصولی markup آن را ندارد. منوی کناری تنها مسیرِ
     * ناوبری است؛ ردیف‌های پنهان با URL مستقیم در دسترس می‌مانند.
     */
    public function testTheSectionNavigationCardIsGone(): void
    {
        self::assertFalse(
            has_action('in_admin_header', [CpmsAdminMenu::class, 'render_section_nav']),
            'in_admin_header نباید کارتِ ناوبری را چاپ کند'
        );
        self::assertFalse(method_exists(CpmsAdminMenu::class, 'render_section_nav'), 'متدِ کارت باید حذف شده باشد');

        $root = dirname(__DIR__, 2) . '/src';
        foreach (glob($root . '/Admin/*.php') ?: [] as $file) {
            self::assertStringNotContainsString('cpms-sectionnav', (string) file_get_contents($file), basename($file));
        }

        $this->signInWithAllCapabilities();
        $_GET['page'] = 'cpms-clinicians';
        ob_start();
        CpmsAdminMenu::render_demo_notice();
        $html = (string) ob_get_clean();
        unset($_GET['page']);

        self::assertStringNotContainsString('cpms-sectionnav', $html, 'بالای صفحهٔ پزشکان هیچ کارتِ لینکی چاپ نمی‌شود');
    }

    /**
     * «سازمان‌ها» ردیفی با capabilityِ read است و پیش‌تر برای هر نقشِ پیش‌فرض در
     * زیرمنو دیده می‌شد. اکنون پنهان است اما ثبت‌شده و با URL مستقیم در دسترس.
     */
    public function testOrganisationsAndSmsAreHiddenFromDefaultRoleSubmenus(): void
    {
        RolesAndCapabilities::register();
        foreach ([
            RolesAndCapabilities::ROLE_MANAGER,
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_ACCOUNTANT,
        ] as $role) {
            wp_set_current_user((int) self::factory()->user->create(['role' => $role]));
            $this->registerEveryCpmsPage(false);
            $visible = $this->submenuSlugs(CpmsAdminMenu::parent_slug());

            self::assertNotContains('cpms-organizations', $visible, "{$role}: «سازمان‌ها» نباید در زیرمنو باشد");
            self::assertNotContains('cpms-sms', $visible, "{$role}: پیامک نباید در زیرمنو باشد");
            self::assertArrayHasKey(
                get_plugin_page_hookname('cpms-organizations', CpmsAdminMenu::parent_slug()),
                $GLOBALS['_registered_pages'],
                "{$role}: صفحهٔ سازمان‌ها باید ثبت‌شده بماند (دسترسی از URL مستقیم)"
            );
        }
    }

    /** ترتیبِ زیرمنو همان ترتیبِ اعلام‌شده در رَجیستری است. */
    public function testVisibleSubmenuFollowsTheDeclaredOrder(): void
    {
        $this->registerEveryCpmsPage();
        $visible = array_values(array_filter(
            $this->submenuSlugs(CpmsAdminMenu::parent_slug()),
            static fn (string $slug): bool => isset(CpmsAdminMenu::PAGES[$slug])
        ));

        $expected = [
            'cpms-dashboard', 'cpms-queue', 'cpms-doctor', 'cpms-patients', 'cpms-patient-csv-import',
            'cpms-finance', 'cpms-reports', 'cpms-clinicians', 'cpms-staff', 'cpms-roles',
            'cpms-locations', 'cpms-settings', 'cpms-system', 'cpms-wizard',
        ];
        self::assertSame(
            array_values(array_intersect($visible, $expected)),
            $visible,
            'زیرمنو فقط از ردیف‌های قابل‌نمایش و به همان ترتیبِ اعلام‌شده ساخته می‌شود'
        );
        foreach (['cpms-organizations', 'cpms-sms', 'cpms-shortcodes', 'cpms-custom-roles'] as $hidden) {
            self::assertNotContains($hidden, $visible, "{$hidden} نباید در زیرمنو باشد");
        }
        self::assertSame('تنظیمات', (string) CpmsAdminMenu::PAGES['cpms-settings'][0], 'برچسبِ صفحهٔ تنظیمات');
    }
    /**
     * @return list<list<string>> آرگومان‌های هر فراخوانی
     */
    private function callArguments(string $source, string $function): array
    {
        $calls = [];
        $offset = 0;
        $needle = $function . '(';

        while (($position = strpos($source, $needle, $offset)) !== false) {
            // اطمینان از اینکه بخشی از نامِ تابعِ دیگری نیست.
            $before = $position > 0 ? $source[$position - 1] : ' ';
            if (ctype_alnum($before) || $before === '_') {
                $offset = $position + 1;
                continue;
            }

            $start = $position + strlen($needle);
            $depth = 1;
            $argument = '';
            $arguments = [];
            $length = strlen($source);

            for ($i = $start; $i < $length; $i++) {
                $char = $source[$i];
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                } elseif ($char === ',' && $depth === 1) {
                    $arguments[] = trim($argument);
                    $argument = '';
                    continue;
                }
                $argument .= $char;
            }
            $arguments[] = trim($argument);

            $calls[] = $arguments;
            $offset = $i + 1;
        }

        return $calls;
    }
    /** آیا این آرگومان از CpmsAdminMenu::doctor_page_capability() می‌آید؟ */
    private function wrapsDoctorPageCapability(string $argument): bool
    {
        return (bool) preg_match('/^CpmsAdminMenu::doctor_page_capability\(/', $argument);
    }

    private function resolveCapability(string $argument): ?string
    {
        // The doctor pages register through this wrapper, so that a manager who
        // practises can open them; the capability it wraps is the registered one.
        if (preg_match('/^CpmsAdminMenu::doctor_page_capability\(\s*(RolesAndCapabilities::\w+)\s*\)$/', $argument, $match)) {
            $argument = $match[1];
        }
        if (preg_match('/^RolesAndCapabilities::(\w+)$/', $argument, $match)) {
            return (string) constant(RolesAndCapabilities::class . '::' . $match[1]);
        }
        if (preg_match('/^[\'"]([a-z_]+)[\'"]$/', $argument, $match)) {
            return $match[1];
        }

        return null;
    }

    private function resolveSlug(\ReflectionClass $reflection, string $argument): ?string
    {
        if (preg_match('/^self::(PAGE|PAGE_SLUG)$/', $argument, $match)) {
            return $reflection->hasConstant($match[1]) ? (string) $reflection->getConstant($match[1]) : null;
        }
        if (preg_match('/^[\'"]([\w-]+)[\'"]$/', $argument, $match)) {
            return $match[1];
        }

        return null;
    }
}
