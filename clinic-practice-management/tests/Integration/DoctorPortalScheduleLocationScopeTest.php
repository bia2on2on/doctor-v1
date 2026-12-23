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
 * Weekly-schedule Location boundary of the doctor portal.
 *
 * CONTRACT UNDER TEST
 *  1. A doctor whose membership is bound to a Location subset is offered only
 *     that subset by GET /doctor/portal/schedules.
 *  2. The same doctor may not create a shift at another active Location of the
 *     same Clinic: the answer is exactly the answer of an unusable Location
 *     (404 + CLINIC_NOT_FOUND + «محل یافت نشد») and no row is written, so the
 *     existence of other Locations of the Clinic is not disclosed.
 *  3. A Clinic-wide doctor keeps today's behaviour: the full list of active
 *     Locations, and a shift at either of them.
 *
 * The narrowing reuses DoctorPortalLocationEligibility; nothing here asserts a
 * second copy of that policy.
 */
final class DoctorPortalScheduleLocationScopeTest extends WP_UnitTestCase
{
    private const TZ = 'Asia/Tehran';

    private const LIST_ROUTE = '/clinic/v1/doctor/portal/schedules';

    private const MSG_LOCATION_NOT_FOUND = 'محل یافت نشد';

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

    public function test_bound_doctor_sees_only_his_locations_and_cannot_create_elsewhere(): void
    {
        $fx = $this->stage('bound');

        wp_set_current_user($fx['doctor']);
        $listed = $this->dispatch('GET', self::LIST_ROUTE, [], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);
        self::assertSame(200, $listed->get_status(), 'the bound doctor lists his shifts');

        $locations = $this->payload($listed)['locations'] ?? [];
        self::assertSame(
            [ $fx['locA'] ],
            array_map(static fn( array $row ): int => (int) $row['id'], (array) $locations),
            'only the Location of his own membership subset is offered'
        );

        $created = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 2,
            'location_id'              => $fx['locB'],
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);

        self::assertSame(404, $created->get_status(), 'a Location outside his subset is refused');
        self::assertSame('CLINIC_NOT_FOUND', $this->errCode($created));
        self::assertSame(self::MSG_LOCATION_NOT_FOUND, $this->errMessage($created));
        self::assertSame(0, $this->countSchedules($fx['clinic'], $fx['clinician']), 'nothing is written');

        $own = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 2,
            'location_id'              => $fx['locA'],
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);

        self::assertSame(200, $own->get_status(), 'his own Location still works: ' . $this->errMessage($own));
        $row = $this->scheduleRow((int) ( $this->payload($own)['schedule']['id'] ?? 0 ));
        self::assertSame($fx['locA'], (int) $row['location_id']);
    }

    public function test_refusal_of_a_foreign_location_is_indistinguishable_from_a_missing_one(): void
    {
        $fx = $this->stage('parity');

        wp_set_current_user($fx['doctor']);

        $other = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 3,
            'location_id'              => $fx['locB'],
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);

        $missing = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 3,
            'location_id'              => 999999,
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);

        self::assertSame($missing->get_status(), $other->get_status(), 'same status');
        self::assertSame($this->errCode($missing), $this->errCode($other), 'same code');
        self::assertSame($this->errMessage($missing), $this->errMessage($other), 'same message');
        self::assertSame(0, $this->countSchedules($fx['clinic'], $fx['clinician']));
    }

    public function test_clinic_wide_doctor_keeps_todays_list_and_creation(): void
    {
        $fx = $this->stage('wide');

        wp_set_current_user($fx['wide_doctor']);
        $listed = $this->dispatch('GET', self::LIST_ROUTE, [], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);
        self::assertSame(200, $listed->get_status());

        $locations = array_map(
            static fn( array $row ): int => (int) $row['id'],
            (array) ( $this->payload($listed)['locations'] ?? [] )
        );
        self::assertSame([ $fx['locA'], $fx['locB'] ], $locations, 'a Clinic-wide doctor keeps the full list of active Locations');

        $created = $this->dispatch('POST', self::LIST_ROUTE, [
            'day_of_week'              => 4,
            'location_id'              => $fx['locB'],
            'start_time'               => '09:00',
            'end_time'                 => '12:00',
            'appointment_duration_min' => 20,
        ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);

        self::assertSame(200, $created->get_status(), 'and may still create there: ' . $this->errMessage($created));
        self::assertSame(1, $this->countSchedules($fx['clinic'], $fx['clinicianWide']));
    }

    // ==================================================================
    // Harness
    // ==================================================================

    /**
     * @return array<string, int>
     */
    private function stage( string $tag ): array
    {
        $org    = $this->insertOrg('H1 Org ' . $tag);
        $clinic = $this->insertClinic('H1 Clinic ' . $tag, $org);
        $locA   = $this->insertLocation($clinic, 'H1 A ' . $tag, 1);
        $locB   = $this->insertLocation($clinic, 'H1 B ' . $tag, 0);

        $doctor     = $this->makeUser('h1_' . $tag . '_doc', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician  = $this->insertClinician('Dr H1 ' . $tag, $clinic, $doctor);
        $membership = $this->seedMembership($doctor, $clinic, 'cpms_doctor');

        $wideDoctor    = $this->makeUser('h1_' . $tag . '_wide', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianWide = $this->insertClinician('Dr H1 Wide ' . $tag, $clinic, $wideDoctor);
        $this->seedMembership($wideDoctor, $clinic, 'cpms_doctor');

        $memberships = App::membership_service();
        $memberships->assign_clinician_locations($clinician, [ $locA ], $locA);
        $memberships->set_scope_mode($membership, 'location', [ $locA ]);
        App::resetScope();

        return [
            'org'            => $org,
            'clinic'         => $clinic,
            'locA'           => $locA,
            'locB'           => $locB,
            'doctor'         => $doctor,
            'clinician'      => $clinician,
            'wide_doctor'    => $wideDoctor,
            'clinicianWide'  => $clinicianWide,
        ];
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     */
    private function dispatch( string $method, string $route, array $params = [], array $headers = [] ): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        $request = new WP_REST_Request($method, $route);
        foreach ( $params as $key => $value ) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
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

        return is_array($data) ? (string) ( $data['code'] ?? '' ) : '';
    }

    private function errMessage( WP_REST_Response $res ): string
    {
        $data = $res->get_data();

        return is_array($data) ? (string) ( $data['message'] ?? '' ) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduleRow( int $id ): array
    {
        $row = App::db()->fetchRow(
            'SELECT id, clinic_id, clinician_id, location_id, day_of_week, start_time, end_time'
            . ' FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE id = %d',
            [ $id ]
        );
        self::assertNotNull($row, 'precondition: schedule row ' . $id . ' exists');

        return (array) $row;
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
            'h1-org-' . $unique,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');
        $this->organizations[] = $id;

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
            'h1-clinic-' . $unique,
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
            'h1-loc-' . $unique,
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
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@h1.test');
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
            $wpdb->query('DELETE FROM ' . $p . 'cpms_membership_locations WHERE membership_id IN (SELECT id FROM ' . $p . 'cpms_clinic_memberships WHERE clinic_id IN (' . $clinics . '))'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinic_memberships WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_locations WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinicians WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . (int) $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $p . 'cpms_organizations WHERE id = ' . (int) $org); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        $this->organizations = [];
    }
}
