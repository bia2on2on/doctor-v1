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
 * Uniform 403 contract for staff REST routes (U1-U6).
 */
final class Uniform403StaffRestTest extends WP_UnitTestCase
{
    private const EXPECTED_CODE = 'CLINIC_PERMISSION_DENIED';
    private const EXPECTED_MSG  = 'دسترسی ندارید';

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

    private function dispatch(string $method, string $route, int $userId, bool $withNonce = true): WP_REST_Response
    {
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        if ($withNonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    private function assertUniform403(WP_REST_Response $res, string $label): string
    {
        $data = $res->get_data();
        $msg  = sprintf(
            '%s: status=%d code=%s message=%s',
            $label,
            $res->get_status(),
            (string) ($data['code'] ?? ''),
            (string) ($data['message'] ?? '')
        );
        self::assertSame(403, $res->get_status(), $msg);
        self::assertSame(self::EXPECTED_CODE, $data['code'] ?? null, $msg);
        self::assertSame(self::EXPECTED_MSG, $data['message'] ?? null, $msg);
        self::assertSame(['status' => 403], $data['data'] ?? null, $msg);

        return (string) wp_json_encode($data);
    }

    public function test_u1_classes_a_b_c_receive_byte_identical_403_on_staff_routes(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');

        $routes = [
            ['GET', '/clinic/v1/queue'],
            ['GET', '/clinic/v1/doctor/portal/context'],
            ['GET', '/clinic/v1/staff/portal/reception/context'],
        ];

        foreach ($routes as [$method, $route]) {
            $jsonA = $this->assertUniform403($this->dispatch($method, $route, 0), 'Class A ' . $route);
            $jsonB = $this->assertUniform403($this->dispatch($method, $route, $this->noMemberUid), 'Class B ' . $route);
            $jsonC = $this->assertUniform403($this->dispatch($method, $route, $this->patientUserId), 'Class C ' . $route);

            self::assertSame($jsonA, $jsonB, 'Class A vs B JSON mismatch on ' . $route);
            self::assertSame($jsonB, $jsonC, 'Class B vs C JSON mismatch on ' . $route);
        }
    }

    public function test_u2_distinct_error_codes_remain_unchanged(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');

        $invalidNonce = $this->dispatch('GET', '/clinic/v1/queue', $this->staffUserId, false);
        $data         = $invalidNonce->get_data();
        $msg          = sprintf(
            'Invalid nonce: status=%d code=%s message=%s',
            $invalidNonce->get_status(),
            (string) ($data['code'] ?? ''),
            (string) ($data['message'] ?? '')
        );
        self::assertSame(403, $invalidNonce->get_status(), $msg);
        self::assertSame('CLINIC_INVALID_NONCE', $data['code'] ?? null, $msg);
    }

    public function test_u3_audit_records_true_reason_before_normalisation(): void
    {
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');

        global $wpdb;
        $table  = $wpdb->prefix . 'cpms_audit_logs';
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action = 'FORBIDDEN_ACCESS_ATTEMPT'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId), 'Class C audit');

        $after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE action = 'FORBIDDEN_ACCESS_ATTEMPT'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        self::assertGreaterThan($before, $after, 'Audit log must record FORBIDDEN_ACCESS_ATTEMPT before normalisation');
    }

    public function test_u4_internal_marker_key_is_stripped_from_response_and_headers(): void
    {
        self::assertGreaterThan(0, $this->noMemberUid, 'Fixture: no-member user must exist');

        $res  = $this->dispatch('GET', '/clinic/v1/queue', $this->noMemberUid);
        $json = $this->assertUniform403($res, 'Marker strip');
        self::assertStringNotContainsString(RestClinicContext::UNIFORM_403_MARKER, $json, 'Internal marker leaked in JSON body');
        self::assertArrayNotHasKey(RestClinicContext::UNIFORM_403_MARKER, $res->get_headers(), 'Internal marker leaked in headers');
    }

    public function test_u5_public_route_behaves_unchanged(): void
    {
        wp_set_current_user(0);
        $request  = new WP_REST_Request('GET', '/clinic/v1/health');
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertSame(
            200,
            $response->get_status(),
            sprintf('Public health route failed: status=%d', $response->get_status())
        );
    }

    public function test_u6_positive_control_authorised_member_succeeds_and_patient_gets_403(): void
    {
        self::assertGreaterThan(0, $this->staffUserId, 'Fixture: staff user must exist');
        self::assertGreaterThan(0, $this->patientUserId, 'Fixture: patient user must exist');

        $ok   = $this->dispatch('GET', '/clinic/v1/queue', $this->staffUserId);
        $data = $ok->get_data();
        self::assertSame(
            200,
            $ok->get_status(),
            sprintf(
                'Positive control failed: status=%d code=%s message=%s',
                $ok->get_status(),
                (string) ($data['code'] ?? ''),
                (string) ($data['message'] ?? '')
            )
        );

        $this->assertUniform403($this->dispatch('GET', '/clinic/v1/queue', $this->patientUserId), 'Patient on staff route');
    }
}
