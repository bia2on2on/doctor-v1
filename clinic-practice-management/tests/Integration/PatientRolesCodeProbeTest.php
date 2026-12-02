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
 * TEMPORARY elimination probe (PATIENT-ROLES-7, push P8).
 *
 * Candidate values are encoded in test names because CI annotations expose only
 * the failing name and file:line, never expected/actual. Each exclusive family
 * has exactly one name whose assertion is true of the live response.
 */
final class PatientRolesCodeProbeTest extends WP_UnitTestCase
{
    private const CODE_CANDIDATES = [
        'CLINIC_PERMISSION_DENIED',
        'CLINIC_INVALID_NONCE',
        'CLINIC_FORBIDDEN',
        'CLINIC_SCOPE_UNAVAILABLE',
        'CLINIC_SCOPE_REQUIRED',
        'CLINIC_NOT_FOUND',
        'CLINIC_UNAUTHORIZED',
        'rest_forbidden',
        'rest_cookie_invalid_nonce',
        'rest_no_route',
    ];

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

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $probes = null;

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
            'name' => 'Code probe ' . $tag,
            'slug' => 'code-probe-' . $tag,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->organizationId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $this->organizationId,
            'name' => 'Code probe',
            'slug' => 'code-probe-clinic-' . $tag,
            'timezone' => 'UTC',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->clinicId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_locations', [
            'clinic_id' => $this->clinicId,
            'name' => 'Main',
            'slug' => 'code-probe-loc-' . $tag,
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
            'full_name' => 'Probe Doctor',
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
            'mrn' => 'CP-' . strtoupper($tag),
            'first_name' => 'Probe',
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
            'prescription_number' => 'CPRX-' . strtoupper($tag),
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

    // ---------- Family A: finalize, secretary, status ----------

    public function testProbeFinalizeSecretary_status_is_200(): void
    {
        $this->assertStatusEquals(200, $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_status_is_401(): void
    {
        $this->assertStatusEquals(401, $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_status_is_403(): void
    {
        $this->assertStatusEquals(403, $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_status_is_404(): void
    {
        $this->assertStatusEquals(404, $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_status_is_409(): void
    {
        $this->assertStatusEquals(409, $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_status_is_422(): void
    {
        $this->assertStatusEquals(422, $this->finalizeProbe('secretary'));
    }

    // ---------- Family B: finalize, secretary, error code ----------

    public function testProbeFinalizeSecretary_code_is_CLINIC_PERMISSION_DENIED(): void
    {
        $this->assertCodeEquals('CLINIC_PERMISSION_DENIED', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_INVALID_NONCE(): void
    {
        $this->assertCodeEquals('CLINIC_INVALID_NONCE', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_FORBIDDEN(): void
    {
        $this->assertCodeEquals('CLINIC_FORBIDDEN', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_SCOPE_UNAVAILABLE(): void
    {
        $this->assertCodeEquals('CLINIC_SCOPE_UNAVAILABLE', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_SCOPE_REQUIRED(): void
    {
        $this->assertCodeEquals('CLINIC_SCOPE_REQUIRED', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_NOT_FOUND(): void
    {
        $this->assertCodeEquals('CLINIC_NOT_FOUND', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_CLINIC_UNAUTHORIZED(): void
    {
        $this->assertCodeEquals('CLINIC_UNAUTHORIZED', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_rest_forbidden(): void
    {
        $this->assertCodeEquals('rest_forbidden', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_rest_cookie_invalid_nonce(): void
    {
        $this->assertCodeEquals('rest_cookie_invalid_nonce', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_rest_no_route(): void
    {
        $this->assertCodeEquals('rest_no_route', $this->finalizeProbe('secretary'));
    }

    public function testProbeFinalizeSecretary_code_is_one_of_listed(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertContains(
            $this->code($probe),
            self::CODE_CANDIDATES,
            $this->message($probe) . ' listed=' . implode(',', self::CODE_CANDIDATES)
        );
    }

    // ---------- Family C: finalize, secretary, response shape ----------

    public function testProbeFinalizeSecretary_shape_is_wp_rest_response(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertInstanceOf(WP_REST_Response::class, $probe['response'], $this->message($probe));
    }

    public function testProbeFinalizeSecretary_shape_get_data_is_array(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertIsArray($probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeFinalizeSecretary_shape_has_key_code(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertArrayHasKey('code', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeFinalizeSecretary_shape_has_key_message(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertArrayHasKey('message', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeFinalizeSecretary_shape_has_key_data_status(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertArrayHasKey('status', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeFinalizeSecretary_shape_is_error_true(): void
    {
        $probe = $this->finalizeProbe('secretary');
        $data = (array) $probe['response']->get_data();
        self::assertTrue(($data['error'] ?? null) === true, $this->message($probe));
    }

    // ---------- Family D: finalize, secretary, nonce ----------

    public function testProbeFinalizeSecretary_nonce_header_verifies_for_secretary(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertTrue((bool) $probe['nonce_verifies'], $this->message($probe) . ' nonce_header_present=' . ($probe['nonce'] !== '' ? 'yes' : 'no'));
    }

    public function testProbeFinalizeSecretary_current_user_id_is_secretary_at_call_time(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertSame((int) $probe['actor_id'], (int) $probe['current_user_id_at_call'], $this->message($probe));
    }

    // ---------- Family F: finalize, secretary, capability truth ----------

    public function testProbeFinalizeSecretary_actor_has_cap_rx_create(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertTrue((bool) $probe['has_rx_create'], $this->message($probe));
    }

    public function testProbeFinalizeSecretary_actor_has_cap_medical_read(): void
    {
        $probe = $this->finalizeProbe('secretary');
        self::assertTrue((bool) $probe['has_medical_read'], $this->message($probe));
    }

    // ---------- Family E: finalize, doctor control ----------

    public function testProbeFinalizeDoctorControl_status_is_200(): void
    {
        $this->assertStatusEquals(200, $this->finalizeProbe('doctor'));
    }

    public function testProbeFinalizeDoctorControl_status_is_403(): void
    {
        $this->assertStatusEquals(403, $this->finalizeProbe('doctor'));
    }

    public function testProbeFinalizeDoctorControl_status_is_404(): void
    {
        $this->assertStatusEquals(404, $this->finalizeProbe('doctor'));
    }

    public function testProbeFinalizeDoctorControl_code_is_CLINIC_INVALID_NONCE(): void
    {
        $this->assertCodeEquals('CLINIC_INVALID_NONCE', $this->finalizeProbe('doctor'));
    }

    // ---------- Family A: visit record, secretary, status ----------

    public function testProbeVisitRecordSecretary_status_is_200(): void
    {
        $this->assertStatusEquals(200, $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_status_is_401(): void
    {
        $this->assertStatusEquals(401, $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_status_is_403(): void
    {
        $this->assertStatusEquals(403, $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_status_is_404(): void
    {
        $this->assertStatusEquals(404, $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_status_is_409(): void
    {
        $this->assertStatusEquals(409, $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_status_is_422(): void
    {
        $this->assertStatusEquals(422, $this->recordProbe('secretary'));
    }

    // ---------- Family B: visit record, secretary, error code ----------

    public function testProbeVisitRecordSecretary_code_is_CLINIC_PERMISSION_DENIED(): void
    {
        $this->assertCodeEquals('CLINIC_PERMISSION_DENIED', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_INVALID_NONCE(): void
    {
        $this->assertCodeEquals('CLINIC_INVALID_NONCE', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_FORBIDDEN(): void
    {
        $this->assertCodeEquals('CLINIC_FORBIDDEN', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_SCOPE_UNAVAILABLE(): void
    {
        $this->assertCodeEquals('CLINIC_SCOPE_UNAVAILABLE', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_SCOPE_REQUIRED(): void
    {
        $this->assertCodeEquals('CLINIC_SCOPE_REQUIRED', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_NOT_FOUND(): void
    {
        $this->assertCodeEquals('CLINIC_NOT_FOUND', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_CLINIC_UNAUTHORIZED(): void
    {
        $this->assertCodeEquals('CLINIC_UNAUTHORIZED', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_rest_forbidden(): void
    {
        $this->assertCodeEquals('rest_forbidden', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_rest_cookie_invalid_nonce(): void
    {
        $this->assertCodeEquals('rest_cookie_invalid_nonce', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_rest_no_route(): void
    {
        $this->assertCodeEquals('rest_no_route', $this->recordProbe('secretary'));
    }

    public function testProbeVisitRecordSecretary_code_is_one_of_listed(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertContains(
            $this->code($probe),
            self::CODE_CANDIDATES,
            $this->message($probe) . ' listed=' . implode(',', self::CODE_CANDIDATES)
        );
    }

    // ---------- Family C: visit record, secretary, response shape ----------

    public function testProbeVisitRecordSecretary_shape_is_wp_rest_response(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertInstanceOf(WP_REST_Response::class, $probe['response'], $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_shape_get_data_is_array(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertIsArray($probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_shape_has_key_code(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertArrayHasKey('code', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_shape_has_key_message(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertArrayHasKey('message', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_shape_has_key_data_status(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertArrayHasKey('status', (array) $probe['response']->get_data(), $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_shape_is_error_true(): void
    {
        $probe = $this->recordProbe('secretary');
        $data = (array) $probe['response']->get_data();
        self::assertTrue(($data['error'] ?? null) === true, $this->message($probe));
    }

    // ---------- Family F: visit record, secretary, capability truth ----------

    public function testProbeVisitRecordSecretary_actor_has_cap_rx_create(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertTrue((bool) $probe['has_rx_create'], $this->message($probe));
    }

    public function testProbeVisitRecordSecretary_actor_has_cap_medical_read(): void
    {
        $probe = $this->recordProbe('secretary');
        self::assertTrue((bool) $probe['has_medical_read'], $this->message($probe));
    }

    // ---------- Family E: visit record, doctor control ----------

    public function testProbeVisitRecordDoctorControl_status_is_200(): void
    {
        $this->assertStatusEquals(200, $this->recordProbe('doctor'));
    }

    public function testProbeVisitRecordDoctorControl_status_is_403(): void
    {
        $this->assertStatusEquals(403, $this->recordProbe('doctor'));
    }

    public function testProbeVisitRecordDoctorControl_status_is_404(): void
    {
        $this->assertStatusEquals(404, $this->recordProbe('doctor'));
    }

    public function testProbeVisitRecordDoctorControl_code_is_CLINIC_INVALID_NONCE(): void
    {
        $this->assertCodeEquals('CLINIC_INVALID_NONCE', $this->recordProbe('doctor'));
    }

    // ---------- probe plumbing ----------

    /** @return array<string, mixed> */
    private function finalizeProbe(string $actor): array
    {
        if (isset(self::$probes['finalize'][$actor])) {
            return self::$probes['finalize'][$actor];
        }
        $this->assertDraftExists();
        $probe = $this->runProbe(
            'finalize',
            'POST',
            '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize',
            $actor,
            []
        );
        self::$probes['finalize'][$actor] = $probe;
        return $probe;
    }

    /** @return array<string, mixed> */
    private function recordProbe(string $actor): array
    {
        if (isset(self::$probes['record'][$actor])) {
            return self::$probes['record'][$actor];
        }
        $this->assertVisitExists();
        $probe = $this->runProbe(
            'record',
            'GET',
            '/clinic/v1/visits/' . $this->visitId . '/record',
            $actor,
            ['location_id' => $this->locationId]
        );
        self::$probes['record'][$actor] = $probe;
        return $probe;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function runProbe(string $route, string $method, string $path, string $actor, array $params): array
    {
        if ($actor === 'doctor') {
            $userId = $this->doctorId;
        } elseif ($actor === 'secretary') {
            $userId = $this->userWithRole(RolesAndCapabilities::ROLE_SECRETARY);
        } else {
            $userId = $this->userWithRole(RolesAndCapabilities::ROLE_PATIENT);
        }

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
        $nonce = wp_create_nonce('wp_rest');
        if ($userId > 0) {
            $request->set_header('X-WP-Nonce', $nonce);
        }
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        $request->set_header('X-CPMS-Location-Id', (string) $this->locationId);

        $nonceVerifies = wp_verify_nonce($nonce, 'wp_rest');
        $currentUserId = get_current_user_id();
        $user = get_userdata($userId);
        $response = rest_do_request($request);

        return [
            'route' => $route,
            'actor' => $actor,
            'actor_id' => $userId,
            'current_user_id_at_call' => $currentUserId,
            'nonce' => $nonce,
            'nonce_verifies' => false !== $nonceVerifies && 0 !== $nonceVerifies,
            'has_rx_create' => $user !== false && $user->has_cap(RolesAndCapabilities::RX_CREATE),
            'has_medical_read' => $user !== false && $user->has_cap(RolesAndCapabilities::MEDICAL_READ),
            'response' => $response,
        ];
    }

    /** @param array<string, mixed> $probe */
    private function assertStatusEquals(int $expected, array $probe): void
    {
        self::assertSame($expected, $probe['response']->get_status(), $this->message($probe));
    }

    /** @param array<string, mixed> $probe */
    private function assertCodeEquals(string $expected, array $probe): void
    {
        self::assertSame($expected, $this->code($probe), $this->message($probe));
    }

    /** @param array<string, mixed> $probe */
    private function code(array $probe): string
    {
        $data = $probe['response']->get_data();
        return is_array($data) ? (string) ($data['code'] ?? '') : '';
    }

    /** @param array<string, mixed> $probe */
    private function message(array $probe): string
    {
        $code = $this->code($probe);
        $data = $probe['response']->get_data();
        return sprintf(
            'probe route=%s actor=%s actual_status=%d actual_code=%s data_keys=%s',
            (string) $probe['route'],
            (string) $probe['actor'],
            (int) $probe['response']->get_status(),
            $code === '' ? 'none' : $code,
            is_array($data) ? implode(',', array_keys($data)) : 'none'
        );
    }

    private function assertDraftExists(): void
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE id = %d AND status = %s',
            $this->prescriptionId,
            'draft'
        ), ARRAY_A);
        self::assertNotEmpty($row, 'fixture: target prescription exists before route request');
    }

    private function assertVisitExists(): void
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_visits WHERE id = %d',
            $this->visitId
        ), ARRAY_A);
        self::assertNotEmpty($row, 'fixture: target visit exists before route request');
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
