<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * FIX 3 — the exception date floor follows the calendar of the Location.
 *
 * Two extremes of the UTC offset range are used (UTC+14 and UTC-11), so the UTC
 * calendar date of the test run differs from the local one for at least one of
 * them at hour boundaries. Local today is accepted; local yesterday is rejected with
 * the operator message; the REST route observes the same contract.
 */
final class ScheduleExceptionLocalTodayTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';

    private const MESSAGE = 'این تاریخ گذشته است؛ فقط امروز (به وقت این مکان) یا روزهای بعد را می‌توان بلاک کرد.';

    private const ZONE_EAST = 'Pacific/Kiritimati';
    private const ZONE_WEST = 'Pacific/Pago_Pago';

    private int $orgId = 0;
    private int $clinicId = 0;
    private int $locEast = 0;
    private int $locWest = 0;
    private int $clinicianId = 0;
    private int $doctorUserId = 0;
    private int $managerUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        wp_set_current_user(0);

        $this->assertZonesAvailable();

        $this->orgId  = $this->createOrganization();
        $this->clinicId = $this->createClinic();
        $this->locEast  = $this->createLocation(self::ZONE_EAST, 1, 'E');
        $this->locWest  = $this->createLocation(self::ZONE_WEST, 0, 'W');

        $this->doctorUserId = $this->makeUser('fix3_doctor', 'cpms_doctor');
        $this->clinicianId  = $this->insertClinician($this->doctorUserId);
        self::assertGreaterThan(0, cpms_test_seed_membership($this->doctorUserId, $this->clinicId, 'cpms_doctor'));

        $this->managerUserId = $this->makeUser('fix3_manager', 'cpms_manager');
        self::assertGreaterThan(0, cpms_test_seed_membership($this->managerUserId, $this->clinicId, 'cpms_manager'));
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        parent::tearDown();
    }

    // ================= Service path =================

    public function testLocalTodayIsAcceptedEastOfUtc(): void
    {
        $today = $this->localDate(self::ZONE_EAST, 0);

        $row = $this->createThroughService($this->locEast, $today);

        self::assertSame($today, (string) $row['date'], 'the local today of the Location is accepted');
        self::assertSame($this->locEast, (int) ($row['location_id'] ?? 0), 'the exception stays pinned to that Location');
    }

    public function testLocalYesterdayIsRejectedEastOfUtc(): void
    {
        $yesterday = $this->localDate(self::ZONE_EAST, -1);

        $caught = $this->createExpectingRejection($this->locEast, $yesterday);

        self::assertSame('CLINIC_VALIDATION_FAILED', $caught->errorCode);
        self::assertSame(400, $caught->httpStatus);
        self::assertSame(self::MESSAGE, $caught->getMessage(), 'the operator message names the Location-local today');
        self::assertSame('past_date', (string) ($caught->data['errors']['date'] ?? ''), 'the field error stays past_date');
        self::assertSame(0, $this->exceptionCount($this->locEast), 'a rejected date writes no exception row');
    }

    public function testLocalTodayIsAcceptedWestOfUtc(): void
    {
        $today = $this->localDate(self::ZONE_WEST, 0);

        $row = $this->createThroughService($this->locWest, $today);

        self::assertSame($today, (string) $row['date'], 'the local today of the western Location is accepted');
    }

    public function testLocalYesterdayIsRejectedWestOfUtc(): void
    {
        $yesterday = $this->localDate(self::ZONE_WEST, -1);

        $caught = $this->createExpectingRejection($this->locWest, $yesterday);

        self::assertSame(self::MESSAGE, $caught->getMessage());
        self::assertSame(0, $this->exceptionCount($this->locWest), 'a rejected date writes no exception row');
    }

    // ================= REST path =================

    public function testRestRouteUsesTheSameLocationCalendar(): void
    {
        wp_set_current_user($this->managerUserId);
        $today     = $this->localDate(self::ZONE_EAST, 0);
        $yesterday = $this->localDate(self::ZONE_EAST, -1);

        $accepted = $this->dispatch([
            'clinician_id' => $this->clinicianId,
            'location_id'  => $this->locEast,
            'date'         => $today,
            'type'         => 'holiday',
        ]);
        self::assertSame(200, $accepted->get_status(), 'REST accepts the local today');
        self::assertSame($today, (string) ($accepted->get_data()['data']['date'] ?? ''));

        $rejected = $this->dispatch([
            'clinician_id' => $this->clinicianId,
            'location_id'  => $this->locEast,
            'date'         => $yesterday,
            'type'         => 'holiday',
        ]);
        self::assertSame(400, $rejected->get_status(), 'REST rejects the local yesterday');
        self::assertSame(self::MESSAGE, (string) ($rejected->get_data()['message'] ?? ''));
    }

    // ================= Helpers =================

    private function localDate(string $zone, int $offsetDays): string
    {
        $now = new DateTimeImmutable('now', new DateTimeZone($zone));

        return ($offsetDays === 0 ? $now : $now->modify(($offsetDays > 0 ? '+' : '') . $offsetDays . ' days'))->format('Y-m-d');
    }

    /**
     * @return array<string, mixed>
     */
    private function createThroughService(int $locationId, string $date): array
    {
        wp_set_current_user($this->managerUserId);
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));

        try {
            return App::scheduleService()->createException($this->managerUserId, [
                'clinician_id' => $this->clinicianId,
                'location_id'  => $locationId,
                'date'         => $date,
                'type'         => 'holiday',
            ]);
        } finally {
            App::resetScope();
            ScopeContext::clear();
        }
    }

    private function createExpectingRejection(int $locationId, string $date): BookingException
    {
        wp_set_current_user($this->managerUserId);
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));

        try {
            App::scheduleService()->createException($this->managerUserId, [
                'clinician_id' => $this->clinicianId,
                'location_id'  => $locationId,
                'date'         => $date,
                'type'         => 'holiday',
            ]);
        } catch (BookingException $e) {
            return $e;
        } finally {
            App::resetScope();
            ScopeContext::clear();
        }

        self::fail('a date before the local today must be rejected');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(array $body): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', self::NS . '/config/schedule-exceptions');
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);

        return rest_do_request($request);
    }

    private function exceptionCount(int $locationId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule_exceptions') . ' WHERE clinician_id = %d AND location_id = %d',
            [$this->clinicianId, $locationId]
        );
    }

    private function assertZonesAvailable(): void
    {
        $zones = DateTimeZone::listIdentifiers();
        foreach ([self::ZONE_EAST, self::ZONE_WEST] as $zone) {
            if (!in_array($zone, $zones, true)) {
                self::markTestSkipped('timezone data lacks ' . $zone);
            }
        }
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
             VALUES (%s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'FIX3 Org ' . $unique,
            'fix3-org-' . $unique,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function createClinic(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                 (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, "UTC", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->orgId,
            'FIX3 Clinic ' . $unique,
            'fix3-clinic-' . $unique,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id, 'precondition: clinic id is dynamic');

        return $id;
    }

    private function createLocation(string $timezone, int $isPrimary, string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                 (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->clinicId,
            'FIX3 Loc ' . $tag . ' ' . $unique,
            'fix3-loc-' . strtolower($tag) . '-' . $unique,
            $timezone,
            $isPrimary,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertClinician(int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->clinicId,
            'Dr Fix3 ' . $wpUserId,
            $wpUserId,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinician row (' . $wpdb->last_error . ')');

        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@fix3.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }
}
