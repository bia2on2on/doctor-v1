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
 * Notifications route role matrix — 7 cells across
 * GET  /clinic/v1/notifications,
 * POST /clinic/v1/notifications/read,
 * GET  /clinic/v1/rt/notifications.
 *
 * Theme: wrong-role denial vs correct-role access, dispatched through
 * rest_do_request with valid params (route layer; not wire bytes).
 * Tests-only; closes no release criterion.
 *
 * ACTOR table:
 *  - anonymous      : acting_as(0); valid wp_rest nonce; no membership row.
 *  - noMember       : factory user, role subscriber; no membership row.
 *  - manager        : factory user, role cpms_manager; active cpms_clinic_memberships row.
 *  - secretary      : factory user, role cpms_secretary; active membership row.
 *  - doctor         : factory user, role cpms_doctor; active membership row.
 *  - seededPatient  : factory user, role cpms_patient + cpms_patients row + user link;
 *                     PatientTwoProofTestHelper::seed_patient_proof with seed_session_scope.
 *  - victim         : factory user, role subscriber; recipient of fixture rows.
 *  - foreignPatient : cpms_patients row only (no WP user); recipient of a fixture row.
 *
 * Fixture rows go through App::notificationService()->publishToUser /
 * publishToPatient and are asserted to exist with read_at NULL before each call.
 */
final class NotificationsRoleMatrixTest extends WP_UnitTestCase
{
    private int $clinicId        = 0;
    private int $managerUserId   = 0;
    private int $secretaryUserId = 0;
    private int $doctorUserId    = 0;
    private int $noMemberUserId  = 0;
    private int $victimUserId    = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $clinicCount = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics'),
            []
        );
        self::assertSame(1, $clinicCount, 'precondition: exactly one seeded clinic');
        $this->clinicId = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinics') . ' LIMIT 1',
            []
        );
        self::assertGreaterThan(0, $this->clinicId, 'precondition: seeded clinic id');

        $this->managerUserId   = $this->createMember(RolesAndCapabilities::ROLE_MANAGER);
        $this->secretaryUserId = $this->createMember(RolesAndCapabilities::ROLE_SECRETARY);
        $this->doctorUserId    = $this->createMember(RolesAndCapabilities::ROLE_DOCTOR);
        $this->noMemberUserId  = (int) self::factory()->user->create(['role' => 'subscriber']);
        $this->victimUserId    = (int) self::factory()->user->create(['role' => 'subscriber']);
    }

    protected function tearDown(): void
    {
        PatientTwoProofTestHelper::reset();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        parent::tearDown();
    }

    private function createMember(string $role): int
    {
        $userId = (int) self::factory()->user->create(['role' => $role]);
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok  = $wpdb->query(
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
        self::assertSame(1, $ok, 'fixture: membership row inserted');

        return $userId;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $route, int $userId, array $params = [], array $headers = []): WP_REST_Response
    {
        PatientTwoProofTestHelper::acting_as($userId);
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        return rest_do_request($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Response $res): array
    {
        $data = $res->get_data();
        self::assertIsArray($data, 'response envelope is an array');

        return is_array($data['data'] ?? null) ? $data['data'] : [];
    }

    private function assertErrorEnvelope(WP_REST_Response $res, int $status, string $code, string $label): void
    {
        $data = $res->get_data();
        self::assertIsArray($data, $label . ': error envelope is an array');
        $msg = sprintf('%s: status=%d code=%s', $label, $res->get_status(), (string) ($data['code'] ?? ''));
        self::assertSame($status, $res->get_status(), $msg);
        self::assertSame($code, (string) ($data['code'] ?? ''), $msg);
        self::assertSame($status, (int) (isset($data['data']['status']) ? $data['data']['status'] : 0), $msg);
    }

    private function publishUserRow(int $recipientUserId): int
    {
        $id = App::notificationService()->publishToUser(
            $this->clinicId,
            $recipientUserId,
            'queue_called',
            [
                'patient_name' => 'NRM Patient',
                'doctor_name'  => 'NRM Doctor',
                'clinic_name'  => 'NRM Clinic',
            ],
            'nrm:u:' . uniqid('', false)
        );
        self::assertNotNull($id, 'fixture: user notification published');
        self::assertGreaterThan(0, (int) $id, 'fixture: user notification id is positive');

        return (int) $id;
    }

    private function publishPatientRow(int $patientId): int
    {
        $id = App::notificationService()->publishToPatient(
            $this->clinicId,
            $patientId,
            'appt_reminder',
            [
                'doctor_name'      => 'NRM Doctor',
                'appointment_date' => '1405-09-10',
                'appointment_time' => '10:30',
            ],
            'nrm:p:' . uniqid('', false)
        );
        self::assertNotNull($id, 'fixture: patient notification published');
        self::assertGreaterThan(0, (int) $id, 'fixture: patient notification id is positive');

        return (int) $id;
    }

    /**
     * @return array{id: int, read_at: string|null}
     */
    private function notifRow(int $notifId): array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, read_at FROM ' . $wpdb->prefix . 'cpms_notifications WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $notifId
            ),
            ARRAY_A
        );
        self::assertTrue(is_array($row), 'fixture: notification row exists for id ' . $notifId);

        return [
            'id'      => (int) $row['id'],
            'read_at' => null === $row['read_at'] ? null : (string) $row['read_at'],
        ];
    }

    private function insertNotifPatient(string $mobile, string $mrn): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok  = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, national_id, birth_date, status, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $mrn,
                'NotifRole',
                'Matrix',
                $mobile,
                PatientTwoProofTestHelper::next_valid_national_id(),
                '1990-01-01',
                'active',
                $now,
                $now
            )
        );
        self::assertSame(1, $ok, 'fixture: patient row inserted for mrn ' . $mrn);

        return (int) $wpdb->insert_id;
    }

    // --- GET /clinic/v1/notifications ---

    public function test_get_notifications_anonymous_401_clinic_unauthorized(): void
    {
        $victimId = $this->publishUserRow($this->victimUserId);
        $before   = $this->notifRow($victimId);
        self::assertNull($before['read_at'], 'fixture: victim read_at starts NULL');

        $res = $this->dispatch('GET', '/clinic/v1/notifications', 0);
        $this->assertErrorEnvelope($res, 401, 'CLINIC_UNAUTHORIZED', 'GET notifications anonymous');

        $after = $this->notifRow($victimId);
        self::assertNull($after['read_at'], 'victim read_at stays NULL after anonymous GET');
    }

    public function test_get_notifications_manager_200_inbox_without_victim(): void
    {
        $victimId = $this->publishUserRow($this->victimUserId);
        $before   = $this->notifRow($victimId);
        self::assertNull($before['read_at'], 'fixture: victim read_at starts NULL');

        $res = $this->dispatch('GET', '/clinic/v1/notifications', $this->managerUserId);
        $data = $res->get_data();
        $msg  = sprintf(
            'GET notifications manager: status=%d code=%s',
            $res->get_status(),
            (string) (is_array($data) ? ($data['code'] ?? '') : '')
        );
        self::assertSame(200, $res->get_status(), $msg);

        $payload = $this->payload($res);
        self::assertArrayHasKey('notifications', $payload, 'inbox payload has notifications key');
        $rows = $payload['notifications'];
        self::assertIsArray($rows, 'inbox notifications is an array');
        self::assertCount(0, $rows, 'manager inbox has no rows');
        self::assertSame(0, (int) ($payload['unread_count'] ?? -1), 'manager unread_count is 0');
        $returnedIds = array_map('intval', array_column($rows, 'id'));
        self::assertNotContains($victimId, $returnedIds, 'victim row id is not in manager inbox');
    }

    // --- POST /clinic/v1/notifications/read ---

    public function test_post_notifications_read_no_member_403_proof_failed(): void
    {
        $victimId = $this->publishUserRow($this->victimUserId);
        $before   = $this->notifRow($victimId);
        self::assertNull($before['read_at'], 'fixture: victim read_at starts NULL');

        $res = $this->dispatch(
            'POST',
            '/clinic/v1/notifications/read',
            $this->noMemberUserId,
            ['ids' => [$victimId]]
        );
        $this->assertErrorEnvelope($res, 403, 'CLINIC_PATIENT_PROOF_FAILED', 'POST notifications read no member');

        $after = $this->notifRow($victimId);
        self::assertNull($after['read_at'], 'victim read_at stays NULL after denied POST read');
    }

    public function test_post_notifications_read_secretary_marked1_victim_null(): void
    {
        $ownId    = $this->publishUserRow($this->secretaryUserId);
        $victimId = $this->publishUserRow($this->victimUserId);
        self::assertNull($this->notifRow($ownId)['read_at'], 'fixture: secretary row read_at starts NULL');
        self::assertNull($this->notifRow($victimId)['read_at'], 'fixture: victim read_at starts NULL');

        $res = $this->dispatch(
            'POST',
            '/clinic/v1/notifications/read',
            $this->secretaryUserId,
            ['ids' => [$ownId]]
        );
        $msg = sprintf(
            'POST notifications read secretary: status=%d',
            $res->get_status()
        );
        self::assertSame(200, $res->get_status(), $msg);
        $payload = $this->payload($res);
        self::assertSame(1, (int) ($payload['marked'] ?? -1), 'secretary marked count is 1');

        self::assertNotNull($this->notifRow($ownId)['read_at'], 'secretary own read_at is set after POST read');
        self::assertNull($this->notifRow($victimId)['read_at'], 'victim read_at stays NULL after secretary POST read');
    }

    public function test_post_notifications_read_patient_flips_own_foreign_null(): void
    {
        $ownMobile     = '09140000101';
        $foreignMobile = '09140000102';
        $ownPatientId     = $this->insertNotifPatient($ownMobile, 'MR-NRM-A');
        $foreignPatientId = $this->insertNotifPatient($foreignMobile, 'MR-NRM-B');

        $patientUserId = (int) self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_PATIENT]);
        PatientTwoProofTestHelper::seed_patient_proof(
            $patientUserId,
            $this->clinicId,
            $ownPatientId,
            [
                'mobile'             => $ownMobile,
                'seed_session_scope' => true,
            ]
        );

        $ownId     = $this->publishPatientRow($ownPatientId);
        $foreignId = $this->publishPatientRow($foreignPatientId);
        self::assertNull($this->notifRow($ownId)['read_at'], 'fixture: own patient row read_at starts NULL');
        self::assertNull($this->notifRow($foreignId)['read_at'], 'fixture: foreign patient row read_at starts NULL');

        $res = $this->dispatch(
            'POST',
            '/clinic/v1/notifications/read',
            $patientUserId,
            ['all' => true]
        );
        $msg = sprintf(
            'POST notifications read seeded patient: status=%d',
            $res->get_status()
        );
        self::assertSame(200, $res->get_status(), $msg);
        $payload = $this->payload($res);
        self::assertSame(1, (int) ($payload['marked'] ?? -1), 'seeded patient marked count is 1');

        self::assertNotNull($this->notifRow($ownId)['read_at'], 'own patient read_at is set after mark-read');
        self::assertNull($this->notifRow($foreignId)['read_at'], 'foreign patient read_at stays NULL after mark-read');
    }

    // --- GET /clinic/v1/rt/notifications ---

    public function test_get_rt_notifications_no_member_403_proof_failed(): void
    {
        $victimId = $this->publishUserRow($this->victimUserId);
        $before   = $this->notifRow($victimId);
        self::assertNull($before['read_at'], 'fixture: victim read_at starts NULL');

        $res = $this->dispatch('GET', '/clinic/v1/rt/notifications', $this->noMemberUserId);
        $this->assertErrorEnvelope($res, 403, 'CLINIC_PATIENT_PROOF_FAILED', 'GET rt notifications no member');

        $after = $this->notifRow($victimId);
        self::assertNull($after['read_at'], 'victim read_at stays NULL after denied GET rt');
    }

    public function test_get_rt_notifications_doctor_200_etag_304(): void
    {
        $ownId = $this->publishUserRow($this->doctorUserId);
        self::assertNull($this->notifRow($ownId)['read_at'], 'fixture: doctor row read_at starts NULL');

        $res = $this->dispatch('GET', '/clinic/v1/rt/notifications', $this->doctorUserId);
        $msg = sprintf(
            'GET rt notifications doctor: status=%d',
            $res->get_status()
        );
        self::assertSame(200, $res->get_status(), $msg);
        $etag = (string) ($res->get_headers()['ETag'] ?? '');
        self::assertNotSame('', $etag, 'GET rt doctor: ETag header is present');

        $payload = $this->payload($res);
        self::assertArrayHasKey('notifications', $payload, 'rt payload has notifications key');
        self::assertCount(1, $payload['notifications'], 'rt payload returns the one doctor row');
        self::assertGreaterThan(0, (int) ($payload['last_id'] ?? 0), 'rt last_id is positive');

        $res2 = $this->dispatch(
            'GET',
            '/clinic/v1/rt/notifications',
            $this->doctorUserId,
            [],
            ['If-None-Match' => $etag]
        );
        $msg2 = sprintf(
            'GET rt notifications doctor If-None-Match: status=%d',
            $res2->get_status()
        );
        self::assertSame(304, $res2->get_status(), $msg2);
        self::assertSame($etag, (string) ($res2->get_headers()['ETag'] ?? ''), '304 response carries the same ETag');
    }
}
