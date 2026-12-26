<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_UnitTestCase;

/**
 * P1 — the per-account active-appointment cap is a per-practice policy.
 *
 * Written acceptance for «سقف نوبت فعال هر حساب بیمار»: the saved number limits
 * the patient's own online self-booking only, and a booking that the secretary
 * or doctor creates is not limited by it. Both halves are measured on stored
 * rows: the refused self-booking adds no appointment, and the staff booking
 * does add one although the account is already at the cap.
 */
final class ClinicBookingCapPolicyTest extends WP_UnitTestCase
{
    private int $clinicId = 0;
    private int $locationId = 0;
    private int $clinicianId = 0;
    private int $patientId = 0;
    private int $patientUserId = 0;
    private int $secretaryUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        add_filter('cpms_license_dev_mode', '__return_true');
        Settings::flushCache();

        $this->clinicId = $this->clinicIdBySlug('default');
        App::settings()->set('booking.min_lead_hours', 2);
        App::settings()->set('booking.max_future_days', 60);
        App::settings()->set('booking.hold_ttl_sec', 600);

        global $wpdb;
        $now = App::db()->nowUtcSql();

        $this->locationId = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', $this->clinicId) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertGreaterThan(0, $this->locationId, 'A persisted primary Location is required.');

        $wpdb->insert(
            $wpdb->prefix . 'cpms_clinicians',
            [
                'clinic_id' => $this->clinicId,
                'full_name' => 'Dr Cap Policy',
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%d', '%s', '%s']
        );
        $this->clinicianId = (int) $wpdb->insert_id;

        $wpdb->insert(
            $wpdb->prefix . 'cpms_patients',
            [
                'clinic_id' => $this->clinicId,
                'mrn' => 'MR-CAP-0001',
                'first_name' => 'Test',
                'last_name' => 'Cap',
                'mobile' => '09120000061',
                'national_id' => PatientTwoProofTestHelper::next_valid_national_id(),
                'birth_date' => '1990-01-01',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );
        $this->patientId = (int) $wpdb->insert_id;

        // توضیح: آرگومان چهارمِ wp_create_user در اجرای واقعی نادیده گرفته می‌شد
        // (امضای هسته سه پارامتر است)؛ حذف شد تا PHPStan سطح ۳ پاک بماند و
        // رفتارِ زمانِ اجرا دست‌نخورده بماند — پیش‌شرط‌های تست عضویت را جدا می‌سازند.
        $this->patientUserId = (int) wp_create_user('cap_patient_1', 'pass-12345', 'cap1@test.local');
        $wpdb->insert(
            $wpdb->prefix . 'cpms_patient_user_links',
            [
                'clinic_id' => $this->clinicId,
                'patient_id' => $this->patientId,
                'wp_user_id' => $this->patientUserId,
                'mobile_at_link' => '09120000061',
                'is_primary' => 1,
                'linked_at' => $now,
            ],
            ['%d', '%d', '%d', '%s', '%d', '%s']
        );

        $this->secretaryUserId = (int) self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_SECRETARY]);
        cpms_test_seed_membership($this->secretaryUserId, $this->clinicId, RolesAndCapabilities::ROLE_SECRETARY);

        PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            $this->clinicId,
            $this->patientId,
            ['mobile' => '09120000061', 'seed_session_scope' => true, 'full_identity' => false]
        );
    }

    protected function tearDown(): void
    {
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        remove_filter('cpms_license_dev_mode', '__return_true');
        Settings::flushCache();
        parent::tearDown();
    }

    private function clinicIdBySlug(string $slug): int
    {
        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE slug = %s LIMIT 1', $slug) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertGreaterThan(0, $id, 'The migrated default Clinic must exist.');

        return $id;
    }

    private function insertSlot(string $date, string $time): int
    {
        $now = App::db()->nowUtcSql();
        App::db()->insert(
            'cpms_schedule_slots',
            [
                'clinic_id' => $this->clinicId,
                'location_id' => $this->locationId,
                'clinician_id' => $this->clinicianId,
                'slot_date' => $date,
                'slot_time' => $time,
                'duration_min' => 20,
                'capacity' => 1,
                'booked_count' => 0,
                'held_count' => 0,
                'is_open' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return App::db()->wpdb_last_insert_id();
    }

    private function insertActiveAppointment(string $date, string $time): int
    {
        $now = App::db()->nowUtcSql();
        $slot = $this->insertSlot($date, $time);
        App::db()->insert(
            'cpms_appointments',
            [
                'clinic_id' => $this->clinicId,
                'location_id' => $this->locationId,
                'reference_code' => 'AP-CAP-' . uniqid(),
                'patient_id' => $this->patientId,
                'clinician_id' => $this->clinicianId,
                'slot_id' => $slot,
                'slot_date' => $date,
                'slot_time' => $time,
                'duration_min' => 20,
                'slot_end_time' => $time,
                'status' => 'confirmed',
                'is_walkin_express' => 0,
                'booked_at' => $now,
                'confirmed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return App::db()->wpdb_last_insert_id();
    }

    private function appointmentCount(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_appointments') . ' WHERE clinic_id = %d',
            [$this->clinicId]
        );
    }

    /** @return BookingException|null */
    private function invoke_cap_guard(int $wpUserId): ?BookingException
    {
        $guard = new \ReflectionMethod(BookingService::class, 'enforce_account_pending_appointment_cap');
        $guard->setAccessible(true);
        try {
            $guard->invoke(App::bookingService(), $wpUserId, null, true, $this->clinicId);

            return null;
        } catch (\ReflectionException $e) {
            self::fail('The cap guard must stay callable: ' . $e->getMessage());
        } catch (BookingException $e) {
            return $e;
        }

        return null;
    }

    public function testTheStoredNumberIsWhatThePatientHitsAndTheMessageCarriesIt(): void
    {
        $this->insertActiveAppointment(gmdate('Y-m-d', time() + 3 * 86400), '09:00:00');
        App::settings()->set('booking.max_active_appointments_per_account', 1);
        Settings::flushCache();

        $denied = $this->invoke_cap_guard($this->patientUserId);
        self::assertInstanceOf(BookingException::class, $denied, 'At the stored cap of 1 the second active appointment is refused.');
        self::assertSame('CLINIC_BOOKING_CAP_EXCEEDED', $denied->errorCode);
        self::assertSame(422, $denied->httpStatus);
        self::assertStringContainsString('۱', $denied->getMessage(), 'The refusal states the number the manager saved.');
        self::assertStringNotContainsString('۲', $denied->getMessage());

        // The same account is allowed once the practice raises its own cap.
        App::settings()->set('booking.max_active_appointments_per_account', 3);
        Settings::flushCache();
        self::assertNull($this->invoke_cap_guard($this->patientUserId), 'Raising the practice cap lets the same account book again.');
    }

    public function testTheSurfaceRefusesTheSelfBookingAtTheSavedCapAndAddsNoAppointment(): void
    {
        $this->insertActiveAppointment(gmdate('Y-m-d', time() + 3 * 86400), '09:00:00');
        App::settings()->set('booking.max_active_appointments_per_account', 1);
        Settings::flushCache();

        $date = gmdate('Y-m-d', time() + 4 * 86400);
        $slot = $this->insertSlot($date, '10:00:00');
        $before = $this->appointmentCount();

        wp_set_current_user($this->patientUserId);
        $thrown = null;
        try {
            App::bookingService()->hold($this->patientUserId, $this->clinicianId, $date, '10:00:00', $slot, null, $this->locationId);
        } catch (BookingException $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(BookingException::class, $thrown, 'The patient surface refuses the booking at the stored cap.');
        self::assertSame('CLINIC_BOOKING_CAP_EXCEEDED', $thrown->errorCode);
        self::assertSame($before, $this->appointmentCount(), 'A refused self-booking adds no appointment row.');
    }

    public function testASecretaryBookingIsNotLimitedByTheAccountCap(): void
    {
        $this->insertActiveAppointment(gmdate('Y-m-d', time() + 3 * 86400), '09:00:00');
        App::settings()->set('booking.max_active_appointments_per_account', 1);
        Settings::flushCache();
        self::assertSame(1, $this->appointmentCount());

        $date = gmdate('Y-m-d', time() + 5 * 86400);
        $slot = $this->insertSlot($date, '11:00:00');
        wp_set_current_user($this->secretaryUserId);

        $created = App::bookingService()->createByStaff($this->secretaryUserId, $this->patientId, $this->clinicianId, $date, '11:00', 'ثبت منشی', $slot);

        self::assertSame('confirmed', (string) $created['status'], 'The secretary books the patient although the account is already at its cap.');
        self::assertSame(2, $this->appointmentCount(), 'The staff booking does create the second active appointment.');

        // And the patient is still capped for their own online booking.
        $denied = $this->invoke_cap_guard($this->patientUserId);
        self::assertInstanceOf(BookingException::class, $denied, 'The cap still limits the patient’s own booking.');
        self::assertSame('CLINIC_BOOKING_CAP_EXCEEDED', $denied->errorCode);
    }

    public function testAStoredValueOutsideTheRangeIsClampedToTheSafeEdge(): void
    {
        $this->insertActiveAppointment(gmdate('Y-m-d', time() + 3 * 86400), '09:00:00');
        App::settings()->set('booking.max_active_appointments_per_account', 0);
        Settings::flushCache();

        $denied = $this->invoke_cap_guard($this->patientUserId);
        self::assertInstanceOf(BookingException::class, $denied, 'A stored 0 behaves as the lower bound 1, never as unlimited.');
        self::assertSame('CLINIC_BOOKING_CAP_EXCEEDED', $denied->errorCode);
        self::assertStringContainsString('۱', $denied->getMessage());
    }

    public function testTheShippedDefaultStaysTwoSoExistingPracticesDoNotChange(): void
    {
        self::assertArrayHasKey('booking.max_active_appointments_per_account', Settings::DEFAULTS);
        self::assertSame(2, Settings::DEFAULTS['booking.max_active_appointments_per_account'], 'A practice that never saved a cap keeps the previous behaviour.');
    }
}
