<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/** Shared prescription-finalize and visit-record route access cells. */
final class PatientRolesSharedFinalizeTest extends WP_UnitTestCase
{
    private int $clinicId = 0;
    private int $organizationId = 0;
    private int $locationId = 0;
    private int $patientId = 0;
    private int $doctorId = 0;
    private int $visitId = 0;
    private int $prescriptionId = 0;
    private int $clinicianId = 0;
    private ?\ClinicCore\Application\Scope\ClinicScope $originalExplicitScope = null;
    private int $originalCurrentUserId = 0;
    private ?string $originalLoggedInCookie = null;

    /** @var list<int> */
    private array $users = [];
    /** @var array<int, string> */
    private array $sessionCookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalExplicitScope = ScopeContext::tryGet();
        $this->originalCurrentUserId = get_current_user_id();
        $this->originalLoggedInCookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        PatientTwoProofTestHelper::reset();
        App::migrations()->migrate();
        App::resetScope();
        ScopeContext::clear();
        RolesAndCapabilities::register();

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', [
            'name' => 'Patient roles ' . $tag,
            'slug' => 'patient-roles-' . $tag,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->organizationId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $this->organizationId,
            'name' => 'Patient roles',
            'slug' => 'patient-roles-clinic-' . $tag,
            'timezone' => 'UTC',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->clinicId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_locations', [
            'clinic_id' => $this->clinicId,
            'name' => 'Main',
            'slug' => 'patient-roles-loc-' . $tag,
            'timezone' => 'UTC',
            'is_primary' => 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->locationId = (int) $wpdb->insert_id;

        $this->doctorId = $this->userWithRole(RolesAndCapabilities::ROLE_DOCTOR);
        $membershipId = cpms_test_seed_membership($this->doctorId, $this->clinicId, RolesAndCapabilities::ROLE_DOCTOR);
        self::assertGreaterThan(0, $membershipId, 'fixture: doctor membership exists');
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => $this->clinicId,
            'wp_user_id' => $this->doctorId,
            'full_name' => 'Fixture Doctor',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->clinicianId = (int) $wpdb->insert_id;
        App::membership_service()->assign_clinician_locations(
            $this->clinicianId,
            [$this->locationId],
            $this->locationId
        );

        $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => $this->clinicId,
            'mrn' => 'PR-' . strtoupper($tag),
            'first_name' => 'Fixture',
            'last_name' => 'Patient',
            'mobile' => '0912' . random_int(1000000, 9999999),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->patientId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_visits', [
            'clinic_id' => $this->clinicId,
            'location_id' => $this->locationId,
            'clinician_id' => $this->clinicianId,
            'patient_id' => $this->patientId,
            'source' => 'walk_in',
            'status' => 'in_consultation',
            'visit_date' => gmdate('Y-m-d'),
            'check_in_at' => $now,
            'consultation_started_at' => $now,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->visitId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_prescriptions', [
            'clinic_id' => $this->clinicId,
            'prescription_number' => 'PRX-' . strtoupper($tag),
            'visit_id' => $this->visitId,
            'patient_id' => $this->patientId,
            'clinician_id' => $this->clinicianId,
            'status' => 'draft',
            'is_patient_visible' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->prescriptionId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->prescriptionId, 'fixture: draft prescription exists');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        if ($this->clinicId > 0) {
            $wpdb->delete($wpdb->prefix . 'cpms_audit_logs', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_prescriptions', ['id' => $this->prescriptionId]);
            $wpdb->delete($wpdb->prefix . 'cpms_visits', ['id' => $this->visitId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patients', ['id' => $this->patientId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinic_memberships', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_locations', ['id' => $this->locationId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinics', ['id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_organizations', ['id' => $this->organizationId]);
        }
        PatientTwoProofTestHelper::reset();
        wp_set_current_user($this->originalCurrentUserId);
        if ($this->originalLoggedInCookie === null) {
            unset($_COOKIE[LOGGED_IN_COOKIE]);
        } else {
            $_COOKIE[LOGGED_IN_COOKIE] = $this->originalLoggedInCookie;
        }
        App::resetScope();
        ScopeContext::clear();
        if ($this->originalExplicitScope !== null) {
            ScopeContext::set($this->originalExplicitScope);
        }
        foreach ($this->users as $userId) {
            wp_delete_user($userId);
        }
        parent::tearDown();
    }

    public function testSharedFinalize_doctor_Allowed(): void
    {
        $this->assertDraftExists();
        $response = $this->dispatchAs(
            'POST',
            '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize',
            $this->doctorId
        );
        $data = $response->get_data();
        self::assertSame(200, $response->get_status(), $this->statusMessage($response));
        self::assertSame($this->prescriptionId, (int) ($data['data']['id'] ?? 0), $this->statusMessage($response));
    }

    public function testSharedFinalize_patient_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_PATIENT, 'finalize');
    }

    public function testSharedFinalize_secretary_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_SECRETARY, 'finalize');
    }

    public function testSharedFinalize_accountant_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_ACCOUNTANT, 'finalize');
    }

    public function testSharedFinalize_manager_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_MANAGER, 'finalize');
    }

    /** Anonymous request is refused by nonce validation before capability evaluation. */
    public function testSharedFinalize_anonymous_Denied(): void
    {
        $this->assertDraftExists();
        $response = $this->dispatchAs(
            'POST',
            '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize',
            0
        );
        self::assertSame(403, $response->get_status(), $this->statusMessage($response));
        self::assertSame('CLINIC_INVALID_NONCE', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
        $this->assertDoctorAllowed('finalize');
    }

    public function testVisitRecord_doctor_Allowed(): void
    {
        $this->assertVisitExists();
        $response = $this->dispatchAs(
            'GET',
            '/clinic/v1/visits/' . $this->visitId . '/record',
            $this->doctorId,
            ['location_id' => $this->locationId]
        );
        $data = $response->get_data();
        self::assertSame(200, $response->get_status(), $this->statusMessage($response));
        self::assertSame($this->visitId, (int) ($data['data']['visit']['id'] ?? 0), $this->statusMessage($response));
    }

    public function testVisitRecord_patient_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_PATIENT, 'record');
    }

    public function testVisitRecord_secretary_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_SECRETARY, 'record');
    }

    public function testVisitRecord_accountant_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_ACCOUNTANT, 'record');
    }

    public function testVisitRecord_manager_Denied(): void
    {
        $this->assertDeniedAsRole(RolesAndCapabilities::ROLE_MANAGER, 'record');
    }

    /** Anonymous request is refused by nonce validation before capability evaluation. */
    public function testVisitRecord_anonymous_Denied(): void
    {
        $this->assertVisitExists();
        $response = $this->dispatchAs(
            'GET',
            '/clinic/v1/visits/' . $this->visitId . '/record',
            0,
            ['location_id' => $this->locationId]
        );
        self::assertSame(403, $response->get_status(), $this->statusMessage($response));
        self::assertSame('CLINIC_INVALID_NONCE', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
        $this->assertDoctorAllowed('record');
    }

    private function assertDeniedAsRole(string $role, string $route): void
    {
        if ($route === 'finalize') {
            $this->assertDraftExists();
            $path = '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize';
        } else {
            $this->assertVisitExists();
            $path = '/clinic/v1/visits/' . $this->visitId . '/record';
        }
        $userId = $this->userWithRole($role);
        if (RolesAndCapabilities::ROLE_PATIENT !== $role) {
            // Staff actors hold an ACTIVE membership of the target Clinic, so the
            // staff-scoped trusted-clinic gate is satisfied and the capability gate
            // produces the refusal. WordPress 7.1.3 applies
            // rest_request_before_callbacks before the endpoint permission_callback
            // (class-wp-rest-server.php:1256 then :1259), so without a membership the
            // gate answers first with 403 CLINIC_SCOPE_UNAVAILABLE
            // (TrustedClinicEstablisher::unavailable('membership')) and the capability
            // refusal is not exercised. Same fixture pattern as the merged
            // RoleManagementGTest staff cells.
            $membershipId = cpms_test_seed_membership($userId, $this->clinicId, $role);
            self::assertGreaterThan(0, $membershipId, 'fixture: active staff membership exists');
        }
        $params = $route === 'record' ? ['location_id' => $this->locationId] : [];
        $response = $this->dispatchAs($route === 'record' ? 'GET' : 'POST', $path, $userId, $params);
        self::assertSame(403, $response->get_status(), $this->statusMessage($response));
        self::assertSame('CLINIC_PERMISSION_DENIED', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
        $this->assertDoctorAllowed($route);
    }

    private function assertDoctorAllowed(string $route): void
    {
        if ($route === 'finalize') {
            $path = '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize';
            $this->assertDraftExists();
            $response = $this->dispatchAs('POST', $path, $this->doctorId);
            $expectedId = $this->prescriptionId;
            $identity = (int) ($response->get_data()['data']['id'] ?? 0);
        } else {
            $path = '/clinic/v1/visits/' . $this->visitId . '/record';
            $this->assertVisitExists();
            $response = $this->dispatchAs('GET', $path, $this->doctorId, ['location_id' => $this->locationId]);
            $expectedId = $this->visitId;
            $identity = (int) ($response->get_data()['data']['visit']['id'] ?? 0);
        }
        self::assertSame(200, $response->get_status(), $this->statusMessage($response));
        self::assertSame($expectedId, $identity, $this->statusMessage($response));
    }

    private function assertDraftExists(): void
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, clinic_id, status FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE id = %d',
            $this->prescriptionId
        ), ARRAY_A);
        self::assertNotEmpty($row, 'fixture: target prescription exists before route request');
        self::assertSame($this->clinicId, (int) $row['clinic_id']);
        self::assertSame('draft', (string) $row['status']);
    }

    private function assertVisitExists(): void
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, clinic_id, location_id FROM ' . $wpdb->prefix . 'cpms_visits WHERE id = %d',
            $this->visitId
        ), ARRAY_A);
        self::assertNotEmpty($row, 'fixture: target visit exists before route request');
        self::assertSame($this->clinicId, (int) $row['clinic_id']);
        self::assertSame($this->locationId, (int) $row['location_id']);
    }

    /** @param array<string, mixed> $params */
    private function dispatchAs(string $method, string $path, int $userId, array $params = []): WP_REST_Response
    {
        App::resetScope();
        ScopeContext::clear();
        PatientTwoProofTestHelper::acting_as($userId);
        if (isset($this->sessionCookies[$userId])) {
            $_COOKIE[LOGGED_IN_COOKIE] = $this->sessionCookies[$userId];
        }
        $request = new WP_REST_Request($method, $path);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        if ($userId > 0) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        $request->set_header('X-CPMS-Location-Id', (string) $this->locationId);
        return rest_do_request($request);
    }

    private function statusMessage(WP_REST_Response $response): string
    {
        $data = $response->get_data();
        return sprintf('route response actual_status=%d actual_code=%s',
            $response->get_status(), is_array($data) ? (string) ($data['code'] ?? 'none') : 'none');
    }

    private function userWithRole(string $role): int
    {
        $id = (int) self::factory()->user->create(['role' => $role]);
        self::assertGreaterThan(0, $id);
        $this->users[] = $id;
        $expiration = time() + 3600;
        $token = \WP_Session_Tokens::get_instance($id)->create($expiration);
        $this->sessionCookies[$id] = wp_generate_auth_cookie($id, $expiration, 'logged_in', $token);
        return $id;
    }
}
