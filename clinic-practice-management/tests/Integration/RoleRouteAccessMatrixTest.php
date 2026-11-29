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

/**
 * Representative REST access cells sourced from the API contract and role presets.
 * Expected cells follow docs/api/api-contract.md:87, 102, 108, 121, 195,
 * 225, 230, and RolesAndCapabilities.php:19-25, 123-180.
 *
 * Actor table: anonymous = no user/membership; patient = patient role + linked record;
 * staff roles = matching WP role + active clinic membership. Requests send X-CPMS-Clinic-Id.
 */
final class RoleRouteAccessMatrixTest extends WP_UnitTestCase
{
    private int $organizationId = 0;
    private int $clinicId = 0;
    private int $patientId = 0;
    private int $clinicianId = 0;
    private int $patientUserId = 0;
    private int $actorId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', [
            'name' => 'Role matrix ' . $tag, 'slug' => 'role-matrix-' . $tag, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->organizationId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->organizationId, 'fixture: organization exists');
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $this->organizationId, 'name' => 'Role matrix', 'slug' => 'role-matrix-' . $tag,
            'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->clinicId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->clinicId, 'fixture: Clinic exists');

        $this->patientId = $this->insertPatient($now, $tag);
        $this->clinicianId = $this->insertClinician($now, $tag);
        self::assertGreaterThan(0, $this->patientId, 'fixture: patient exists');
        self::assertGreaterThan(0, $this->clinicianId, 'fixture: clinician exists');

        $this->patientUserId = $this->makeUser('cpms_patient');
        $wpdb->insert($wpdb->prefix . 'cpms_patient_user_links', [
            'clinic_id' => $this->clinicId, 'patient_id' => $this->patientId,
            'wp_user_id' => $this->patientUserId, 'mobile_at_link' => '09120000000', 'is_primary' => 1,
            'linked_at' => $now,
        ]);
        self::assertGreaterThan(0, (int) $wpdb->insert_id, 'fixture: patient-to-user link exists');
        $proof = PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            $this->clinicId,
            $this->patientId,
            ['full_identity' => true, 'seed_session_scope' => true, 'set_current_user' => false]
        );
        self::assertNotEmpty($proof['token'] ?? '', 'fixture: patient session proof exists');
    }

    protected function tearDown(): void
    {
        PatientTwoProofTestHelper::reset();
        wp_set_current_user(0);
        App::resetScope();
        ScopeContext::clear();
        if ($this->organizationId > 0) {
            global $wpdb;
            $wpdb->delete($wpdb->prefix . 'cpms_audit_logs', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_user_links', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_logins', ['wp_user_id' => $this->patientUserId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_identity_links', ['organization_id' => $this->organizationId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_identities', ['organization_id' => $this->organizationId]);
            $wpdb->delete($wpdb->prefix . 'cpms_appointments', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patients', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinic_memberships', ['clinic_id' => $this->clinicId]);
            $wpdb->delete($wpdb->prefix . 'cpms_clinics', ['organization_id' => $this->organizationId]);
            $wpdb->delete($wpdb->prefix . 'cpms_organizations', ['id' => $this->organizationId]);
        }
        foreach ([$this->patientUserId, $this->actorId] as $userId) {
            if ($userId > 0) {
                wp_delete_user($userId);
            }
        }
        parent::tearDown();
    }

    public function testPatientPortal_patient_Allowed(): void
    {
        $this->assertCell('/patient/me', 'GET', 'patient', 'allowed');
    }
    public function testPatientPortal_anonymous_Denied(): void
    {
        $this->assertCell('/patient/me', 'GET', 'anonymous', 'denied');
    }
    public function testPatientPortal_secretary_Denied(): void
    {
        $this->assertCell('/patient/me', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'denied');
    }
    public function testPatientPortal_doctor_Denied(): void
    {
        $this->assertCell('/patient/me', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'denied');
    }
    public function testPatientPortal_accountant_Denied(): void
    {
        $this->assertCell('/patient/me', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'denied');
    }
    public function testPatientPortal_manager_Denied(): void
    {
        $this->assertCell('/patient/me', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'denied');
    }

    public function testReception_anonymous_Denied(): void
    {
        $this->assertCell('/patients/{id}', 'GET', 'anonymous', 'denied');
    }
    public function testReception_patient_Denied(): void
    {
        $this->assertCell('/patients/{id}', 'GET', 'patient', 'denied');
    }
    public function testReception_secretary_Allowed(): void
    {
        $this->assertCell('/patients/{id}', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'allowed');
    }
    public function testReception_doctor_Allowed(): void
    {
        $this->assertCell('/patients/{id}', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'allowed');
    }
    public function testReception_accountant_Denied(): void
    {
        $this->assertCell('/patients/{id}', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'denied');
    }
    public function testReception_manager_Allowed(): void
    {
        $this->assertCell('/patients/{id}', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'allowed');
    }

    public function testScheduling_anonymous_Denied(): void
    {
        $this->assertCell('/appointments', 'GET', 'anonymous', 'denied');
    }
    public function testScheduling_patient_Denied(): void
    {
        $this->assertCell('/appointments', 'GET', 'patient', 'denied');
    }
    public function testScheduling_secretary_Allowed(): void
    {
        $this->assertCell('/appointments', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'allowed');
    }
    public function testScheduling_doctor_Allowed(): void
    {
        $this->assertCell('/appointments', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'allowed');
    }
    public function testScheduling_accountant_Denied(): void
    {
        $this->assertCell('/appointments', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'denied');
    }
    public function testScheduling_manager_Denied(): void
    {
        $this->assertCell('/appointments', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'denied');
    }

    public function testFinance_anonymous_Denied(): void
    {
        $this->assertCell('/finance/summary', 'GET', 'anonymous', 'denied');
    }
    public function testFinance_patient_Denied(): void
    {
        $this->assertCell('/finance/summary', 'GET', 'patient', 'denied');
    }
    public function testFinance_secretary_Allowed(): void
    {
        $this->assertCell('/finance/summary', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'allowed');
    }
    public function testFinance_doctor_Allowed(): void
    {
        $this->assertCell('/finance/summary', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'allowed');
    }
    public function testFinance_accountant_Allowed(): void
    {
        $this->assertCell('/finance/summary', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'allowed');
    }
    public function testFinance_manager_Denied(): void
    {
        $this->assertCell('/finance/summary', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'denied');
    }

    public function testReports_anonymous_Denied(): void
    {
        $this->assertCell('/reports', 'GET', 'anonymous', 'denied');
    }
    public function testReports_patient_Denied(): void
    {
        $this->assertCell('/reports', 'GET', 'patient', 'denied');
    }
    public function testReports_secretary_Denied(): void
    {
        $this->assertCell('/reports', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'denied');
    }
    public function testReports_doctor_Allowed(): void
    {
        $this->assertCell('/reports', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'allowed');
    }
    public function testReports_accountant_Allowed(): void
    {
        $this->assertCell('/reports', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'allowed');
    }
    public function testReports_manager_Allowed(): void
    {
        $this->assertCell('/reports', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'allowed');
    }

    public function testSystem_anonymous_Denied(): void
    {
        $this->assertCell('/config/schedules', 'GET', 'anonymous', 'denied');
    }
    public function testSystem_patient_Denied(): void
    {
        $this->assertCell('/config/schedules', 'GET', 'patient', 'denied');
    }
    public function testSystem_secretary_Denied(): void
    {
        $this->assertCell('/config/schedules', 'GET', RolesAndCapabilities::ROLE_SECRETARY, 'denied');
    }
    public function testSystem_doctor_Denied(): void
    {
        $this->assertCell('/config/schedules', 'GET', RolesAndCapabilities::ROLE_DOCTOR, 'denied');
    }
    public function testSystem_accountant_Denied(): void
    {
        $this->assertCell('/config/schedules', 'GET', RolesAndCapabilities::ROLE_ACCOUNTANT, 'denied');
    }
    public function testSystem_manager_Allowed(): void
    {
        $this->assertCell('/config/schedules', 'GET', RolesAndCapabilities::ROLE_MANAGER, 'allowed');
    }

    private function assertCell(string $route, string $method, string $role, string $expected): void
    {
        $actorId = 0;
        if ($role !== 'anonymous') {
            $actorId = $role === 'patient' ? $this->patientUserId : $this->makeUser($role);
            if ($role !== 'patient') {
                $this->actorId = $actorId;
                $membershipId = App::membership_service()->create_membership($this->clinicId, $actorId, $role);
                self::assertGreaterThan(
                    0,
                    (int) $membershipId,
                    sprintf('role=%s route=%s method=%s expected membership fixture', $role, $route, $method)
                );
            }
        }
        $response = $this->dispatch($route, $method, $actorId);
        $status = $response->get_status();
        $context = sprintf(
            'role=%s route=%s method=%s expected=%s actual=%d',
            $role,
            $route,
            $method,
            $expected,
            $status
        );
        if ($expected === 'allowed') {
            self::assertNotContains(
                $status,
                [401, 403],
                $context
            );
            self::assertContains(
                $status,
                [200, 201, 202, 204, 400, 409, 422, 503],
                $context
            );
        } else {
            self::assertContains(
                $status,
                [401, 403],
                $context
            );
        }
    }

    private function dispatch(string $route, string $method, int $actorId): WP_REST_Response
    {
        $routes = [
            '/patient/me' => ['/clinic/v1/patient/me', []],
            '/patients/{id}' => ['/clinic/v1/patients/' . $this->patientId, []],
            '/appointments' => ['/clinic/v1/appointments', ['date' => '2026-01-15', 'clinician_id' => $this->clinicianId]],
            '/finance/summary' => ['/clinic/v1/finance/summary', ['from' => '2026-01-15', 'to' => '2026-01-15']],
            '/reports' => ['/clinic/v1/reports', []],
            '/config/schedules' => ['/clinic/v1/config/schedules', ['clinician_id' => $this->clinicianId]],
        ];
        PatientTwoProofTestHelper::acting_as($actorId);
        $request = new WP_REST_Request($method, $routes[$route][0]);
        foreach ($routes[$route][1] as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        return rest_do_request($request);
    }

    private function makeUser(string $role): int
    {
        $login = 'role_matrix_' . $role . '_' . bin2hex(random_bytes(4));
        $userId = (int) wp_create_user($login, wp_generate_password(24), $login . '@example.test');
        self::assertGreaterThan(0, $userId, 'fixture: WordPress user exists');
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);
        return $userId;
    }

    private function insertPatient(string $now, string $tag): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => $this->clinicId, 'mrn' => 'RM-' . strtoupper($tag), 'first_name' => 'Matrix',
            'last_name' => 'Patient', 'mobile' => '0912' . (string) random_int(10000000, 99999999),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        return (int) $wpdb->insert_id;
    }

    private function insertClinician(string $now, string $tag): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => $this->clinicId, 'full_name' => 'Matrix Doctor ' . $tag, 'wp_user_id' => 0,
            'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        return (int) $wpdb->insert_id;
    }
}
