<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class QueueRoleMatrixTest extends WP_UnitTestCase
{
    private int $organizationId = 0;
    protected array $clinics = [];
    protected array $locations = [];
    protected array $patients = [];
    protected array $clinicians = [];
    protected array $actors = [];
    protected array $memberships = [];
    private array $fixtureUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        RolesAndCapabilities::register();
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        wp_set_current_user(0);

        $this->organizationId = $this->insertOrganization();
        foreach (['A', 'B'] as $key) {
            $this->clinics[$key] = $this->insertClinic($key);
            $this->locations[$key] = $this->insertLocation($this->clinics[$key]);
            $this->patients[$key] = $this->insertPatient($this->clinics[$key]);
            $this->clinicians[$key] = $this->insertClinician($this->clinics[$key]);
            self::assertGreaterThan(0, $this->clinics[$key]);
            self::assertGreaterThan(0, $this->locations[$key]);
            self::assertGreaterThan(0, $this->patients[$key]);
            self::assertGreaterThan(0, $this->clinicians[$key]);
        }
        foreach ([
            'secretary' => RolesAndCapabilities::ROLE_SECRETARY,
            'doctor' => RolesAndCapabilities::ROLE_DOCTOR,
            'accountant' => RolesAndCapabilities::ROLE_ACCOUNTANT,
            'manager' => RolesAndCapabilities::ROLE_MANAGER,
        ] as $key => $role) {
            $this->actors[$key] = $this->makeUser($role);
            $this->memberships[$key] = cpms_test_seed_membership($this->actors[$key], $this->clinics['A'], $role);
        }
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        $this->purgeRows();
        foreach ($this->fixtureUsers as $userId) {
            wp_delete_user($userId);
        }
        parent::tearDown();
    }

    protected function clinic(string $key): int
    {
        return $this->clinics[$key];
    }

    protected function slot(string $key): array
    {
        global $wpdb;
        $date = (new \DateTimeImmutable('+14 days', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_schedule_slots', [
            'clinic_id' => $this->clinics[$key],
            'location_id' => $this->locations[$key],
            'clinician_id' => $this->clinicians[$key],
            'slot_date' => $date,
            'slot_time' => '14:00:00',
            'duration_min' => 20,
            'capacity' => 1,
            'booked_count' => 0,
            'held_count' => 0,
            'is_open' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $slotId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $slotId);

        return ['slot_id' => $slotId, 'date' => $date, 'time' => '14:00'];
    }

    protected function appointment(string $key): array
    {
        global $wpdb;
        $slot = $this->slot($key);
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_appointments', [
            'clinic_id' => $this->clinics[$key],
            'location_id' => $this->locations[$key],
            'reference_code' => 'ROLE-' . bin2hex(random_bytes(6)),
            'patient_id' => $this->patients[$key],
            'clinician_id' => $this->clinicians[$key],
            'slot_id' => $slot['slot_id'],
            'slot_date' => $slot['date'],
            'slot_time' => $slot['time'] . ':00',
            'duration_min' => 20,
            'slot_end_time' => '14:20:00',
            'status' => 'confirmed',
            'confirmed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $appointmentId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $appointmentId);

        return ['id' => $appointmentId] + $slot;
    }

    protected function visit(string $key, string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $wpdb->insert($wpdb->prefix . 'cpms_visits', [
            'clinic_id' => $this->clinics[$key],
            'location_id' => $this->locations[$key],
            'clinician_id' => $this->clinicians[$key],
            'patient_id' => $this->patients[$key],
            'source' => 'walk_in',
            'status' => $status,
            'visit_date' => $date,
            'check_in_at' => $date . ' 10:00:00.000',
            'waiting_since' => $date . ' 10:00:00.000',
            'called_at' => $status === 'called' ? $date . ' 10:05:00.000' : null,
            'active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    protected function dispatch(string $method, string $route, int $actorId, array $params = [], string $clinic = 'A', bool $reception = false): WP_REST_Response
    {
        wp_set_current_user($actorId);
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinics[$clinic]);
        if ($reception) {
            $request->set_header('X-CPMS-Location-Id', (string) $this->locations[$clinic]);
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    protected function assertUniform(WP_REST_Response $response): void
    {
        self::assertSame(403, $response->get_status());
        self::assertSame([
            'code' => 'CLINIC_PERMISSION_DENIED',
            'message' => 'دسترسی ندارید',
            'data' => ['status' => 403],
        ], $response->get_data());
    }

    protected function status(string $table, int $id): ?string
    {
        return App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table($table) . ' WHERE id = %d',
            [$id]
        );
    }

    private function insertOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', [
            'name' => 'Role Matrix ' . $tag,
            'slug' => 'role-matrix-' . $tag,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertClinic(string $key): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $this->organizationId,
            'name' => 'Role Matrix ' . $key . ' ' . $tag,
            'slug' => 'role-matrix-' . strtolower($key) . '-' . $tag,
            'timezone' => 'Asia/Tehran',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    }

    private function insertLocation(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_locations', [
            'clinic_id' => $clinicId,
            'name' => 'Role Matrix ' . $tag,
            'slug' => 'role-matrix-' . $tag,
            'timezone' => 'Asia/Tehran',
            'is_primary' => 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => $clinicId,
            'mrn' => 'ROLE-' . $tag,
            'first_name' => 'Role',
            'last_name' => 'Patient',
            'mobile' => '09' . random_int(100000000, 999999999),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    }

    private function insertClinician(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $userId = $this->makeUser('subscriber');
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => $clinicId,
            'full_name' => 'Role Matrix Clinician',
            'wp_user_id' => $userId,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $role): int
    {
        $tag = bin2hex(random_bytes(5));
        $id = (int) wp_create_user('role_matrix_' . $tag, wp_generate_password(20), 'role_' . $tag . '@example.test');
        self::assertGreaterThan(0, $id);
        $this->fixtureUsers[] = $id;
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $id;
    }

    private function purgeRows(): void
    {
        global $wpdb;
        $clinicA = (int) ($this->clinics['A'] ?? 0);
        $clinicB = (int) ($this->clinics['B'] ?? 0);
        if ($clinicA <= 0 || $clinicB <= 0) {
            return;
        }
        $wpdb->query($wpdb->prepare(
            'DELETE h FROM ' . $wpdb->prefix . 'cpms_visit_status_history h JOIN ' . $wpdb->prefix . 'cpms_visits v ON v.id = h.visit_id WHERE v.clinic_id IN (%d, %d)',
            $clinicA,
            $clinicB
        ));
        foreach (['cpms_audit_logs', 'cpms_notifications', 'cpms_appointments', 'cpms_visits', 'cpms_schedule_slots', 'cpms_clinicians', 'cpms_patients', 'cpms_clinic_memberships', 'cpms_settings', 'cpms_locations'] as $table) {
            $wpdb->query($wpdb->prepare(
                'DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)',
                $clinicA,
                $clinicB
            ));
        }
        $wpdb->delete($wpdb->prefix . 'cpms_clinics', ['id' => $clinicA]);
        $wpdb->delete($wpdb->prefix . 'cpms_clinics', ['id' => $clinicB]);
        $wpdb->delete($wpdb->prefix . 'cpms_organizations', ['id' => $this->organizationId]);
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testAccountantCheckinDenied(): void
    {
        $appointment = $this->appointment('A');
        $response = $this->dispatch('POST', '/clinic/v1/visits/checkin', $this->actors['accountant'], [
            'patient_id' => $this->patients['A'],
            'appointment_id' => $appointment['id'],
        ]);
        $this->assertUniform($response);
        self::assertNull(App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_visits') . ' WHERE appointment_id = %d',
            [$appointment['id']]
        ));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testManagerWalkInDenied(): void
    {
        $response = $this->dispatch('POST', '/clinic/v1/visits/walk-in', $this->actors['manager'], [
            'patient_id' => $this->patients['A'],
            'clinician_id' => $this->clinicians['A'],
        ]);
        $this->assertUniform($response);
        self::assertNull(App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_visits') . ' WHERE patient_id = %d',
            [$this->patients['A']]
        ));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testDoctorVisitStatusDenied(): void
    {
        $visitId = $this->visit('A', 'called');
        $response = $this->dispatch('POST', '/clinic/v1/visits/' . $visitId . '/status', $this->actors['doctor'], [
            'to_status' => 'waiting',
        ]);
        $this->assertUniform($response);
        self::assertSame('called', $this->status('cpms_visits', $visitId));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testAccountantVisitCheckoutDenied(): void
    {
        $visitId = $this->visit('A', 'waiting');
        $response = $this->dispatch('POST', '/clinic/v1/visits/' . $visitId . '/checkout', $this->actors['accountant']);
        $this->assertUniform($response);
        self::assertSame('waiting', $this->status('cpms_visits', $visitId));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testAccountantAppointmentCreateDenied(): void
    {
        $slot = $this->slot('A');
        $response = $this->dispatch('POST', '/clinic/v1/appointments', $this->actors['accountant'], [
            'patient_id' => $this->patients['A'],
            'clinician_id' => $this->clinicians['A'],
            'slot_date' => $slot['date'],
            'slot_time' => $slot['time'],
            'slot_id' => $slot['slot_id'],
        ]);
        $this->assertUniform($response);
        self::assertNull(App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_appointments') . ' WHERE patient_id = %d',
            [$this->patients['A']]
        ));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testManagerAppointmentCreateDenied(): void
    {
        $slot = $this->slot('A');
        $response = $this->dispatch('POST', '/clinic/v1/appointments', $this->actors['manager'], [
            'patient_id' => $this->patients['A'],
            'clinician_id' => $this->clinicians['A'],
            'slot_date' => $slot['date'],
            'slot_time' => $slot['time'],
            'slot_id' => $slot['slot_id'],
        ]);
        $this->assertUniform($response);
        self::assertNull(App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_appointments') . ' WHERE patient_id = %d',
            [$this->patients['A']]
        ));
    }

    /** Fails without: BOTH route permission callback and controller re-check; each independently denies this role. */
    public function testAccountantAppointmentNoShowDenied(): void
    {
        $appointment = $this->appointment('A');
        $response = $this->dispatch('POST', '/clinic/v1/appointments/' . $appointment['id'] . '/no-show', $this->actors['accountant'], [
            'reason' => 'role test',
        ]);
        $this->assertUniform($response);
        self::assertSame('confirmed', $this->status('cpms_appointments', $appointment['id']));
    }

    /** Fails without: BOTH Reception capability gate and secretary-role gate; each independently denies this role. */
    public function testAccountantReceptionNoShowDenied(): void
    {
        $appointment = $this->appointment('A');
        $response = $this->dispatch('POST', '/clinic/v1/staff/portal/reception/appointments/' . $appointment['id'] . '/no-show', $this->actors['accountant'], [
            'reason' => 'role test',
        ], 'A', true);
        $this->assertUniform($response);
        self::assertSame('confirmed', $this->status('cpms_appointments', $appointment['id']));
    }

    /** Fails without: BOTH Reception capability gate and secretary-role gate; each independently denies this role. */
    public function testManagerReceptionNoShowDenied(): void
    {
        $appointment = $this->appointment('A');
        $response = $this->dispatch('POST', '/clinic/v1/staff/portal/reception/appointments/' . $appointment['id'] . '/no-show', $this->actors['manager'], [
            'reason' => 'role test',
        ], 'A', true);
        $this->assertUniform($response);
        self::assertSame('confirmed', $this->status('cpms_appointments', $appointment['id']));
    }

    /** Fails without: doctor reception-role denial at the portal boundary. */
    public function testDoctorReceptionNoShowDenied(): void
    {
        $appointment = $this->appointment('A');
        $response = $this->dispatch('POST', '/clinic/v1/staff/portal/reception/appointments/' . $appointment['id'] . '/no-show', $this->actors['doctor'], [
            'reason' => 'role test',
        ], 'A', true);
        $this->assertUniform($response);
        self::assertSame('confirmed', $this->status('cpms_appointments', $appointment['id']));
    }

    /** Fails without: explicit no-show denial taking precedence over secretary preset. */
    public function testSecretaryNoShowExplicitDeny(): void
    {
        $appointment = $this->appointment('A');
        App::membership_service()->set_capability(
            $this->memberships['secretary'],
            RolesAndCapabilities::APPT_NO_SHOW,
            'deny'
        );
        $response = $this->dispatch('POST', '/clinic/v1/staff/portal/reception/appointments/' . $appointment['id'] . '/no-show', $this->actors['secretary'], [
            'reason' => 'role test',
        ], 'A', true);
        $this->assertUniform($response);
        self::assertSame('confirmed', $this->status('cpms_appointments', $appointment['id']));
    }

    /** Fails without: public booking quote returning its concrete availability field. */
    public function testManagerPublicBookingQuote(): void
    {
        $slot = $this->slot('B');
        App::settingsFactory()->forClinic($this->clinics['B'])->set('public.listing_opt_in', true);
        $response = $this->dispatch('POST', '/clinic/v1/booking/quote', $this->actors['manager'], [
            'clinician_id' => $this->clinicians['B'],
            'slot_date' => $slot['date'],
            'slot_time' => $slot['time'],
            'slot_id' => $slot['slot_id'],
            'location_id' => $this->locations['B'],
        ], 'B');
        self::assertSame(200, $response->get_status());
        self::assertArrayHasKey('available', $response->get_data()['data']);
        self::assertTrue($response->get_data()['data']['available']);
    }

}
