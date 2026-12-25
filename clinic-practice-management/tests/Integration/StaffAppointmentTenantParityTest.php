<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use WP_REST_Request;
use WP_UnitTestCase;

final class StaffAppointmentTenantParityTest extends WP_UnitTestCase
{
    private int $organizationId = 0;
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $doctor = 0;
    private int $clinicianA = 0;
    private int $patientForeign = 0;
    private int $patientActive = 0;
    private int $patientInactive = 0;
    private int $locationA = 0;
    private array $slotA = [];
    private int $missingPatient = 0;
    private int $forbiddenUser = 0;
    private array $fixtureUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        $this->organizationId = $this->insertOrganization();
        $this->clinicA = $this->insertClinic($this->organizationId, 'staff-parity-a');
        $this->clinicB = $this->insertClinic($this->organizationId, 'staff-parity-b');
        $this->locationA = $this->insertLocation($this->clinicA);
        $this->insertLocation($this->clinicB);

        $this->doctor = $this->makeUser('staff_parity_doctor', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctor, $this->clinicA, 'cpms_doctor');
        $this->forbiddenUser = $this->makeUser('staff_parity_forbidden', RolesAndCapabilities::ROLE_ACCOUNTANT);
        cpms_test_seed_membership($this->forbiddenUser, $this->clinicA, RolesAndCapabilities::ROLE_ACCOUNTANT);
        $this->clinicianA = $this->insertClinician($this->clinicA);
        // The booking doctor is this clinician: a doctor books for themselves.
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'cpms_clinicians', ['wp_user_id' => $this->doctor], ['id' => $this->clinicianA]);
        $this->patientForeign = $this->insertPatient($this->clinicB, 'foreign');
        $this->patientActive = $this->insertPatient($this->clinicA, 'active');
        $this->patientInactive = $this->insertPatient($this->clinicA, 'inactive');
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'cpms_patients', ['status' => 'archived'], ['id' => $this->patientInactive]);
        $this->slotA = $this->insertSlot($this->clinicA, $this->locationA, $this->clinicianA);
        $this->missingPatient = $this->nextMissingPatientId();
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicA));
        do_action('rest_api_init');
    }

    protected function tearDown(): void
    {
        App::replaceExplicitScope(null);
        App::resetScope();
        wp_set_current_user(0);
        $this->purgeFixtures();
        parent::tearDown();
    }

    /** Reached guard: patient lookup and clinic boundary. Fails without: foreign active patient returns 422. */
    public function testT1ForeignActivePatientMatchesAbsentPatientResponse(): void
    {
        $foreign = $this->bookingException($this->patientForeign);
        $missing = $this->bookingException($this->missingPatient);
        self::assertInstanceOf(BookingException::class, $foreign);
        self::assertInstanceOf(BookingException::class, $missing);
        self::assertSame(404, $foreign->httpStatus);
        self::assertSame($missing->httpStatus, $foreign->httpStatus);
        self::assertSame($missing->errorCode, $foreign->errorCode);
        self::assertSame($missing->getMessage(), $foreign->getMessage());
        self::assertSame($missing->data, $foreign->data);
        self::assertNull($this->appointmentForPatient($this->patientForeign));
    }

    /** Reached guard: active A patient and valid A slot. Fails without: same-clinic positive control. */
    public function testActiveClinicPatientBooksSuccessfully(): void
    {
        wp_set_current_user($this->doctor);
        $result = App::bookingService()->createByStaff(
            $this->doctor,
            $this->patientActive,
            $this->clinicianA,
            $this->slotA['date'],
            $this->slotA['time'],
            'same-clinic control',
            $this->slotA['id']
        );
        $appointmentId = (int) ($result['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $appointmentId);
        self::assertNotNull(App::db()->fetchRow('SELECT id FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d', [$appointmentId]));
    }

    /** Reached guard: absent/inactive patient branch. Fails without: inactive control is not 404. */
    public function testInactivePatientReturnsNotFound(): void
    {
        $error = $this->bookingException($this->patientInactive);
        self::assertInstanceOf(BookingException::class, $error);
        self::assertSame(404, $error->httpStatus);
        self::assertSame('CLINIC_NOT_FOUND', $error->errorCode);
        self::assertSame('بیمار یافت نشد', $error->getMessage());
        self::assertSame([], $error->data);
    }

    /** Reached guard: scoped appointment-create permission. Fails without: forbidden actor receives 403. */
    public function testForbiddenRoleRemainsPermissionDenied(): void
    {
        wp_set_current_user($this->forbiddenUser);
        $request = new WP_REST_Request('POST', '/clinic/v1/appointments');
        $request->set_param('patient_id', $this->patientActive);
        $request->set_param('clinician_id', $this->clinicianA);
        $request->set_param('slot_date', $this->slotA['date']);
        $request->set_param('slot_time', $this->slotA['time']);
        $request->set_param('slot_id', $this->slotA['id']);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicA);
        $response = rest_do_request($request);
        self::assertSame(403, $response->get_status());
        self::assertSame([
            'code' => 'CLINIC_PERMISSION_DENIED',
            'message' => 'دسترسی ندارید',
            'data' => ['status' => 403],
        ], $response->get_data());
    }

    private function bookingException(int $patient): ?BookingException
    {
        try {
            App::bookingService()->createByStaff(
                $this->doctor,
                $patient,
                $this->clinicianA,
                $this->slotA['date'],
                $this->slotA['time'],
                'tenant parity probe',
                $this->slotA['id']
            );
        } catch (BookingException $error) {
            return $error;
        }
        return null;
    }

    private function insertOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $key = bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', ['name' => 'Staff parity ' . $key, 'slug' => 'staff-parity-' . $key, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertClinic(int $org, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $slug = $tag . '-' . bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', ['organization_id' => $org, 'name' => $tag, 'slug' => $slug, 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id);
        return $id;
    }

    private function insertLocation(int $clinic): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $slug = 'loc-' . bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_locations', ['clinic_id' => $clinic, 'name' => $slug, 'slug' => $slug, 'timezone' => 'Asia/Tehran', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $suffix = bin2hex(random_bytes(4));
        $id = wp_create_user($login . $suffix, 'pass-12345', $login . $suffix . '@test.local');
        self::assertIsInt($id);
        get_userdata($id)->set_role($role);
        $this->fixtureUsers[] = (int) $id;
        return (int) $id;
    }

    private function insertClinician(int $clinic): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $user = $this->makeUser('staff_parity_clinician', 'subscriber');
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $clinic, 'full_name' => 'Staff Parity Clinician', 'wp_user_id' => $user, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertPatient(int $clinic, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $key = bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_patients', ['clinic_id' => $clinic, 'mrn' => 'MR-' . $tag . '-' . $key, 'first_name' => 'Patient', 'last_name' => $tag, 'mobile' => '0912' . (string) random_int(100000000, 999999999), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertSlot(int $clinic, int $location, int $clinician): array
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $date = gmdate('Y-m-d', strtotime('+8 days'));
        $time = '10:00';
        $wpdb->insert($wpdb->prefix . 'cpms_schedule_slots', ['clinic_id' => $clinic, 'clinician_id' => $clinician, 'location_id' => $location, 'slot_date' => $date, 'slot_time' => $time, 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 0, 'held_count' => 0, 'is_open' => 1, 'generated_from' => 'lazy', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return ['id' => $id, 'date' => $date, 'time' => $time];
    }

    private function purgeFixtures(): void
    {
        global $wpdb;
        $a = $this->clinicA;
        $b = $this->clinicB;
        if ($a <= 0 || $b <= 0) {
            return;
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['cpms_appointments', 'cpms_schedule_slots', 'cpms_slot_holds', 'cpms_audit_logs'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        foreach (['cpms_membership_capabilities', 'cpms_membership_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE membership_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d))', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d)', $a, $b));
        foreach (['cpms_clinicians', 'cpms_patients', 'cpms_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id IN (%d, %d)', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = %d', $this->organizationId));
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        foreach ($this->fixtureUsers as $userId) {
            wp_delete_user($userId);
        }
    }

    private function nextMissingPatientId(): int
    {
        return (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) + 10000 FROM ' . App::db()->table('cpms_patients'));
    }

    private function appointmentForPatient(int $patient): ?array
    {
        return App::db()->fetchRow('SELECT id FROM ' . App::db()->table('cpms_appointments') . ' WHERE patient_id = %d LIMIT 1', [$patient]);
    }
}
