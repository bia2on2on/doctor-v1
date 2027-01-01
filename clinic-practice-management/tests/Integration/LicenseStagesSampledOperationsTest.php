<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Application\Finance\FinanceException;
use ClinicCore\Application\Patients\PatientService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Licensing\LicenseStagePolicy;
use ClinicCore\Domain\Licensing\SignedLicenseGate;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Infrastructure\Repository\AppointmentRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\ReturningPatientRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use ClinicCore\Infrastructure\Security\Idempotency;
use ClinicCore\Tests\Support\SignedExpirationFixture;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * LICENSE-STAGES-1 — the owner three-stage expiry rule at four service entry
 * points and one read-only REST cell.
 *
 * The decisions here come from the production gate (`SignedLicenseGate`) over a
 * real signed document installed through `SignedExpirationFixture`; T1 is the
 * production `LicenseStagePolicy::t1()` value. Cells that need a boundary
 * instant build the service with an injected gate clock; cells that need the
 * wall clock (finance, reads) install a term whose T0 sits far enough in the
 * past that `time()` is already in Stage 3, and backdate the Visit row so the
 * already-opened-visit predicate is the only variable.
 *
 * Denial cells assert the code the service throws, the fixture that must exist
 * before the attempt, and the row counts after it; the same actor and the same
 * fixtures are used for the earlier-stage positive control.
 */
final class LicenseStagesSampledOperationsTest extends WP_UnitTestCase
{
    use SignedExpirationFixture;

    private const NS = '/clinic/v1';

    private int $clinicId = 0;
    private int $clinicianId = 0;
    private int $patientId = 0;
    private int $secretaryUserId = 0;
    private int $doctorUserId = 0;

    private ?ClinicScope $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();

        $this->clinicId = $this->migratedDefaultClinicId();
        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));

        App::settings()->set('booking.min_lead_hours', 2);
        App::settings()->set('booking.max_future_days', 60);
        App::settings()->set('queue.auto_enqueue', true);

        global $wpdb;
        $now = App::db()->nowUtcSql();

        $this->secretaryUserId = $this->makeUser('ls_secretary', RolesAndCapabilities::ROLE_SECRETARY);
        $membership_id = cpms_test_seed_membership($this->secretaryUserId, $this->clinicId, RolesAndCapabilities::ROLE_SECRETARY);
        $this->assertGreaterThan(0, $membership_id, 'fixture: the secretary holds a durable membership');
        // The 2026-10-15 financial-authorization policy denies refund to the
        // secretary preset; the refund cell needs the role permission so that a
        // refusal can only come from the license gate.
        (new MembershipRepository(App::db()))->set_capability($membership_id, RolesAndCapabilities::PAYMENT_REFUND, 'grant');

        $this->doctorUserId = $this->makeUser('ls_doctor', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctorUserId, $this->clinicId, RolesAndCapabilities::ROLE_DOCTOR);

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                'Dr License Stages',
                $this->doctorUserId,
                $now,
                $now
            )
        );
        $this->clinicianId = (int) $wpdb->insert_id;

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                'MR-LS-0001',
                'Stages',
                'Patient',
                '09128880001',
                $now,
                $now
            )
        );
        $this->patientId = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        VisitService::setTestNowUtc(null);
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        remove_all_filters('cpms_license_public_key');
        App::resetScope();
        parent::tearDown();
    }

    // ================= L2 — new staff booking: T0−1s and T0 =================

    public function testStaffBookingIsCreatedOneSecondBeforeT0AndDeniedAtT0(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $this->installSignedExpiration($t0);

        $controlSlot = $this->makeSlot(2, '09:40');
        $created = $this->bookingAt($t0 - 1)->createByStaff(
            $this->secretaryUserId,
            $this->patientId,
            $this->clinicianId,
            $controlSlot['date'],
            $controlSlot['time'],
            null
        );
        $this->assertGreaterThan(0, (int) $created['appointment_id'], 'Stage 1: the staff booking is created');
        $this->assertSame(1, $this->countRows('cpms_appointments', 'id = %d', [(int) $created['appointment_id']]), 'Stage 1: the appointment row exists');

        $deniedSlot = $this->makeSlot(3, '09:40');
        $this->assertSame(1, $this->countRows('cpms_schedule_slots', 'id = %d', [$deniedSlot['id']]), 'fixture: the Stage-2 slot exists before the attempt');
        $rows_before = $this->countRows('cpms_appointments');

        $denied = null;
        try {
            $this->bookingAt($t0)->createByStaff(
                $this->secretaryUserId,
                $this->patientId,
                $this->clinicianId,
                $deniedSlot['date'],
                $deniedSlot['time'],
                null
            );
        } catch (BookingException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'a staff booking at T0 is denied');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame($rows_before, $this->countRows('cpms_appointments'), 'the denied booking wrote no appointment row');
    }

    // ================= L2 — walk-in: T0−1s and T0 =================

    public function testWalkInIsOpenedOneSecondBeforeT0AndDeniedAtT0(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $this->installSignedExpiration($t0);

        $control = $this->visitsAt($t0 - 1)->walkIn($this->secretaryUserId, $this->patientId, $this->clinicianId);
        $this->assertSame('waiting', (string) $control['status'], 'Stage 1: the walk-in Visit is open');
        // Close the control Visit so the duplicate-active-Visit guard is not a
        // possible cause of the Stage-2 refusal.
        App::db()->update('cpms_visits', ['active' => 0, 'status' => 'checked_out'], ['id' => (int) $control['id']]);
        $this->assertSame(0, $this->countRows('cpms_visits', 'patient_id = %d AND active = 1', [$this->patientId]), 'fixture: no active Visit is left behind');
        $rows_before = $this->countRows('cpms_visits');

        $denied = null;
        try {
            $this->visitsAt($t0)->walkIn($this->secretaryUserId, $this->patientId, $this->clinicianId);
        } catch (VisitException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'a walk-in at T0 is denied');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame($rows_before, $this->countRows('cpms_visits'), 'the denied walk-in wrote no Visit row');
    }

    // ================= L2 — first admission: T1−1s and T1 =================

    public function testPreT0AppointmentAdmitsBeforeT1AndIsDeniedAtT1(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $t1 = LicenseStagePolicy::t1($t0);
        $this->installSignedExpiration($t0);

        // The booked date is the Location-local calendar date of the T1 instant
        // (Asia/Tehran, +03:30 in February), and the slot start keeps the arrival
        // inside the check-in grace so the license decision is the first refusal.
        $slotDate = (new \DateTimeImmutable('@' . $t1))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d');
        // Arrivals are T1−1s and T1 (16:04:55 and 16:04:56 Asia/Tehran on
        // $slotDate); a 20:30 start keeps each arrival on the booked local day
        // and before the no-show grace, so only the license stage decides.
        $appointmentId = $this->makeAppointment($t0 - 10 * 86400, $slotDate, '20:30');
        $this->assertSame(1, $this->countRows('cpms_appointments', 'id = %d', [$appointmentId]), 'fixture: the pre-T0 appointment exists');

        VisitService::setTestNowUtc((new \DateTimeImmutable('@' . ($t1 - 1)))->setTimezone(new \DateTimeZone('UTC')));
        $control = $this->visitsAt($t1 - 1)->checkIn($this->secretaryUserId, $this->patientId, $appointmentId);
        $this->assertSame('waiting', (string) $control['status'], 'Stage 2: the pre-T0 appointment is admitted');
        $this->assertSame($appointmentId, (int) $control['appointment_id'], 'Stage 2: the Visit points at the booked appointment');

        // Release the admission so the duplicate-active-Visit guard is not a
        // possible cause of the Stage-3 refusal.
        App::db()->update('cpms_visits', ['active' => 0, 'status' => 'cancelled'], ['id' => (int) $control['id']]);
        $rows_before = $this->countRows('cpms_visits');

        VisitService::setTestNowUtc((new \DateTimeImmutable('@' . $t1))->setTimezone(new \DateTimeZone('UTC')));
        $denied = null;
        try {
            $this->visitsAt($t1)->checkIn($this->secretaryUserId, $this->patientId, $appointmentId);
        } catch (VisitException $e) {
            $denied = $e;
        } finally {
            VisitService::setTestNowUtc(null);
        }

        $this->assertNotNull($denied, 'first admission at T1 is denied');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame($rows_before, $this->countRows('cpms_visits'), 'the denied admission wrote no Visit row');
        $this->assertSame('confirmed', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$appointmentId]
        ), 'the denied admission left the appointment status untouched');
    }

    // ================= L2/L3 — existing-appointment maintenance: T1−1s and T1 =================

    public function testExistingAppointmentIsCancelledBeforeT1AndDeniedAtT1(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $t1 = LicenseStagePolicy::t1($t0);
        $this->installSignedExpiration($t0);

        $beforeT1 = $this->makeAppointment($t0 - 10 * 86400, gmdate('Y-m-d', $t1 + 5 * 86400), '10:20');
        $this->assertSame(1, $this->countRows('cpms_appointments', 'id = %d', [$beforeT1]), 'fixture: the pre-T0 appointment exists');

        $control = $this->bookingAt($t1 - 1)->cancelByStaff($this->secretaryUserId, $beforeT1, 'بیمار انصراف داد');
        $this->assertSame('cancelled_by_staff', (string) $control['status'], 'Stage 2: the existing appointment is cancelled');
        $this->assertSame('cancelled_by_staff', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$beforeT1]
        ), 'Stage 2: the cancellation is persisted');

        $atT1 = $this->makeAppointment($t0 - 10 * 86400, gmdate('Y-m-d', $t1 + 6 * 86400), '11:20');
        $this->assertSame(1, $this->countRows('cpms_appointments', 'id = %d', [$atT1]), 'fixture: the Stage-3 appointment exists');

        $denied = null;
        try {
            $this->bookingAt($t1)->cancelByStaff($this->secretaryUserId, $atT1, 'درخواست لغو');
        } catch (BookingException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'cancelling an existing appointment at T1 is denied');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame('confirmed', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$atT1]
        ), 'the denied cancellation left the appointment confirmed');
    }

    // ================= L2/L3 — existing patient profile write: T1−1s and T1 =================

    public function testPatientProfileUpdateSucceedsBeforeT1AndIsDeniedAtT1(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $t1 = LicenseStagePolicy::t1($t0);
        $this->installSignedExpiration($t0);
        $this->assertSame(1, $this->countRows('cpms_patients', 'id = %d', [$this->patientId]), 'fixture: the patient record exists');

        $control = $this->patientsAt($t1 - 1)->update($this->patientId, ['last_name' => 'FollowedUp'], $this->secretaryUserId);
        $this->assertSame('FollowedUp', (string) $control['last_name'], 'Stage 2: the existing profile is editable');

        $denied = null;
        try {
            $this->patientsAt($t1)->update($this->patientId, ['last_name' => 'ReadOnly'], $this->secretaryUserId);
        } catch (BookingException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'a profile write at T1 is denied');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame('FollowedUp', (string) App::db()->fetchValue(
            'SELECT last_name FROM ' . App::db()->table('cpms_patients') . ' WHERE id = %d',
            [$this->patientId]
        ), 'the denied write left the stored profile unchanged');
    }

    // ================= L4 — Stage 3 finish lanes for one opened Visit =================

    public function testOpenedVisitInvoiceAndPaymentAreAcceptedAtStage3WhileRefundIsDenied(): void
    {
        // T0 is 90 days back so the wall clock is already past T1; the Visit is
        // opened two days before T0, i.e. before T1.
        $t0 = time() - 90 * 86400;
        $t1 = LicenseStagePolicy::t1($t0);
        $this->assertGreaterThan(0, $t1, 'fixture: T1 resolves for the installed term');
        $this->assertTrue(time() >= $t1, 'fixture: the wall clock is past T1 for this term');
        $this->installSignedExpiration($t0);

        $visitId = $this->makeOpenVisitRow($t0 - 2 * 86400, 'consultation_completed');
        $this->assertSame(1, $this->countRows('cpms_visits', 'id = %d AND active = 1', [$visitId]), 'fixture: the Visit is open');

        $invoice = App::financeService()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visitId,
            'items' => [['description' => 'Opened visit care', 'unit_price' => 50000, 'quantity' => 1]],
        ]);
        $this->assertGreaterThan(0, (int) $invoice['id'], 'Stage 3: the opened Visit can be invoiced');
        $this->assertSame($visitId, (int) App::db()->fetchValue(
            'SELECT visit_id FROM ' . App::db()->table('cpms_invoices') . ' WHERE id = %d',
            [(int) $invoice['id']]
        ), 'Stage 3: the invoice belongs to the opened Visit');

        $payment = App::financeService()->recordPayment(
            $this->secretaryUserId,
            (int) $invoice['id'],
            ['amount' => 50000, 'method' => 'cash'],
            $this->uuid()
        );
        $paymentId = (int) $payment['payment_id'];
        $this->assertGreaterThan(0, $paymentId, 'Stage 3: the opened Visit payment is recorded');
        $this->assertSame(1, $this->countRows('cpms_payments', 'id = %d AND status = %s', [$paymentId, 'captured']), 'fixture: the payment is captured');

        $denied = null;
        try {
            App::financeService()->refundPayment($this->secretaryUserId, $paymentId, 'بازپرداخت پس از T1', ['amount' => 1000], $this->uuid());
        } catch (FinanceException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'a refund at T1 is denied even for an opened Visit');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(503, $denied->httpStatus, 'denial status was ' . $denied->httpStatus);
        $this->assertSame(0.0, (float) App::db()->fetchValue(
            'SELECT refunded_amount FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d',
            [$paymentId]
        ), 'the denied refund left the payment unrefunded');
    }

    public function testVisitFirstOpenedAtT1IsNotInvoicable(): void
    {
        $t0 = time() - 90 * 86400;
        $t1 = LicenseStagePolicy::t1($t0);
        $this->assertGreaterThan(0, $t1, 'fixture: T1 resolves for the installed term');
        $this->assertTrue(time() >= $t1, 'fixture: the wall clock is past T1 for this term');
        $this->installSignedExpiration($t0);

        $visitId = $this->makeOpenVisitRow($t1, 'consultation_completed');
        $this->assertSame(1, $this->countRows('cpms_visits', 'id = %d AND active = 1', [$visitId]), 'fixture: the Visit row exists and is open');

        $denied = null;
        try {
            App::financeService()->issueInvoice($this->secretaryUserId, [
                'visit_id' => $visitId,
                'items' => [['description' => 'Visit opened at T1', 'unit_price' => 50000, 'quantity' => 1]],
            ]);
        } catch (FinanceException $e) {
            $denied = $e;
        }

        $this->assertNotNull($denied, 'a Visit first opened at T1 is not a finish-lane Visit');
        $this->assertSame('CLINIC_LICENSE_BLOCKED', $denied->errorCode, 'denial code was ' . $denied->errorCode);
        $this->assertSame(0, $this->countRows('cpms_invoices', 'visit_id = %d', [$visitId]), 'the denied invoice wrote no row');
    }

    // ================= L5 — read-only records stay readable at Stage 3 =================

    public function testReadOnlyRecordsRemainReadableAtStage3(): void
    {
        $t0 = time() - 90 * 86400;
        $this->assertTrue(time() >= LicenseStagePolicy::t1($t0), 'fixture: the wall clock is past T1 for this term');
        $this->installSignedExpiration($t0);
        $this->assertSame(1, $this->countRows('cpms_patients', 'id = %d', [$this->patientId]), 'fixture: the patient record exists');

        wp_set_current_user($this->secretaryUserId);

        $patientResponse = $this->dispatch('GET', self::NS . '/patients/' . $this->patientId);
        $this->assertSame(200, $patientResponse->get_status(), 'patient read status was ' . $patientResponse->get_status());
        $patientBody = $patientResponse->get_data();
        $this->assertSame($this->patientId, (int) $patientBody['data']['id'], 'the patient payload is the same record');
        $this->assertSame('MR-LS-0001', (string) $patientBody['data']['mrn'], 'the patient payload carries the stored MRN');

        $summaryResponse = $this->dispatch('GET', self::NS . '/finance/summary');
        $this->assertSame(200, $summaryResponse->get_status(), 'finance summary status was ' . $summaryResponse->get_status());
        $summaryBody = $summaryResponse->get_data();
        $this->assertArrayHasKey('revenue', $summaryBody['data'], 'the summary payload carries the revenue block');
        $this->assertArrayHasKey('payment_count', $summaryBody['data']['revenue'], 'the revenue block carries the counter');
    }

    // ================= Fixtures =================

    private function migratedDefaultClinicId(): int
    {
        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE slug = %s LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'default'
            )
        );
        $this->assertGreaterThan(0, $id, 'fixture: the migrated default Clinic exists');

        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        return (int) self::factory()->user->create([
            'role' => $role,
            'user_login' => $login . bin2hex(random_bytes(3)),
        ]);
    }

    /**
     * @return array{id: int, date: string, time: string}
     */
    private function makeSlot(int $dayOffset, string $time, int $capacity = 1): array
    {
        global $wpdb;
        $date = gmdate('Y-m-d', time() + $dayOffset * 86400);
        $now = App::db()->nowUtcSql();

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                     (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %d, %s, %s, 20, %d, 0, 0, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $this->clinicId,
                $this->clinicianId,
                $date,
                $time,
                $capacity,
                $now,
                $now
            )
        );

        return ['id' => (int) $wpdb->insert_id, 'date' => $date, 'time' => $time];
    }

    private function makeAppointment(int $createdAtUtc, string $slotDate, string $slotTime): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $created_at = gmdate('Y-m-d H:i:s', $createdAtUtc) . '.000';
        $locationTz = (string) App::db()->fetchValue(
            'SELECT timezone FROM ' . App::db()->table('cpms_locations') . ' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1',
            [$this->clinicId]
        );
        $this->assertNotSame('', $locationTz, 'fixture: the primary Location carries a timezone');

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                     (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %d, %s, %s, 20, 1, 1, 0, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $this->clinicId,
                $this->clinicianId,
                $slotDate,
                $slotTime,
                $now,
                $now
            )
        );
        $slotId = (int) $wpdb->insert_id;

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_appointments
                     (clinic_id, location_id, reference_code, patient_id, clinician_id, slot_id, slot_date, slot_time,
                      duration_min, slot_end_time, status, is_walkin_express, confirmed_at, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %s, %d, %d, %d, %s, %s, 20, %s, "confirmed", 0, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $this->clinicId,
                'LS-' . bin2hex(random_bytes(6)),
                $this->patientId,
                $this->clinicianId,
                $slotId,
                $slotDate,
                $slotTime,
                (new \DateTimeImmutable($slotDate . ' ' . $slotTime, new \DateTimeZone($locationTz)))->add(new \DateInterval('PT20M'))->format('H:i:s'),
                $created_at,
                $created_at,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    /** Persisted open (active, non-terminal) Visit row with an explicit created_at. */
    private function makeOpenVisitRow(int $createdAtUtc, string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $stamp = gmdate('Y-m-d H:i:s', $createdAtUtc) . '.000';

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_visits
                     (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, active, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %d, %d, "walk_in", %s, %s, %s, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicId,
                $this->clinicId,
                $this->clinicianId,
                $this->patientId,
                $status,
                gmdate('Y-m-d', $createdAtUtc),
                $stamp,
                $stamp,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Row count with an optional WHERE fragment and its bound parameters.
     *
     * @param list<mixed> $params
     */
    private function countRows(string $table, string $where = '', array $params = []): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . App::db()->table($table) . ($where !== '' ? ' WHERE ' . $where : '');

        return (int) App::db()->fetchValue($sql, $params);
    }

    private function uuid(): string
    {
        $d = static fn (int $len): string => bin2hex(random_bytes((int) ceil($len / 2)));

        return sprintf('%s-%s-4%s-%s-%s', $d(8), $d(4), substr($d(3), 0, 3), $d(4), $d(12));
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $route, array $body = [], array $headers = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        return rest_do_request($request);
    }

    // ================= Gate/clock wiring =================

    private function gateAt(int $now): SignedLicenseGate
    {
        return new SignedLicenseGate(App::licenseService(), new ReturningPatientRepository(App::db()), static fn (): int => $now);
    }

    private function bookingAt(int $now): BookingService
    {
        $db = App::db();

        return new BookingService(
            $db,
            new SlotRepository($db),
            new AppointmentRepository($db),
            new PatientRepository($db),
            App::settingsFactory(),
            $this->gateAt($now),
            App::audit(),
            App::op(),
            new Idempotency($db),
            App::smsService()
        );
    }

    private function visitsAt(int $now): VisitService
    {
        $db = App::db();

        return new VisitService(
            $db,
            new VisitRepository($db),
            new AppointmentRepository($db),
            App::settingsFactory(),
            App::audit(),
            $this->gateAt($now),
            null,
            null,
            new MembershipRepository($db)
        );
    }

    private function patientsAt(int $now): PatientService
    {
        $db = App::db();

        return new PatientService($db, new PatientRepository($db), $this->gateAt($now), App::audit(), App::op());
    }
}
