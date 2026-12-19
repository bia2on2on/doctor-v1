<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Package E — one doctor, one weekly shift per time range.
 *
 * The product rule: a doctor does not hold two overlapping weekly shifts at
 * two different Locations of the SAME Clinic. The two refusals that already
 * exist keep their answers — the same Location (`overlapping_shift`) and
 * another Clinic (`overlapping_shift_other_clinic`). The new refusal is the
 * same Clinic with another Location, key `overlapping_shift_other_location`.
 *
 * This class covers:
 *  E1 create refusal + no row + no other Location name in the answer
 *  E2 update refusal that keeps the stored times
 *  E3 two shifts that touch at the boundary both persist
 *  E4 the same times on another weekday both persist
 *  E5 the is_active rule as the existing guard applies it
 *  E6 another doctor with the same times at the other Location persists
 *  E7 the two old answers are unchanged
 *  E8 the same refusal through the schedule REST route
 *
 * FIXTURE RULES: dynamic Organization / Clinic / Location / clinician ids,
 * durable memberships through the production primitive, and an explicit Clinic
 * scope for the service-level calls.
 */
final class ScheduleLocationOverlapE1Test extends WP_UnitTestCase
{
    /** IANA timezone of the fixture Locations. */
    private const TZ = 'Asia/Tehran';

    /** REST namespace of the schedule routes. */
    private const REST_NS = 'clinic/v1';

    /** The new refusal message. */
    private const OTHER_LOCATION_MESSAGE = 'این پزشک در این بازهٔ زمانی در مکان دیگری برنامه دارد.';

    /** The existing other-Clinic refusal message (unchanged). */
    private const OTHER_CLINIC_MESSAGE = 'این پزشک در این بازهٔ زمانی در مطب دیگری برنامه دارد.';

    /** The existing same-Location refusal message (unchanged). */
    private const SAME_LOCATION_MESSAGE = 'این شیفت با شیفت فعال دیگری در همین روز و محل همپوشانی دارد';

    private int $orgId = 0;

    private int $clinicA = 0;

    private int $clinicB = 0;

    private int $locA1 = 0;

    private int $locA2 = 0;

    private int $locB1 = 0;

    private int $professionalUserId = 0;

    private int $clinicianId = 0;

    private int $otherUserId = 0;

    private int $otherClinicianId = 0;

    private int $managerAId = 0;

    private int $managerBId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        wp_set_current_user(0);

        $this->orgId = $this->createOrganization();
        $this->clinicA = $this->createClinic('A');
        $this->clinicB = $this->createClinic('B');
        $this->locA1 = $this->createLocation($this->clinicA, 1, 'A1');
        $this->locA2 = $this->createLocation($this->clinicA, 0, 'A2');
        $this->locB1 = $this->createLocation($this->clinicB, 1, 'B1');

        $this->professionalUserId = $this->makeUser('e1_prof', RolesAndCapabilities::ROLE_DOCTOR);
        $this->clinicianId = $this->insertClinician($this->clinicA, $this->professionalUserId, 'Dr E1 Professional');
        $this->seedMembership($this->professionalUserId, $this->clinicA, RolesAndCapabilities::ROLE_DOCTOR);
        $this->seedMembership($this->professionalUserId, $this->clinicB, RolesAndCapabilities::ROLE_DOCTOR);

        $this->otherUserId = $this->makeUser('e1_other', RolesAndCapabilities::ROLE_DOCTOR);
        $this->otherClinicianId = $this->insertClinician($this->clinicA, $this->otherUserId, 'Dr E1 Other');
        $this->seedMembership($this->otherUserId, $this->clinicA, RolesAndCapabilities::ROLE_DOCTOR);

        $this->managerAId = $this->makeUser('e1_mgr_a', RolesAndCapabilities::ROLE_MANAGER);
        $this->seedMembership($this->managerAId, $this->clinicA, RolesAndCapabilities::ROLE_MANAGER);
        $this->managerBId = $this->makeUser('e1_mgr_b', RolesAndCapabilities::ROLE_MANAGER);
        $this->seedMembership($this->managerBId, $this->clinicB, RolesAndCapabilities::ROLE_MANAGER);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        $this->purgeRows();
        parent::tearDown();
    }

    // ==================================================================
    // E1 — create at the other Location of the same Clinic is refused.
    // ==================================================================

    public function testE1CreateAtTheOtherLocationOfTheSameClinicIsRefused(): void
    {
        $first = $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        self::assertGreaterThan(0, (int) $first['id'], 'E1 precondition: the shift at Location A1 is stored');

        $otherLocationName = (string) ( $this->locationRow($this->locA2)['name'] ?? '' );
        self::assertNotSame('', $otherLocationName, 'E1 precondition: Location A2 carries a name');

        $error = $this->expect_refusal(
            fn (): array => $this->create_shift($this->clinicA, $this->locA2, 1, '11:00', '15:00'),
            'E1: an overlapping shift at the other Location of the same Clinic'
        );

        self::assertSame('overlapping_shift_other_location', $error['key'], 'E1: the refusal key is the new one');
        self::assertSame(self::OTHER_LOCATION_MESSAGE, $error['message'], 'E1: the refusal message is the new one');
        self::assertSame('CLINIC_VALIDATION_FAILED', $error['code'], 'E1: the refusal keeps the established code');
        self::assertSame(400, $error['status'], 'E1: the refusal keeps the established HTTP status');
        self::assertSame(0, $this->countRowsAt($this->clinicianId, $this->clinicA, $this->locA2), 'E1: no row was added at Location A2');
        self::assertStringNotContainsString($otherLocationName, (string) wp_json_encode($error['data']), 'E1: the payload does not name the other Location');
        self::assertStringNotContainsString($otherLocationName, $error['message'], 'E1: the message does not name the other Location');
    }

    // ==================================================================
    // E2 — an update that would overlap is refused and changes nothing.
    // ==================================================================

    public function testE2UpdateIntoAnOverlapIsRefusedAndKeepsTheStoredTimes(): void
    {
        $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $second = $this->create_shift($this->clinicA, $this->locA2, 1, '14:00', '18:00');
        $secondId = (int) $second['id'];
        self::assertGreaterThan(0, $secondId, 'E2 precondition: the non-overlapping shift at Location A2 is stored');

        $error = $this->expect_refusal(
            fn (): array => $this->update_shift($secondId, [ 'start_time' => '12:00', 'end_time' => '18:00' ]),
            'E2: an update into the window of the shift at the other Location'
        );
        self::assertSame('overlapping_shift_other_location', $error['key'], 'E2: the refusal key is the new one');

        $row = $this->scheduleRow($secondId);
        self::assertNotNull($row, 'E2: the row still exists');
        self::assertSame('14:00:00', (string) $row['start_time'], 'E2: the stored start time is unchanged');
        self::assertSame('18:00:00', (string) $row['end_time'], 'E2: the stored end time is unchanged');
    }

    // ==================================================================
    // E3 — shifts that touch at the boundary are not an overlap.
    // ==================================================================

    public function testE3AdjacentShiftsAtTwoLocationsBothPersist(): void
    {
        $first = $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $second = $this->create_shift($this->clinicA, $this->locA2, 1, '13:00', '17:00');

        self::assertGreaterThan(0, (int) $first['id'], 'E3: the first shift is stored');
        self::assertGreaterThan(0, (int) $second['id'], 'E3: the adjacent shift at the other Location is stored');
        self::assertSame(1, $this->countRowsAt($this->clinicianId, $this->clinicA, $this->locA1), 'E3: Location A1 holds one row');
        self::assertSame(1, $this->countRowsAt($this->clinicianId, $this->clinicA, $this->locA2), 'E3: Location A2 holds one row');
        self::assertSame(2, $this->countRowsInClinic($this->clinicianId, $this->clinicA), 'E3: the Clinic holds two rows');
    }

    // ==================================================================
    // E4 — the same times on another weekday both persist.
    // ==================================================================

    public function testE4TheSameTimesOnAnotherWeekdayBothPersist(): void
    {
        $first = $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $second = $this->create_shift($this->clinicA, $this->locA2, 2, '09:00', '13:00');

        self::assertGreaterThan(0, (int) $first['id'], 'E4: the weekday 1 shift is stored');
        self::assertGreaterThan(0, (int) $second['id'], 'E4: the weekday 2 shift at the other Location is stored');
        self::assertSame(2, $this->countRowsInClinic($this->clinicianId, $this->clinicA), 'E4: the Clinic holds two rows');
    }

    // ==================================================================
    // E5 — the is_active rule the existing guard applies.
    // ==================================================================

    public function testE5TheIsActiveRuleIsTheExistingOne(): void
    {
        // (a) A new INACTIVE shift at the other Location is stored.
        $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $inactiveAtOther = $this->create_shift($this->clinicA, $this->locA2, 1, '11:00', '15:00', 0);
        self::assertGreaterThan(0, (int) $inactiveAtOther['id'], 'E5a: an inactive new shift at the other Location is stored');
        self::assertSame(0, (int) ( $this->scheduleRow((int) $inactiveAtOther['id'])['is_active'] ?? -1 ), 'E5a: the stored row is inactive');

        // (b) An INACTIVE existing shift at the other Location does not block
        //     an active shift at this Location.
        $inactiveAtOtherOnly = $this->create_shift($this->clinicA, $this->locA2, 3, '10:00', '12:00', 0);
        self::assertGreaterThan(0, (int) $inactiveAtOtherOnly['id'], 'E5b: an inactive shift at the other Location is stored');

        $activeAtOwn = $this->create_shift($this->clinicA, $this->locA1, 3, '10:00', '12:00');
        self::assertGreaterThan(0, (int) $activeAtOwn['id'], 'E5b: the active shift here is stored because the row at the other Location is inactive');

        // (c) The same pair, with that row ACTIVE, is refused: is_active is the
        //     only difference between (b) and (c).
        $this->create_shift($this->clinicA, $this->locA2, 4, '10:00', '12:00', 1);
        $refusal = $this->expect_refusal(
            fn (): array => $this->create_shift($this->clinicA, $this->locA1, 4, '10:00', '12:00'),
            'E5c: an active shift here while the overlapping row at the other Location is active'
        );
        self::assertSame('overlapping_shift_other_location', $refusal['key'], 'E5c: the active row at the other Location refuses the shift here');
    }

    // ==================================================================
    // E6 — another doctor with the same times at the other Location.
    // ==================================================================

    public function testE6AnotherDoctorWithTheSameTimesAtTheOtherLocationPersists(): void
    {
        $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $other = $this->create_shift($this->clinicA, $this->locA2, 1, '09:00', '13:00', 1, $this->otherClinicianId);

        self::assertGreaterThan(0, (int) $other['id'], 'E6: the other doctor holds the same times at Location A2');
        self::assertSame(1, $this->countRowsAt($this->otherClinicianId, $this->clinicA, $this->locA2), 'E6: the other doctor has exactly one row at Location A2');
        self::assertSame(1, $this->countRowsAt($this->clinicianId, $this->clinicA, $this->locA1), 'E6: the first doctor keeps the single row at Location A1');
    }

    // ==================================================================
    // E7 — the two established answers are unchanged.
    // ==================================================================

    public function testE7TheEstablishedAnswersAreUnchanged(): void
    {
        // Same Location.
        $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');
        $sameLocation = $this->expect_refusal(
            fn (): array => $this->create_shift($this->clinicA, $this->locA1, 1, '10:00', '12:00'),
            'E7: an overlapping shift at the same Location'
        );
        self::assertSame('overlapping_shift', $sameLocation['key'], 'E7: the same-Location key is unchanged');
        self::assertSame(self::SAME_LOCATION_MESSAGE, $sameLocation['message'], 'E7: the same-Location message is unchanged');

        // Another Clinic.
        $this->create_shift($this->clinicB, $this->locB1, 3, '09:00', '13:00');
        $otherClinic = $this->expect_refusal(
            fn (): array => $this->create_shift($this->clinicA, $this->locA2, 3, '11:00', '15:00'),
            'E7: an overlapping shift at another Clinic'
        );
        self::assertSame('overlapping_shift_other_clinic', $otherClinic['key'], 'E7: the other-Clinic key is unchanged');
        self::assertSame(self::OTHER_CLINIC_MESSAGE, $otherClinic['message'], 'E7: the other-Clinic message is unchanged');
    }

    // ==================================================================
    // E8 — the same refusal through the schedule REST route.
    // ==================================================================

    public function testE8TheSameRefusalThroughTheScheduleRestRoute(): void
    {
        $this->create_shift($this->clinicA, $this->locA1, 1, '09:00', '13:00');

        $response = $this->dispatch(
            'POST',
            '/' . self::REST_NS . '/config/schedules',
            [
                'clinician_id' => $this->clinicianId,
                'day_of_week'  => 1,
                'start_time'   => '11:00',
                'end_time'     => '15:00',
                'location_id'  => $this->locA2,
            ],
            $this->clinicA,
            $this->managerAId
        );

        self::assertSame(400, $response->get_status(), 'E8: the REST refusal keeps the status of the other-Clinic refusal, got ' . $response->get_status() . '/' . $this->errorCode($response));
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errorCode($response), 'E8: the REST refusal keeps the established code');

        $envelope = $this->errorEnvelope($response);
        self::assertSame('overlapping_shift_other_location', (string) ( $envelope['data']['errors']['start_time,end_time'] ?? '' ), 'E8: the REST refusal carries the new key');
        self::assertSame(self::OTHER_LOCATION_MESSAGE, (string) ( $envelope['message'] ?? '' ), 'E8: the REST refusal carries the new message in the body');
        self::assertSame(0, $this->countRowsAt($this->clinicianId, $this->clinicA, $this->locA2), 'E8: no row was added at Location A2');
    }

    // ==================================================================
    // Service calls and assertions
    // ==================================================================

    /**
     * @return array<string, mixed>
     */
    private function create_shift(
        int $clinicId,
        int $locationId,
        int $dayOfWeek,
        string $start,
        string $end,
        int $isActive = 1,
        ?int $clinicianId = null
    ): array {
        $clinicianId = $clinicianId ?? $this->clinicianId;
        $actorId     = $clinicId === $this->clinicB ? $this->managerBId : $this->managerAId;

        return $this->with_scope(
            $clinicId,
            fn (): array => App::scheduleService()->create($actorId, [
                'clinician_id' => $clinicianId,
                'location_id'  => $locationId,
                'day_of_week'  => $dayOfWeek,
                'start_time'   => $start,
                'end_time'     => $end,
                'is_active'    => $isActive,
            ])
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function update_shift(int $id, array $fields): array
    {
        return $this->with_scope(
            $this->clinicA,
            fn (): array => App::scheduleService()->update($this->managerAId, $id, $fields)
        );
    }

    /**
     * @return array{key: string, message: string, code: string, status: int, data: array<string, mixed>}
     */
    private function expect_refusal(callable $callback, string $label): array
    {
        try {
            $callback();
        } catch (BookingException $e) {
            return [
                'key'     => (string) ( $e->data['errors']['start_time,end_time'] ?? '' ),
                'message' => (string) $e->getMessage(),
                'code'    => (string) $e->errorCode,
                'status'  => (int) $e->httpStatus,
                'data'    => (array) $e->data,
            ];
        }

        self::fail($label . ' must be refused with a BookingException, and no exception was thrown');
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function with_scope(int $clinicId, callable $fn)
    {
        $previous = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic($clinicId));
        try {
            return $fn();
        } finally {
            App::replaceExplicitScope($previous);
        }
    }

    // ==================================================================
    // Fixtures — durable rows
    // ==================================================================

    private function seedMembership(int $userId, int $clinicId, string $roleKey): int
    {
        return (int) cpms_test_seed_membership($userId, $clinicId, $roleKey);
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            'E1 Org ' . $unique,
            'e1-org-' . $unique,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function createClinic(string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $this->orgId,
            'E1 Clinic ' . $tag . ' ' . $unique,
            'e1-clinic-' . strtolower($tag) . '-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinic inserted (' . $wpdb->last_error . ')');
        App::resetScope();

        return $id;
    }

    private function createLocation(int $clinicId, int $primary, string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            'E1 Loc ' . $tag . ' ' . $unique,
            'e1-loc-' . strtolower($tag) . '-' . $unique,
            self::TZ,
            $primary,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@e1.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function insertClinician(int $clinicId, int $wpUserId, string $name): int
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

    /**
     * @return array<string, mixed>|null
     */
    private function scheduleRow(int $id): ?array
    {
        $row = App::db()->fetchRow(
            'SELECT id, clinic_id, location_id, clinician_id, day_of_week, start_time, end_time, is_active FROM ' . App::db()->table('cpms_schedule') . ' WHERE id = %d',
            [ $id ]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationRow(int $id): ?array
    {
        $row = App::db()->fetchRow(
            'SELECT id, clinic_id, name, timezone FROM ' . App::db()->table('cpms_locations') . ' WHERE id = %d',
            [ $id ]
        );

        return is_array($row) ? $row : null;
    }

    private function countRowsAt(int $clinicianId, int $clinicId, int $locationId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule') . ' WHERE clinician_id = %d AND clinic_id = %d AND location_id = %d',
            [ $clinicianId, $clinicId, $locationId ]
        );
    }

    private function countRowsInClinic(int $clinicianId, int $clinicId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule') . ' WHERE clinician_id = %d AND clinic_id = %d',
            [ $clinicianId, $clinicId ]
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function dispatch(string $method, string $route, array $params, int $clinicId, int $userId): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $clinicId);

        return rest_do_request($request);
    }

    private function errorCode(WP_REST_Response $response): string
    {
        $body = $response->get_data();
        if ($body instanceof \WP_Error) {
            return (string) $body->get_error_code();
        }

        return (string) ( is_array($body) ? ( $body['code'] ?? '' ) : '' );
    }

    /**
     * @return array<string, mixed>
     */
    private function errorEnvelope(WP_REST_Response $response): array
    {
        $body = $response->get_data();
        if ($body instanceof \WP_Error) {
            $data = $body->get_error_data();

            return [
                'code'    => (string) $body->get_error_code(),
                'message' => (string) $body->get_error_message(),
                'data'    => is_array($data) ? $data : [],
            ];
        }

        return is_array($body) ? $body : [];
    }

    /**
     * Delete the rows of THIS test's Organization through the real schema.
     */
    private function purgeRows(): void
    {
        global $wpdb;
        $org = (int) $this->orgId;
        if ($org <= 0) {
            return;
        }
        $clinics = 'SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org;
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_settings WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule_slots WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule_exceptions WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinician_locations t JOIN ' . $wpdb->prefix . 'cpms_locations l ON l.id = t.location_id JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = l.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE mc FROM ' . $wpdb->prefix . 'cpms_membership_capabilities mc JOIN ' . $wpdb->prefix . 'cpms_clinic_memberships m ON m.id = mc.membership_id JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE m FROM ' . $wpdb->prefix . 'cpms_clinic_memberships m JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinicians WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
    }
}
