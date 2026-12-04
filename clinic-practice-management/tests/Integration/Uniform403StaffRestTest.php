<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Rest\RestClinicContext;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Uniform 403 contract for staff REST routes (U1-U6, one method per cell/flow).
 */
final class Uniform403StaffRestTest extends WP_UnitTestCase
{
    private const EXPECTED_BODY = [
        'code'    => 'CLINIC_PERMISSION_DENIED',
        'message' => 'دسترسی ندارید',
        'data'    => [ 'status' => 403 ],
    ];

    private int $clinicId      = 1;
    private int $staffUserId   = 0;
    private int $noMemberUid   = 0;
    private int $patientUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();

        $this->staffUserId = (int) self::factory()->user->create([
            'role' => RolesAndCapabilities::ROLE_SECRETARY,
        ]);
        $this->noMemberUid = (int) self::factory()->user->create([
            'role' => 'subscriber',
        ]);
        $this->patientUserId = (int) self::factory()->user->create([
            'role' => RolesAndCapabilities::ROLE_PATIENT,
        ]);

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinic_memberships
                     (clinic_id, wp_user_id, role_key, status, created_at, updated_at)
                 VALUES (%d, %d, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $this->staffUserId,
                RolesAndCapabilities::ROLE_SECRETARY,
                'active',
                $now,
                $now
            )
        );
    }

    private function dispatch(string $method, string $route, int $userId, bool $withNonce = true, ?string $clinicHeader = '1'): WP_REST_Response
    {
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        if ($withNonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        if ($clinicHeader !== null) {
            $request->set_header('X-CPMS-Clinic-Id', $clinicHeader);
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    private function assertUniform403(WP_REST_Response $res, string $label): string
    {
        $data = $res->get_data();
        $msg  = sprintf(
            '%s: status=%d code=%s message=%s data=%s',
            $label,
            $res->get_status(),
            (string) ($data['code'] ?? ''),
            (string) ($data['message'] ?? ''),
            (string) wp_json_encode($data['data'] ?? null)
        );
        self::assertSame(403, $res->get_status(), $msg);
        self::assertSame(wp_json_encode(self::EXPECTED_BODY), wp_json_encode($data), $msg);

        return (string) wp_json_encode($data);
    }

    // --- U1: Queue ---

    public function test_u1_queue_class_a_anonymous_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', 0), 'U1 Queue A');
    }

    public function test_u1_queue_class_b_no_membership_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->noMemberUid), 'U1 Queue B');
    }

    public function test_u1_queue_class_c_patient_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId), 'U1 Queue C');
    }

    // --- U1: Doctor Portal ---

    public function test_u1_doctor_portal_class_a_anonymous_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/doctor/portal/context', 0), 'U1 Doctor A');
    }

    public function test_u1_doctor_portal_class_b_unlinked_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/doctor/portal/context', $this->noMemberUid), 'U1 Doctor B');
    }

    public function test_u1_doctor_portal_class_c_patient_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/doctor/portal/context', $this->patientUserId), 'U1 Doctor C');
    }

    // --- U1: Reception Portal ---

    public function test_u1_reception_portal_class_a_anonymous_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/reception/context', 0), 'U1 Reception A');
    }

    public function test_u1_reception_portal_class_b_no_membership_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/reception/context', $this->noMemberUid), 'U1 Reception B');
    }

    public function test_u1_reception_portal_class_c_patient_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/reception/context', $this->patientUserId), 'U1 Reception C');
    }

    // --- U1: Finance Portal ---

    public function test_u1_finance_portal_class_a_anonymous_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/finance/context', 0), 'U1 Finance A');
    }

    public function test_u1_finance_portal_class_b_no_membership_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/finance/context', $this->noMemberUid), 'U1 Finance B');
    }

    public function test_u1_finance_portal_class_c_patient_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/staff/portal/finance/context', $this->patientUserId), 'U1 Finance C');
    }

    // --- U2: Distinct codes ---

    public function test_u2_invalid_nonce_stays_distinct(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $res  = $this->dispatch('GET', '/clinic/v1/queue', $this->staffUserId, false);
        $data = $res->get_data();
        $msg  = sprintf('U2 nonce: status=%d code=%s message=%s', $res->get_status(), (string) ($data['code'] ?? ''), (string) ($data['message'] ?? ''));
        self::assertSame(403, $res->get_status(), $msg);
        self::assertSame('CLINIC_INVALID_NONCE', $data['code'] ?? null, $msg);
    }

    public function test_u2_validation_failed_stays_distinct(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $res  = $this->dispatch('GET', '/clinic/v1/queue', $this->staffUserId, true, 'not-an-int');
        $data = $res->get_data();
        $msg  = sprintf('U2 validation: status=%d code=%s message=%s', $res->get_status(), (string) ($data['code'] ?? ''), (string) ($data['message'] ?? ''));
        self::assertSame(422, $res->get_status(), $msg);
        self::assertSame('CLINIC_VALIDATION_FAILED', $data['code'] ?? null, $msg);
    }

    public function test_u2_not_found_stays_distinct(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $res  = $this->dispatch('GET', '/clinic/v1/patients/999999999', $this->staffUserId);
        $data = $res->get_data();
        $msg  = sprintf('U2 not_found: status=%d code=%s message=%s', $res->get_status(), (string) ($data['code'] ?? ''), (string) ($data['message'] ?? ''));
        self::assertSame(404, $res->get_status(), $msg);
        self::assertSame('CLINIC_NOT_FOUND', $data['code'] ?? null, $msg);
    }

    // --- U3: Audit row written before normalisation ---

    public function test_u3_denial_writes_one_forbidden_access_audit_row(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        global $wpdb;
        $table  = $wpdb->prefix . 'cpms_audit_logs';
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action = 'FORBIDDEN_ACCESS_ATTEMPT'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId), 'U3 audit');

        $after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action = 'FORBIDDEN_ACCESS_ATTEMPT'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        self::assertGreaterThan($before, $after, 'One FORBIDDEN_ACCESS_ATTEMPT audit row is written; the reason is not asserted by this test');
    }

    // --- U4: Marker stripped ---

    public function test_u4_marker_stripped_class_a(): void
    {
        $res  = $this->dispatch('GET', '/clinic/v1/queue', 0);
        $json = $this->assertUniform403($res, 'U4 A');
        self::assertStringNotContainsString(RestClinicContext::UNIFORM_403_MARKER, $json);
        self::assertArrayNotHasKey(RestClinicContext::UNIFORM_403_MARKER, $res->get_headers());
    }

    public function test_u4_marker_stripped_class_b(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        $res  = $this->dispatch('GET', '/clinic/v1/queue', $this->noMemberUid);
        $json = $this->assertUniform403($res, 'U4 B');
        self::assertStringNotContainsString(RestClinicContext::UNIFORM_403_MARKER, $json);
        self::assertArrayNotHasKey(RestClinicContext::UNIFORM_403_MARKER, $res->get_headers());
    }

    public function test_u4_marker_stripped_class_c(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $res  = $this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId);
        $json = $this->assertUniform403($res, 'U4 C');
        self::assertStringNotContainsString(RestClinicContext::UNIFORM_403_MARKER, $json);
        self::assertArrayNotHasKey(RestClinicContext::UNIFORM_403_MARKER, $res->get_headers());
    }

    // --- U5: Public route ---

    public function test_u5_public_health_route_unchanged(): void
    {
        wp_set_current_user(0);
        $request  = new WP_REST_Request('GET', '/clinic/v1/health');
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(200, $response->get_status(), sprintf('Public health route status=%d', $response->get_status()));
    }

    // --- U6: Positive control ---

    public function test_u6_positive_control_authorised_member_succeeds(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        $ok   = $this->dispatch('GET', '/clinic/v1/queue', $this->staffUserId);
        $data = $ok->get_data();
        self::assertSame(
            200,
            $ok->get_status(),
            sprintf('U6 positive: status=%d code=%s message=%s', $ok->get_status(), (string) ($data['code'] ?? ''), (string) ($data['message'] ?? ''))
        );
    }

    public function test_u6_patient_on_staff_route_gets_uniform_403(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');
        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId), 'U6 patient');
    }
}
