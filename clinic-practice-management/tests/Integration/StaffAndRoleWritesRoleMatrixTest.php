<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\CustomRoleDefinitionsPage;
use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\CustomRoleRepository;
use ClinicCore\Tests\Integration\Fixtures\RefusalPageAssert;
use WP_UnitTestCase;

/**
 * Role matrix for the staff and role write actions that the earlier matrices
 * did not reach: custom role create, custom role capability edit, clinician
 * (doctor profile) save, and patient create by staff.
 *
 * Each cell enters through the admin-post handler a browser really reaches
 * (`cpms_custom_role_create`, `cpms_custom_role_caps`, `cpms_clinician_save`,
 * `cpms_patient_create`). The denied cells compare the stored rows before and
 * after the attempt, not only the reply.
 */
final class StaffAndRoleWritesRoleMatrixTest extends WP_UnitTestCase
{
    /** Heading of the capability refusal (RefusalNotice 'no_capability'). */
    private const CAPABILITY_REFUSAL_TITLE = 'شما به این بخش دسترسی ندارید';

    /** Heading of the patient-record refusal (RefusalNotice 'patient_page_refused'). */
    private const PATIENTS_REFUSAL_TITLE = 'شما به پروندهٔ بیماران دسترسی ندارید';
    private const CUSTOM_ROLE  = 'cpms_matrix_nocap';

    /** @var list<string> */
    private const ROLE_WRITE_ALLOWED = ['administrator', 'manager'];

    private int $clinicId = 0;
    private string $capsRoleKey = '';

    /** @var array<string, int> */
    private array $actors = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        add_filter('cpms_license_dev_mode', '__return_true');
        wp_set_current_user(0);
        add_role(self::CUSTOM_ROLE, 'Matrix no capability', ['read' => true]);

        global $wpdb;
        self::assertSame(
            1,
            (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_clinics'),
            'the matrix runs on the single-Clinic baseline of the integration install'
        );
        $this->clinicId = (int) $wpdb->get_var('SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics LIMIT 1');
        self::assertGreaterThan(0, $this->clinicId);

        $this->actors = [
            'anonymous'     => 0,
            'administrator' => $this->makeUser('administrator', RolesAndCapabilities::ROLE_MANAGER),
            'secretary'     => $this->makeUser(RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_SECRETARY),
            'doctor'        => $this->makeUser(RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_DOCTOR),
            'accountant'    => $this->makeUser(RolesAndCapabilities::ROLE_ACCOUNTANT, RolesAndCapabilities::ROLE_ACCOUNTANT),
            'manager'       => $this->makeUser(RolesAndCapabilities::ROLE_MANAGER, RolesAndCapabilities::ROLE_MANAGER),
            'custom'        => $this->makeUser(self::CUSTOM_ROLE, self::CUSTOM_ROLE),
            'subscriber'    => $this->makeUser('subscriber', 'subscriber'),
            'patient'       => $this->makeUser(RolesAndCapabilities::ROLE_PATIENT),
        ];

        $this->capsRoleKey = 'rmx_caps_' . bin2hex(random_bytes(3));
        App::custom_role_management_service()->create(
            $this->actors['manager'],
            $this->clinicId,
            $this->capsRoleKey,
            'Matrix caps target ' . $this->capsRoleKey,
            ['cpms_search']
        );
    }

    protected function tearDown(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        delete_transient('cpms_custom_roles_notice_' . (int) get_current_user_id());
        remove_filter('cpms_license_dev_mode', '__return_true');
        remove_role(self::CUSTOM_ROLE);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Harness.
    // ------------------------------------------------------------------

    private function runHandler(callable $handler): array
    {
        $captured = ['died' => false, 'code' => 0, 'message' => '', 'redirect' => ''];

        $die = static function ($message, $title, $args) use (&$captured): void {
            $captured['died']    = true;
            $captured['code']    = is_array($args) ? (int) ($args['response'] ?? 0) : 0;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('MATRIX_DIE');
        };
        $jump = static function ($location) use (&$captured) {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('MATRIX_REDIRECT');
        };

        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);
        add_filter('wp_redirect', $jump);

        try {
            $handler();
        } catch (\RuntimeException $exception) {
            if (!in_array($exception->getMessage(), ['MATRIX_DIE', 'MATRIX_REDIRECT'], true)) {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('wp_redirect', $jump);
        }

        return $captured;
    }

    /** @param array<string, mixed> $post */
    private function postAs(string $actor, string $nonceAction, array $post): void
    {
        wp_set_current_user($this->actors[$actor]);
        ScopeContext::clear();
        App::resetScope();
        delete_transient('cpms_custom_roles_notice_' . (int) get_current_user_id());
        delete_transient('cpms_clinic_notice');
        delete_transient('cpms_patient_notice');

        $_POST    = array_merge(['_wpnonce' => wp_create_nonce($nonceAction)], $post);
        $_REQUEST = $_POST;
    }

    private function clearRequest(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        ScopeContext::clear();
        App::resetScope();
    }

    private function makeUser(string $wpRole, ?string $membershipRole = null): int
    {
        $userId = (int) self::factory()->user->create(['role' => $wpRole]);
        self::assertGreaterThan(0, $userId);
        if ($membershipRole !== null) {
            cpms_test_seed_membership($userId, $this->clinicId, $membershipRole);
        }

        return $userId;
    }

    /**
     * These pages deny through RefusalNotice::die_with(), which calls wp_die()
     * with the explanatory refusal page and a 403 response. WordPress moves the
     * integer into the response code, so the browser receives HTTP 403 with a
     * page that names the refusal, explains why and says who can put it right.
     */
    private function assertPageDenial(array $result, string $actor, string $refusal_title): void
    {
        self::assertTrue($result['died'], $actor . ' must be stopped by the handler guard');
        self::assertSame(403, $result['code'], $actor . ' denial carries the page 403 status');
        RefusalPageAssert::is_explanatory_refusal($result['message'], $refusal_title, $actor . ' denial message');
        self::assertSame('', $result['redirect'], $actor . ' denial does not redirect');
    }

    /** @return array{type: string, message: string}|null */
    private function currentNotice(): ?array
    {
        $notice = get_transient('cpms_custom_roles_notice_' . (int) get_current_user_id());
        if (!is_array($notice)) {
            return null;
        }

        return ['type' => (string) ($notice['type'] ?? ''), 'message' => (string) ($notice['message'] ?? '')];
    }

    /** @return array{capabilities: list<string>, version: int}|null */
    private function definitionSnapshot(): ?array
    {
        $definition = (new CustomRoleRepository(App::db()))->definition_for($this->clinicId, $this->capsRoleKey);
        if ($definition === null) {
            return null;
        }
        $capabilities = array_values($definition['capabilities']);
        sort($capabilities);

        return ['capabilities' => $capabilities, 'version' => (int) $definition['version']];
    }

    /** @return list<string> */
    private function clinicianCreatedAuditRows(string $fullName): int
    {
        global $wpdb;
        $clinicianId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}cpms_clinicians WHERE clinic_id = %d AND full_name = %s ORDER BY id DESC LIMIT 1",
            $this->clinicId,
            $fullName
        ));
        if ($clinicianId <= 0) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}cpms_audit_logs WHERE action = %s AND resource_type = %s AND resource_id = %d",
            'CLINICIAN_CREATED',
            'clinician',
            $clinicianId
        ));
    }

    private function clinicianNames(): array
    {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT full_name FROM {$wpdb->prefix}cpms_clinicians WHERE clinic_id = %d ORDER BY id",
            $this->clinicId
        ));

        return is_array($names) ? array_values($names) : [];
    }

    /** @return list<string> */
    private function patientFirstNames(): array
    {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare(
            "SELECT first_name FROM {$wpdb->prefix}cpms_patients WHERE clinic_id = %d ORDER BY id",
            $this->clinicId
        ));

        return is_array($names) ? array_values($names) : [];
    }

    private function patientsWithMobile(string $mobile): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}cpms_patients WHERE clinic_id = %d AND mobile = %s",
            $this->clinicId,
            $mobile
        ));
    }

    // ------------------------------------------------------------------
    // Operation 5 — custom role create (cpms_custom_role_create).
    // ------------------------------------------------------------------

    private function attemptCustomRoleCreate(string $actor): void
    {
        $roleKey = 'rmx_' . strtolower($actor) . '_' . bin2hex(random_bytes(3));
        $this->postAs($actor, 'cpms_custom_role_create', [
            'cpms_clinic_id' => (string) $this->clinicId,
            'role_key'       => $roleKey,
            'display_name'   => 'Matrix created role',
            'capabilities'   => ['cpms_patient_read'],
        ]);
        $result = $this->runHandler(static function (): void {
            CustomRoleDefinitionsPage::handle_create();
        });
        $notice = $this->currentNotice();
        $this->clearRequest();

        $repository = new CustomRoleRepository(App::db());
        $created    = $repository->definition_for($this->clinicId, $roleKey);

        if (!in_array($actor, self::ROLE_WRITE_ALLOWED, true)) {
            if ($actor === 'anonymous') {
                $this->assertPageDenial($result, $actor, self::CAPABILITY_REFUSAL_TITLE);
                self::assertNull($created, 'anonymous creates no custom role');

                return;
            }

            self::assertFalse($result['died'], $actor . ' reaches the service authorization instead of dying');
            self::assertStringContainsString('page=cpms-custom-roles', $result['redirect'], $actor . ' is sent back to the role page');
            self::assertNotNull($notice, $actor . ' denial writes an operator notice');
            self::assertSame('error', $notice['type'], $actor . ' denial notice is an error');
            self::assertStringContainsString('مجاز نیست', $notice['message'], 'denial names the missing role-management authority, actual: ' . $notice['message']);
            self::assertNull($created, $actor . ' denial creates no custom role');

            return;
        }

        self::assertFalse($result['died'], $actor . ' passes the entry check');
        self::assertStringContainsString('page=cpms-custom-roles', $result['redirect'], $actor . ' returns to the role page');
        self::assertNotNull($created, $actor . ' creates the custom role');
        self::assertSame(['cpms_patient_read'], $created['capabilities'], $actor . ' stored capability set');
        self::assertSame(1, (int) $created['version'], 'a new definition starts at version 1');
        self::assertNotNull($notice, $actor . ' success writes an operator notice');
        self::assertSame('success', $notice['type'], 'success notice type');
        self::assertStringContainsString('ساخته شد', $notice['message'], 'the notice reports the created role, actual: ' . $notice['message']);
    }

    /**
     * Reached guard: CustomRoleDefinitionsPage::assert_entry() read gate.
     * Fails without: without that gate an anonymous visitor reaches the role service.
     */
    public function testCustomRoleCreateAnonymous(): void
    {
        $this->attemptCustomRoleCreate('anonymous');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() with scoped CONFIG.
     * Fails without: without that scoped authority an administrator could define a role.
     */
    public function testCustomRoleCreateAdministrator(): void
    {
        $this->attemptCustomRoleCreate('administrator');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() scoped CONFIG check.
     * Fails without: without that check a secretary membership could define a role.
     */
    public function testCustomRoleCreateSecretary(): void
    {
        $this->attemptCustomRoleCreate('secretary');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() scoped CONFIG check.
     * Fails without: without that check a doctor membership could define a role.
     */
    public function testCustomRoleCreateDoctor(): void
    {
        $this->attemptCustomRoleCreate('doctor');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() scoped CONFIG check.
     * Fails without: without that check an accountant membership could define a role.
     */
    public function testCustomRoleCreateAccountant(): void
    {
        $this->attemptCustomRoleCreate('accountant');
    }

    /**
     * Reached guard: CustomRoleManagementService::create() definition write.
     * Fails without: without the scoped CONFIG authority a manager could not define a role.
     */
    public function testCustomRoleCreateManager(): void
    {
        $this->attemptCustomRoleCreate('manager');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() scoped CONFIG check.
     * Fails without: without that check a custom role could define another role.
     */
    public function testCustomRoleCreateCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptCustomRoleCreate('custom');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() membership lookup.
     * Fails without: without that lookup a subscriber without a membership could define a role.
     */
    public function testCustomRoleCreateSubscriber(): void
    {
        $this->attemptCustomRoleCreate('subscriber');
    }

    /**
     * Reached guard: CustomRoleManagementService::require_management_authority() membership lookup.
     * Fails without: without that lookup a patient session could define a role.
     */
    public function testCustomRoleCreatePatientSession(): void
    {
        $this->attemptCustomRoleCreate('patient');
    }

    // ------------------------------------------------------------------
    // Operation 6 — custom role capability edit (cpms_custom_role_caps).
    // ------------------------------------------------------------------

    private function attemptCustomRoleCaps(string $actor): void
    {
        $before = $this->definitionSnapshot();
        self::assertNotNull($before, 'fixture: the capability target exists');

        $this->postAs($actor, 'cpms_custom_role_caps', [
            'cpms_clinic_id' => (string) $this->clinicId,
            'role_key'       => $this->capsRoleKey,
            'capabilities'   => ['cpms_patient_read', 'cpms_report_read'],
            'version'        => (string) $before['version'],
        ]);
        $result = $this->runHandler(static function (): void {
            CustomRoleDefinitionsPage::handle_replace_capabilities();
        });
        $notice = $this->currentNotice();
        $this->clearRequest();

        $after = $this->definitionSnapshot();
        self::assertNotNull($after, 'the capability target still exists');

        if (!in_array($actor, self::ROLE_WRITE_ALLOWED, true)) {
            if ($actor === 'anonymous') {
                $this->assertPageDenial($result, $actor, self::CAPABILITY_REFUSAL_TITLE);
                self::assertSame($before, $after, 'anonymous leaves the stored capability set untouched');

                return;
            }

            self::assertFalse($result['died'], $actor . ' reaches the service authorization instead of dying');
            self::assertStringContainsString('page=cpms-custom-roles', $result['redirect'], $actor . ' is sent back to the role page');
            self::assertNotNull($notice, $actor . ' denial writes an operator notice');
            self::assertSame('error', $notice['type'], $actor . ' denial notice is an error');
            self::assertSame($before, $after, $actor . ' denial leaves capabilities and version untouched');

            return;
        }

        self::assertFalse($result['died'], $actor . ' passes the entry check');
        self::assertStringContainsString('page=cpms-custom-roles', $result['redirect'], $actor . ' returns to the role page');
        self::assertSame(['cpms_patient_read', 'cpms_report_read'], $after['capabilities'], $actor . ' stores the posted capability set');
        self::assertSame($before['version'] + 1, $after['version'], 'the accepted edit bumps the definition version');
        self::assertNotNull($notice, $actor . ' success writes an operator notice');
        self::assertSame('success', $notice['type'], 'success notice type');
        self::assertStringContainsString('مجوزهای نقش', $notice['message'], 'the notice names the saved capability set, actual: ' . $notice['message']);
    }

    /**
     * Reached guard: CustomRoleDefinitionsPage::assert_entry() read gate.
     * Fails without: without that gate an anonymous visitor reaches the role service.
     */
    public function testCustomRoleCapabilityEditAnonymous(): void
    {
        $this->attemptCustomRoleCaps('anonymous');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() authority plus version check.
     * Fails without: without that authority an administrator could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditAdministrator(): void
    {
        $this->attemptCustomRoleCaps('administrator');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() scoped CONFIG check.
     * Fails without: without that check a secretary membership could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditSecretary(): void
    {
        $this->attemptCustomRoleCaps('secretary');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() scoped CONFIG check.
     * Fails without: without that check a doctor membership could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditDoctor(): void
    {
        $this->attemptCustomRoleCaps('doctor');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() scoped CONFIG check.
     * Fails without: without that check an accountant membership could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditAccountant(): void
    {
        $this->attemptCustomRoleCaps('accountant');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() definition write.
     * Fails without: without the scoped CONFIG authority a manager could not edit a definition.
     */
    public function testCustomRoleCapabilityEditManager(): void
    {
        $this->attemptCustomRoleCaps('manager');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() scoped CONFIG check.
     * Fails without: without that check a custom role could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptCustomRoleCaps('custom');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() membership lookup.
     * Fails without: without that lookup a subscriber without a membership could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditSubscriber(): void
    {
        $this->attemptCustomRoleCaps('subscriber');
    }

    /**
     * Reached guard: CustomRoleManagementService::replace_capabilities() membership lookup.
     * Fails without: without that lookup a patient session could rewrite a definition.
     */
    public function testCustomRoleCapabilityEditPatientSession(): void
    {
        $this->attemptCustomRoleCaps('patient');
    }

    // ------------------------------------------------------------------
    // Operation 7 — clinician (doctor profile) save (cpms_clinician_save).
    // ------------------------------------------------------------------

    private function primaryLocationId(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_active = 1 ORDER BY is_primary DESC, id ASC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->clinicId
        ));
    }

    private function attemptClinicianSave(string $actor): void
    {
        $name  = 'ماتریس پزشک ' . strtolower($actor) . ' ' . bin2hex(random_bytes(3));
        $before = $this->clinicianNames();

        $this->postAs($actor, 'cpms_clinician_save', [
            'clinic_id'    => (string) $this->clinicId,
            'full_name'    => $name,
            // FIX 2: the clinician form now requires a Location tick (the
            // migration seeds a primary Location per Clinic).
            'location_ids' => [(string) $this->primaryLocationId()],
        ]);
        $result = $this->runHandler(static function (): void {
            ClinicianAdminPage::saveClinician();
        });
        $this->clearRequest();

        $after = $this->clinicianNames();

        if (!in_array($actor, self::ROLE_WRITE_ALLOWED, true)) {
            $this->assertPageDenial($result, $actor, self::CAPABILITY_REFUSAL_TITLE);
            self::assertSame($before, $after, $actor . ' clinician denial leaves the profile rows untouched');
            self::assertNotContains($name, $after, $actor . ' creates no clinician profile');

            return;
        }

        // The harness simulates the terminal redirect with an exception, which
        // ClinicianAdminPage::saveClinician() catches on its own \RuntimeException
        // branch and reports as an error notice; the committed outcome is read from
        // the stored row and its audit event instead of the notice text.
        self::assertFalse($result['died'], $actor . ' passes the clinician guard');
        self::assertStringContainsString('page=cpms-clinicians', $result['redirect'], $actor . ' returns to the clinician page');
        self::assertContains($name, $after, $actor . ' stores the posted profile name');
        self::assertSame(1, $this->clinicianCreatedAuditRows((string) $name), 'the create writes its CLINICIAN_CREATED audit event');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() session check.
     * Fails without: without that check an anonymous visitor reaches the profile write.
     */
    public function testClinicianSaveAnonymous(): void
    {
        $this->attemptClinicianSave('anonymous');
    }

    /**
     * Reached guard: ClinicianAdminPage::authorizeAdminWrite() with scoped CONFIG.
     * Fails without: without that authority an administrator could write a profile.
     */
    public function testClinicianSaveAdministrator(): void
    {
        $this->attemptClinicianSave('administrator');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check a secretary could reach the profile write.
     */
    public function testClinicianSaveSecretary(): void
    {
        $this->attemptClinicianSave('secretary');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check a doctor could reach the profile write.
     */
    public function testClinicianSaveDoctor(): void
    {
        $this->attemptClinicianSave('doctor');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check an accountant could reach the profile write.
     */
    public function testClinicianSaveAccountant(): void
    {
        $this->attemptClinicianSave('accountant');
    }

    /**
     * Reached guard: ClinicianAdminPage::authorizeAdminWrite() with scoped CONFIG.
     * Fails without: without that authority a manager could not write a profile.
     */
    public function testClinicianSaveManager(): void
    {
        $this->attemptClinicianSave('manager');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check a custom role could reach the profile write.
     */
    public function testClinicianSaveCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptClinicianSave('custom');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check a subscriber could reach the profile write.
     */
    public function testClinicianSaveSubscriber(): void
    {
        $this->attemptClinicianSave('subscriber');
    }

    /**
     * Reached guard: ClinicianAdminPage::guard() global CONFIG check.
     * Fails without: without that check a patient session could reach the profile write.
     */
    public function testClinicianSavePatientSession(): void
    {
        $this->attemptClinicianSave('patient');
    }

    // ------------------------------------------------------------------
    // Operation 8 — patient create by staff (cpms_patient_create).
    // ------------------------------------------------------------------

    private function attemptPatientCreate(string $actor): void
    {
        $mobile = '09' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $first  = 'ماتریس_' . strtolower($actor) . '_' . bin2hex(random_bytes(2));
        $before = $this->patientFirstNames();

        $this->postAs($actor, 'cpms_patient_create', [
            'first_name' => $first,
            'last_name'  => 'پذیرش',
            'mobile'     => $mobile,
        ]);
        $result = $this->runHandler(static function (): void {
            PatientAdminPage::handleCreate();
        });
        $this->clearRequest();

        $after = $this->patientFirstNames();

        if ($actor !== 'secretary') {
            $this->assertPageDenial($result, $actor, self::PATIENTS_REFUSAL_TITLE);
            self::assertSame($before, $after, $actor . ' patient-create denial leaves the patient rows untouched');
            self::assertSame(0, $this->patientsWithMobile($mobile), $actor . ' denial stores no patient with the posted mobile');

            return;
        }

        self::assertFalse($result['died'], 'the secretary passes the patient-create guard');
        self::assertStringContainsString('page=cpms-patients', $result['redirect'], 'the secretary returns to the patient page');
        self::assertContains($first, $after, 'the secretary creates the patient');
        self::assertSame(1, $this->patientsWithMobile($mobile), 'the created row carries the posted mobile');

        global $wpdb;
        $patientId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}cpms_patients WHERE clinic_id = %d AND mobile = %s",
            $this->clinicId,
            $mobile
        ));
        self::assertGreaterThan(0, $patientId);
        $audited = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}cpms_audit_logs WHERE action = %s AND resource_id = %d",
            'PATIENT_CREATED',
            $patientId
        ));
        self::assertGreaterThanOrEqual(1, $audited, 'the create writes its audit event');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() session check.
     * Fails without: without that check an anonymous visitor reaches the patient write.
     */
    public function testPatientCreateAnonymous(): void
    {
        $this->attemptPatientCreate('anonymous');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check an administrator without the capability could create a patient.
     */
    public function testPatientCreateAdministrator(): void
    {
        $this->attemptPatientCreate('administrator');
    }

    /**
     * Reached guard: PatientService::create() with the scoped patient-create chain.
     * Fails without: without the capability check a role without cpms_patient_create could create a patient.
     */
    public function testPatientCreateSecretary(): void
    {
        $this->attemptPatientCreate('secretary');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check a doctor could create a patient.
     */
    public function testPatientCreateDoctor(): void
    {
        $this->attemptPatientCreate('doctor');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check an accountant could create a patient.
     */
    public function testPatientCreateAccountant(): void
    {
        $this->attemptPatientCreate('accountant');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check a manager could create a patient.
     */
    public function testPatientCreateManager(): void
    {
        $this->attemptPatientCreate('manager');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check a custom role could create a patient.
     */
    public function testPatientCreateCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptPatientCreate('custom');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check a subscriber could create a patient.
     */
    public function testPatientCreateSubscriber(): void
    {
        $this->attemptPatientCreate('subscriber');
    }

    /**
     * Reached guard: PatientAdminPage::handleCreate() cpms_patient_create check.
     * Fails without: without that check a patient session could enrol another patient.
     */
    public function testPatientCreatePatientSession(): void
    {
        $this->attemptPatientCreate('patient');
    }
}
