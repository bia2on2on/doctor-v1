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
 * D8 — a doctor adds, edits and deletes his OWN weekly schedule inside the
 * doctor portal.
 *
 * CONTRACT UNDER TEST
 *  1. GET/POST /doctor/portal/schedules and PUT/DELETE
 *     /doctor/portal/schedules/{id} exist behind the portal boundary (nonce,
 *     logged-in user, explicit Clinic, derived clinician identity).
 *  2. The clinician is the active clinician row of the logged-in user; a
 *     clinician_id or clinic_id in the body is ignored, so a crafted body does
 *     not address somebody else's schedule.
 *  3. A row that belongs to another doctor, or to another Clinic, answers
 *     exactly like a missing row (404 + «برنامه یافت نشد») and stays unchanged.
 *  4. A secretary, a patient and a doctor of another Clinic are refused.
 *  5. An overlapping shift of the same doctor/day/Location is refused with the
 *     existing Persian message of ScheduleService.
 *  6. The stored row carries the derived clinician_id and the trusted Clinic.
 *  7. The doctor portal template carries the section title «برنامهٔ هفتگی من»
 *     and names the four route paths; the rendered shell holds no «سازمان».
 */
final class DoctorPortalWeeklyScheduleTest extends WP_UnitTestCase
{
    private const TZ = 'Asia/Tehran';

    private const REST_NS = 'clinic/v1';

    private const LIST_ROUTE = '/' . self::REST_NS . '/doctor/portal/schedules';

    private const MSG_NOT_FOUND = 'برنامه یافت نشد';

    private const MSG_OVERLAP = 'این شیفت با شیفت فعال دیگری در همین روز و محل همپوشانی دارد';

    private const SHELL = __DIR__ . '/../../templates/doctor-portal-shell.php';

    /** @var list<int> */
    private array $organizations = [];

    protected function tearDown(): void
    {
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user(0);
        $this->purgeRows();
        parent::tearDown();
    }

    public function test_doctor_adds_edits_and_deletes_his_own_schedule(): void
    {
        $fx = $this->stage('own');
        wp_set_current_user($fx['doctor']);

        $created = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 2,
            'location_id'              => $fx['locA'],
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], $this->clinicHeader($fx['clinic']));

        self::assertSame(200, $created->get_status(), 'the doctor adds a shift: ' . $this->errMessage($created));
        $schedule = $this->payload($created)['schedule'] ?? [];
        self::assertGreaterThan(0, (int) ($schedule['id'] ?? 0));
        $id = (int) $schedule['id'];

        $row = $this->scheduleRow($id);
        self::assertSame((int) $fx['clinic'], (int) $row['clinic_id'], 'the stored row carries the trusted Clinic');
        self::assertSame((int) $fx['clinician'], (int) $row['clinician_id'], 'the stored row carries the derived doctor');

        $listed = $this->dispatch('GET', self::LIST_ROUTE, [], $this->clinicHeader($fx['clinic']));
        self::assertSame(200, $listed->get_status());
        $rows = $this->payload($listed)['schedules'] ?? [];
        self::assertCount(1, $rows, 'the doctor sees exactly his own shift');
        self::assertSame(2, (int) $rows[0]['day_of_week']);
        self::assertSame('09:00', (string) $rows[0]['start_time']);

        $updated = $this->dispatch('PUT', self::LIST_ROUTE . '/' . $id, [
            'start_time'               => '10:00',
            'end_time'                 => '13:00',
            'appointment_duration_min' => 30,
        ], $this->clinicHeader($fx['clinic']));

        self::assertSame(200, $updated->get_status(), 'the doctor edits his shift: ' . $this->errMessage($updated));
        $row = $this->scheduleRow($id);
        self::assertSame('10:00:00', (string) $row['start_time']);
        self::assertSame('13:00:00', (string) $row['end_time']);
        self::assertSame(30, (int) $row['appointment_duration_min']);
        self::assertSame((int) $fx['clinician'], (int) $row['clinician_id'], 'editing keeps the row on the derived doctor');

        $deleted = $this->dispatch('DELETE', self::LIST_ROUTE . '/' . $id, [], $this->clinicHeader($fx['clinic']));
        self::assertSame(200, $deleted->get_status(), 'the doctor deletes his shift: ' . $this->errMessage($deleted));
        self::assertNull($this->findScheduleRow($id), 'the row is gone');
    }

    public function test_another_doctors_schedule_answers_as_missing_and_stays_unchanged(): void
    {
        $fx = $this->stage('peer');
        $peer = $this->insertScheduleRow($fx['clinic'], $fx['locA'], $fx['clinician2'], 3, '09:00:00', '11:00:00', 20);
        $before = $this->scheduleRow($peer);

        wp_set_current_user($fx['doctor']);

        $edit = $this->dispatch('PUT', self::LIST_ROUTE . '/' . $peer, [
            'start_time' => '15:00',
            'end_time'   => '16:00',
        ], $this->clinicHeader($fx['clinic']));
        self::assertSame(404, $edit->get_status(), 'a peer row is refused as missing');
        self::assertSame('CLINIC_NOT_FOUND', $this->errCode($edit));
        self::assertSame(self::MSG_NOT_FOUND, $this->errMessage($edit));

        $remove = $this->dispatch('DELETE', self::LIST_ROUTE . '/' . $peer, [], $this->clinicHeader($fx['clinic']));
        self::assertSame(404, $remove->get_status(), 'a peer row is refused as missing');
        self::assertSame(self::MSG_NOT_FOUND, $this->errMessage($remove));

        self::assertSame($before, $this->scheduleRow($peer), 'the peer row is untouched');
    }

    public function test_secretary_patient_and_foreign_doctor_are_refused(): void
    {
        $fx = $this->stage('deny');
        $route = self::LIST_ROUTE;

        foreach ([ 'secretary', 'patient' ] as $subject ) {
            wp_set_current_user($fx[ $subject ]);
            $res = $this->dispatch('POST', $route, [
                'day_of_week' => 1,
                'location_id' => $fx['locA'],
                'start_time'  => '09:00',
                'end_time'    => '10:00',
            ], $this->clinicHeader($fx['clinic']));
            self::assertSame(403, $res->get_status(), $subject . ' must be refused');
            self::assertSame(0, $this->countSchedules($fx['clinic'], $fx['clinician']), $subject . ' stored nothing');
        }

        // A doctor of a second Clinic does not reach these rows through his scope.
        wp_set_current_user($fx['doctorF']);
        $res = $this->dispatch('POST', $route, [
            'day_of_week' => 1,
            'location_id' => $fx['locA'],
            'start_time'  => '09:00',
            'end_time'    => '10:00',
        ], $this->clinicHeader($fx['clinic']));
        self::assertSame(403, $res->get_status(), 'a foreign Clinic is refused');

        $own = $this->dispatch('POST', $route, [
            'day_of_week' => 1,
            'location_id' => $fx['locF'],
            'start_time'  => '09:00',
            'end_time'    => '10:00',
        ], $this->clinicHeader($fx['clinicF']));
        self::assertSame(200, $own->get_status(), 'his own Clinic works: ' . $this->errMessage($own));

        $peer = $this->insertScheduleRow($fx['clinic'], $fx['locA'], $fx['clinician'], 4, '09:00:00', '11:00:00', 20);
        $res = $this->dispatch('DELETE', self::LIST_ROUTE . '/' . $peer, [], $this->clinicHeader($fx['clinicF']));
        self::assertSame(404, $res->get_status(), 'the other Clinic row is invisible in his scope');
        self::assertNotNull($this->findScheduleRow($peer), 'and it stays stored');
    }

    public function test_missing_nonce_and_missing_clinic_scope_are_refused(): void
    {
        $fx = $this->stage('nonce');
        wp_set_current_user($fx['doctor']);

        $noNonce = $this->dispatch('GET', self::LIST_ROUTE, [], $this->clinicHeader($fx['clinic']), false);
        self::assertSame(403, $noNonce->get_status());
        self::assertSame('CLINIC_INVALID_NONCE', $this->errCode($noNonce));

        $noClinic = $this->dispatch('GET', self::LIST_ROUTE, [], []);
        self::assertSame(400, $noClinic->get_status());
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($noClinic));
    }

    public function test_body_clinician_id_is_ignored_and_a_conflicting_clinic_id_is_refused(): void
    {
        $fx = $this->stage('body');
        wp_set_current_user($fx['doctor']);

        // A crafted clinician_id is dropped: the row lands under the derived doctor.
        $res = $this->dispatch('POST', self::LIST_ROUTE, [
            'clinician_id'   => $fx['clinician2'],
            'day_of_week'    => 5,
            'location_id'    => $fx['locA'],
            'start_time'     => '08:00',
            'end_time'       => '09:00',
            'is_active'      => 1,
        ], $this->clinicHeader($fx['clinic']));

        self::assertSame(200, $res->get_status(), 'the write lands under the derived doctor: ' . $this->errMessage($res));
        $id  = (int) ($this->payload($res)['schedule']['id'] ?? 0);
        $row = $this->scheduleRow($id);
        self::assertSame((int) $fx['clinician'], (int) $row['clinician_id'], 'the crafted clinician_id is ignored');
        self::assertSame((int) $fx['clinic'], (int) $row['clinic_id'], 'the crafted clinic_id is ignored');
        self::assertSame(0, $this->countSchedules($fx['clinic'], $fx['clinician2']), 'the other doctor got no row');

        // A clinic_id that contradicts the trusted selector is refused, exactly
        // like the portal's other routes answer a conflicting selector.
        $conflict = $this->dispatch('POST', self::LIST_ROUTE, [
            'clinic_id'   => $fx['clinicF'],
            'day_of_week' => 5,
            'location_id' => $fx['locA'],
            'start_time'  => '08:00',
            'end_time'    => '09:00',
        ], $this->clinicHeader($fx['clinic']));
        self::assertSame(422, $conflict->get_status(), 'a conflicting clinic_id is refused');
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($conflict));
        self::assertSame(1, $this->countSchedules($fx['clinic'], $fx['clinician']), 'the refused write stored nothing');
    }

    public function test_overlapping_shift_is_refused_with_the_persian_message(): void
    {
        $fx = $this->stage('overlap');
        wp_set_current_user($fx['doctor']);

        $first = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week' => 6,
            'location_id' => $fx['locA'],
            'start_time'  => '09:00',
            'end_time'    => '11:00',
        ], $this->clinicHeader($fx['clinic']));
        self::assertSame(200, $first->get_status(), 'precondition: the first shift: ' . $this->errMessage($first));

        $overlap = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week' => 6,
            'location_id' => $fx['locA'],
            'start_time'  => '10:30',
            'end_time'    => '12:00',
        ], $this->clinicHeader($fx['clinic']));

        self::assertSame(400, $overlap->get_status(), 'the overlap is refused');
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($overlap));
        self::assertSame(self::MSG_OVERLAP, $this->errMessage($overlap));
        self::assertSame(1, $this->countSchedules($fx['clinic'], $fx['clinician']), 'the overlapping row was not stored');
    }

    public function test_the_portal_shell_carries_the_section_title_and_the_routes(): void
    {
        self::assertFileExists(self::SHELL);
        $src = (string) file_get_contents(self::SHELL);

        foreach ([
            'data-role="weekly-section"',
            'data-role="weekly-list"',
            'data-role="weekly-add"',
            'data-role="weekly-form"',
            'data-role="weekly-save"',
            'data-action="weekly-edit"',
            'data-action="weekly-delete"',
            'data-action="weekly-delete-yes"',
            'برنامهٔ هفتگی من',
            'افزودن',
            'ویرایش',
            'حذف',
            '/doctor/portal/schedules',
        ] as $token ) {
            self::assertStringContainsString($token, $src, 'doctor-portal-shell.php must carry ' . $token);
        }

        self::assertStringNotContainsString('سازمان', $src, 'the doctor shell holds no old building word');
        self::assertStringNotContainsString('مدیر کلینیک', $src, 'the doctor shell holds no old role label');
    }

    // ==================================================================
    // Harness
    // ==================================================================

    /**
     * @return array<string, int>
     */
    private function stage( string $tag ): array
    {
        $org = $this->insertOrg('D8 Org ' . $tag);
        $this->organizations[] = $org;

        $clinic  = $this->insertClinic('D8 Clinic ' . $tag, $org);
        $clinicF = $this->insertClinic('D8 Foreign ' . $tag, $org);
        $locA    = $this->insertLocation($clinic, 'D8 A ' . $tag, 1);
        $locB    = $this->insertLocation($clinic, 'D8 B ' . $tag, 0);
        $locF    = $this->insertLocation($clinicF, 'D8 F ' . $tag, 1);

        $doctor    = $this->makeUser('d8_' . $tag . '_doc', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician = $this->insertClinician('Dr D8 ' . $tag, $clinic, $doctor);
        $this->seedMembership($doctor, $clinic, 'cpms_doctor');

        $doctor2    = $this->makeUser('d8_' . $tag . '_doc2', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician2 = $this->insertClinician('Dr D8 Two ' . $tag, $clinic, $doctor2);
        $this->seedMembership($doctor2, $clinic, 'cpms_doctor');

        $doctorF    = $this->makeUser('d8_' . $tag . '_docf', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianF = $this->insertClinician('Dr D8 Foreign ' . $tag, $clinicF, $doctorF);
        $this->seedMembership($doctorF, $clinicF, 'cpms_doctor');

        $secretary = $this->makeUser('d8_' . $tag . '_sec', RolesAndCapabilities::ROLE_SECRETARY);
        $this->seedMembership($secretary, $clinic, 'cpms_secretary');

        $patient = $this->makeUser('d8_' . $tag . '_pat', RolesAndCapabilities::ROLE_PATIENT);

        $memberships = App::membership_service();
        $memberships->assign_clinician_locations($clinician, [ $locA, $locB ], $locA);
        $memberships->assign_clinician_locations($clinician2, [ $locA ], $locA);
        $memberships->assign_clinician_locations($clinicianF, [ $locF ], $locF);
        App::resetScope();

        return [
            'org'        => $org,
            'clinic'     => $clinic,
            'clinicF'    => $clinicF,
            'locA'       => $locA,
            'locB'       => $locB,
            'locF'       => $locF,
            'doctor'     => $doctor,
            'clinician'  => $clinician,
            'doctor2'    => $doctor2,
            'clinician2' => $clinician2,
            'doctorF'    => $doctorF,
            'clinicianF' => $clinicianF,
            'secretary'  => $secretary,
            'patient'    => $patient,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function clinicHeader( int $clinic ): array
    {
        return [ 'X-CPMS-Clinic-Id' => (string) $clinic ];
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     */
    private function dispatch( string $method, string $route, array $params = [], array $headers = [], bool $withNonce = true ): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        $request = new WP_REST_Request($method, $route);
        foreach ( $params as $key => $value ) {
            $request->set_param($key, $value);
        }
        if ( $withNonce ) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        foreach ( $headers as $key => $value ) {
            $request->set_header($key, $value);
        }

        return rest_do_request($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload( WP_REST_Response $res ): array
    {
        $data = $res->get_data();

        return is_array($data) && isset($data['data']) && is_array($data['data']) ? $data['data'] : (array) $data;
    }

    private function errCode( WP_REST_Response $res ): string
    {
        $data = $res->get_data();

        return is_array($data) ? (string) ($data['code'] ?? '') : '';
    }

    private function errMessage( WP_REST_Response $res ): string
    {
        $data = $res->get_data();

        return is_array($data) ? (string) ($data['message'] ?? '') : '';
    }

    private function scheduleRow( int $id ): array
    {
        $row = $this->findScheduleRow($id);
        self::assertNotNull($row, 'precondition: schedule row ' . $id . ' exists');

        return (array) $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findScheduleRow( int $id ): ?array
    {
        return App::db()->fetchRow(
            'SELECT id, clinic_id, clinician_id, location_id, day_of_week, start_time, end_time, appointment_duration_min, is_active'
            . ' FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE id = %d',
            [ $id ]
        );
    }

    private function countSchedules( int $clinicId, int $clinicianId ): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE clinic_id = %d AND clinician_id = %d',
            [ $clinicId, $clinicianId ]
        );
    }

    private function seedMembership( int $userId, int $clinicId, string $roleKey ): int
    {
        return (int) cpms_test_seed_membership($userId, $clinicId, $roleKey);
    }

    private function insertOrg( string $name ): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $name . ' ' . $unique,
            'd8-org-' . $unique,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertClinic( string $name, int $orgId ): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $orgId,
            $name . ' ' . $unique,
            'd8-clinic-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinic inserted (' . $wpdb->last_error . ')');
        App::resetScope();

        return $id;
    }

    private function insertLocation( int $clinicId, string $name, int $primary ): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $name . ' ' . $unique,
            'd8-loc-' . $unique,
            self::TZ,
            $primary,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function makeUser( string $login, string $role ): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@d8.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function insertClinician( string $name, int $clinicId, int $wpUserId ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $name,
            $wpUserId,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinician row (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertScheduleRow( int $clinicId, int $locationId, int $clinicianId, int $dayOfWeek, string $start, string $end, int $durationMin ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule (clinic_id, location_id, clinician_id, day_of_week, start_time, end_time, appointment_duration_min, slot_capacity, is_active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %d, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $locationId,
            $clinicianId,
            $dayOfWeek,
            $start,
            $end,
            $durationMin,
            1,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: schedule row (' . $wpdb->last_error . ')');

        return $id;
    }

    private function purgeRows(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;
        foreach ( $this->organizations as $org ) {
            if ( $org <= 0 ) {
                continue;
            }
            $clinics = 'SELECT id FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . (int) $org;
            foreach ( [ 'cpms_schedule_slots', 'cpms_schedule_exceptions', 'cpms_schedule' ] as $table ) {
                $wpdb->query('DELETE FROM ' . $p . $table . ' WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            }
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinical_audit_log WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinic_memberships WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_locations WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . (int) $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_organizations WHERE id = ' . (int) $org); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        $this->organizations = [];
    }
}
