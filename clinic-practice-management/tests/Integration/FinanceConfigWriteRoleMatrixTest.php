<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Staff REST role matrix for Finance service-catalog write routes (21 cells).
 *
 * Theme: money / service-catalog writes (POST/PUT/DELETE /clinic/v1/config/services).
 * Tests use rest_do_request (not wire bytes). Inherits default test DB + active membership fixtures.
 */
final class FinanceConfigWriteRoleMatrixTest extends WP_UnitTestCase
{
    private const EXPECTED_BODY = [
        'code'    => 'CLINIC_PERMISSION_DENIED',
        'message' => 'دسترسی ندارید',
        'data'    => [ 'status' => 403 ],
    ];

    private int $clinicId         = 1;
    private int $managerUserId    = 0;
    private int $secretaryUserId  = 0;
    private int $doctorUserId     = 0;
    private int $accountantUserId = 0;
    private int $patientUserId    = 0;
    private int $noMemberUserId   = 0;
    private int $serviceId        = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        App::migrations()->migrate();

        $this->managerUserId    = $this->createMember(RolesAndCapabilities::ROLE_MANAGER);
        $this->secretaryUserId  = $this->createMember(RolesAndCapabilities::ROLE_SECRETARY);
        $this->doctorUserId     = $this->createMember(RolesAndCapabilities::ROLE_DOCTOR);
        $this->accountantUserId = $this->createMember(RolesAndCapabilities::ROLE_ACCOUNTANT);
        $this->patientUserId    = (int) self::factory()->user->create([ 'role' => RolesAndCapabilities::ROLE_PATIENT ]);
        $this->noMemberUserId   = (int) self::factory()->user->create([ 'role' => 'subscriber' ]);

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_services
                     (clinic_id, code, name, price, is_active, created_at, updated_at)
                 VALUES (%d, %s, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                'RM-BASE-01',
                'Base Matrix Service',
                100000,
                $now,
                $now
            )
        );
        $this->serviceId = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        parent::tearDown();
    }

    private function createMember(string $role): int
    {
        $userId = (int) self::factory()->user->create([ 'role' => $role ]);
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinic_memberships
                     (clinic_id, wp_user_id, role_key, status, created_at, updated_at)
                 VALUES (%d, %d, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $userId,
                $role,
                'active',
                $now,
                $now
            )
        );

        return $userId;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(string $method, string $route, int $userId, array $body = []): WP_REST_Response
    {
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    private function serviceCount(): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_services';

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /**
     * @return array{name: string, price: int, is_active: int}|null
     */
    private function serviceRow(int $id): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_services';
        $row   = $wpdb->get_row(
            $wpdb->prepare("SELECT name, price, is_active FROM {$table} WHERE id = %d", $id), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ARRAY_A
        );
        if (! is_array($row)) {
            return null;
        }

        return [
            'name'      => (string) $row['name'],
            'price'     => (int) $row['price'],
            'is_active' => (int) $row['is_active'],
        ];
    }

    private function assertDeniedUniform403(WP_REST_Response $res, string $label): void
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
    }

    private function assertCreateDenied(int $userId, string $label): void
    {
        self::assertGreaterThan(0, $this->serviceId, 'Fixture: base service must exist');
        $before = $this->serviceCount();
        $res    = $this->dispatch('POST', '/clinic/v1/config/services', $userId, [
            'code'  => 'RM-DENY-01',
            'name'  => 'Denied Create',
            'price' => 120000,
        ]);
        $this->assertDeniedUniform403($res, $label);
        $after = $this->serviceCount();
        self::assertSame($before, $after, sprintf('%s: row count changed before=%d after=%d', $label, $before, $after));
    }

    private function assertUpdateDenied(int $userId, string $label): void
    {
        $before = $this->serviceRow($this->serviceId);
        self::assertIsArray($before, 'Fixture: target service row must exist');
        $res = $this->dispatch('PUT', '/clinic/v1/config/services/' . $this->serviceId, $userId, [
            'name'  => 'Denied Update',
            'price' => 250000,
        ]);
        $this->assertDeniedUniform403($res, $label);
        $after = $this->serviceRow($this->serviceId);
        self::assertSame($before, $after, sprintf('%s: row mutated before=%s after=%s', $label, (string) wp_json_encode($before), (string) wp_json_encode($after)));
    }

    private function assertDeleteDenied(int $userId, string $label): void
    {
        $before = $this->serviceRow($this->serviceId);
        self::assertIsArray($before, 'Fixture: target service row must exist');
        self::assertSame(1, $before['is_active'], 'Fixture: target service must start active');
        $res = $this->dispatch('DELETE', '/clinic/v1/config/services/' . $this->serviceId, $userId);
        $this->assertDeniedUniform403($res, $label);
        $after = $this->serviceRow($this->serviceId);
        self::assertSame($before, $after, sprintf('%s: row mutated before=%s after=%s', $label, (string) wp_json_encode($before), (string) wp_json_encode($after)));
    }

    // --- POST /clinic/v1/config/services (7 cells) ---

    public function test_post_config_services_manager_allowed(): void
    {
        $before = $this->serviceCount();
        $res    = $this->dispatch('POST', '/clinic/v1/config/services', $this->managerUserId, [
            'code'  => 'RM-NEW-01',
            'name'  => 'Manager Created',
            'price' => 150000,
        ]);
        $data = $res->get_data();
        self::assertSame(
            201,
            $res->get_status(),
            sprintf('POST manager: status=%d code=%s', $res->get_status(), (string) ($data['code'] ?? ''))
        );
        self::assertSame($before + 1, $this->serviceCount(), 'POST manager must insert one service row');
    }

    public function test_post_config_services_secretary_denied(): void
    {
        $this->assertCreateDenied($this->secretaryUserId, 'POST secretary');
    }

    public function test_post_config_services_doctor_denied(): void
    {
        $this->assertCreateDenied($this->doctorUserId, 'POST doctor');
    }

    public function test_post_config_services_accountant_denied(): void
    {
        $this->assertCreateDenied($this->accountantUserId, 'POST accountant');
    }

    public function test_post_config_services_patient_denied(): void
    {
        $this->assertCreateDenied($this->patientUserId, 'POST patient');
    }

    public function test_post_config_services_no_member_denied(): void
    {
        $this->assertCreateDenied($this->noMemberUserId, 'POST no_member');
    }

    public function test_post_config_services_anonymous_denied(): void
    {
        $this->assertCreateDenied(0, 'POST anonymous');
    }

    // --- PUT /clinic/v1/config/services/{id} (7 cells) ---

    public function test_put_config_services_manager_allowed(): void
    {
        $before = $this->serviceRow($this->serviceId);
        self::assertIsArray($before, 'Fixture: target service row must exist');
        $res  = $this->dispatch('PUT', '/clinic/v1/config/services/' . $this->serviceId, $this->managerUserId, [
            'name'  => 'Manager Updated',
            'price' => 200000,
        ]);
        $data = $res->get_data();
        self::assertSame(
            200,
            $res->get_status(),
            sprintf('PUT manager: status=%d code=%s', $res->get_status(), (string) ($data['code'] ?? ''))
        );
        $after = $this->serviceRow($this->serviceId);
        self::assertSame('Manager Updated', $after['name'] ?? null, 'PUT manager must update service name');
    }

    public function test_put_config_services_secretary_denied(): void
    {
        $this->assertUpdateDenied($this->secretaryUserId, 'PUT secretary');
    }

    public function test_put_config_services_doctor_denied(): void
    {
        $this->assertUpdateDenied($this->doctorUserId, 'PUT doctor');
    }

    public function test_put_config_services_accountant_denied(): void
    {
        $this->assertUpdateDenied($this->accountantUserId, 'PUT accountant');
    }

    public function test_put_config_services_patient_denied(): void
    {
        $this->assertUpdateDenied($this->patientUserId, 'PUT patient');
    }

    public function test_put_config_services_no_member_denied(): void
    {
        $this->assertUpdateDenied($this->noMemberUserId, 'PUT no_member');
    }

    public function test_put_config_services_anonymous_denied(): void
    {
        $this->assertUpdateDenied(0, 'PUT anonymous');
    }

    // --- DELETE /clinic/v1/config/services/{id} (7 cells) ---

    public function test_delete_config_services_manager_allowed(): void
    {
        $before = $this->serviceRow($this->serviceId);
        self::assertIsArray($before, 'Fixture: target service row must exist');
        $res  = $this->dispatch('DELETE', '/clinic/v1/config/services/' . $this->serviceId, $this->managerUserId);
        $data = $res->get_data();
        self::assertSame(
            200,
            $res->get_status(),
            sprintf('DELETE manager: status=%d code=%s', $res->get_status(), (string) ($data['code'] ?? ''))
        );
        $after = $this->serviceRow($this->serviceId);
        self::assertSame(0, $after['is_active'] ?? null, 'DELETE manager must deactivate service');
    }

    public function test_delete_config_services_secretary_denied(): void
    {
        $this->assertDeleteDenied($this->secretaryUserId, 'DELETE secretary');
    }

    public function test_delete_config_services_doctor_denied(): void
    {
        $this->assertDeleteDenied($this->doctorUserId, 'DELETE doctor');
    }

    public function test_delete_config_services_accountant_denied(): void
    {
        $this->assertDeleteDenied($this->accountantUserId, 'DELETE accountant');
    }

    public function test_delete_config_services_patient_denied(): void
    {
        $this->assertDeleteDenied($this->patientUserId, 'DELETE patient');
    }

    public function test_delete_config_services_no_member_denied(): void
    {
        $this->assertDeleteDenied($this->noMemberUserId, 'DELETE no_member');
    }

    public function test_delete_config_services_anonymous_denied(): void
    {
        $this->assertDeleteDenied(0, 'DELETE anonymous');
    }
}
