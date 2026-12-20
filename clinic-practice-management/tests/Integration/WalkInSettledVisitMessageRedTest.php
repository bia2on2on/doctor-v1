<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_UnitTestCase;

/**
 * Defect 2 — متنِ «ویزیتِ فعالِ تکراری» در پذیرشِ Walk-in/Check-in باید وضعیتِ
 * واقعیِ ویزیتِ موجود را بگوید؛ کد/وضعیت HTTP/داده تغییر نمی‌کند.
 *
 * CONTRACT UNDER TEST
 *  1. ویزیتِ موجود در وضعیت `paid` → همان کد `CLINIC_DUPLICATE_ACTIVE_VISIT` و
 *     همان 409، اما متن می‌گوید پرداخت ثبت شده و مسیرِ خروجِ بیمار (که در
 *     پنلِ مالیِ کارکنان وجود دارد) را یادآوری می‌کند.
 *  2. ویزیتِ موجود در `consultation_completed` یا `awaiting_payment` → همان
 *     کد/409 و متنِ میانی (ویزیت پایان یافته و در انتظار تسویه).
 *  3. هر وضعیتِ دیگر (مثل `waiting`) → متنِ امروز بدونِ تغییر.
 *  4. مسیرِ مشترک: همان متن از مسیرِ Check-in هم برمی‌گردد (گاردِ واحد).
 *
 * FIXTURE RULES: dynamic Organization + dynamic Clinic ids, durable memberships
 * through the production primitive, the trusted Clinic through an explicit
 * ClinicScope, each fixture insertion asserted (class D on fixture failure).
 */
final class WalkInSettledVisitMessageRedTest extends WP_UnitTestCase
{
    private const TZ = 'Asia/Tehran';

    /** The message the gate must carry for a settled (paid) visit. */
    private const MSG_PAID = 'این بیمار امروز ویزیت فعال دارد و پرداخت آن ثبت شده است؛ ابتدا خروج بیمار را ثبت کنید.';

    /** The message the gate must carry once the consultation is finished but not settled. */
    private const MSG_SETTLING = 'این بیمار امروز ویزیت فعال دارد که پایان یافته و در انتظار تسویه است.';

    /** The unchanged message of a live (queued / in-consultation) visit. */
    private const MSG_LIVE = 'این بیمار امروز ویزیت فعال (در جریان) دارد';

    private int $orgId = 0;

    private int $clinicId = 0;

    private int $locationId = 0;

    private int $clinicianId = 0;

    private int $patientId = 0;

    private int $secretaryUserId = 0;

    private int $doctorUserId = 0;

    /** @var mixed */
    private $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        wp_set_current_user(0);

        self::assertContains(self::TZ, timezone_identifiers_list(), 'ENVIRONMENT precondition: the PHP timezone database provides ' . self::TZ);

        $this->orgId = $this->createOrganization();
        $this->clinicId = $this->createClinic();
        $this->locationId = $this->createLocation($this->clinicId);

        $this->secretaryUserId = $this->makeUser('wm5_secretary', 'cpms_secretary');
        self::assertGreaterThan(0, cpms_test_seed_membership($this->secretaryUserId, $this->clinicId, 'cpms_secretary'), 'precondition: the secretary membership');

        $this->doctorUserId = $this->makeUser('wm5_doctor', 'cpms_doctor');
        self::assertGreaterThan(0, cpms_test_seed_membership($this->doctorUserId, $this->clinicId, 'cpms_doctor'), 'precondition: the doctor membership');

        $this->clinicianId = $this->insertClinician($this->clinicId, $this->doctorUserId);
        $this->patientId = $this->insertPatient($this->clinicId);

        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        $this->purgeRows();
        parent::tearDown();
    }

    // ==================================================================
    // T1 — a paid visit: the gate explains that payment is recorded and the
    //      only remaining step is the patient check-out.
    // ==================================================================

    public function testT1PaidVisitGetsCheckOutMessage(): void
    {
        $visitId = $this->makeVisitInStatus('paid');

        $error = $this->walkInFailure();
        self::assertSame('CLINIC_DUPLICATE_ACTIVE_VISIT', $error->errorCode, 'T1: the machine code is unchanged');
        self::assertSame(409, $error->httpStatus, 'T1: the HTTP status is unchanged');
        self::assertSame('paid', (string) ($error->data['visit_status'] ?? ''), 'T1: the data still names the persisted visit status');
        self::assertSame((int) $visitId, (int) ($error->data['visit_id'] ?? 0), 'T1: the data still names the persisted visit id');
        self::assertSame(
            self::MSG_PAID,
            $error->getMessage(),
            'T1 DEFECT: for a paid visit the gate still says «ویزیت فعال (در جریان) دارد» and the operator is not told that payment is done and the check-out remains'
        );
    }

    // ==================================================================
    // T2 — awaiting payment: finished but not settled.
    // ==================================================================

    public function testT2AwaitingPaymentVisitGetsSettlingMessage(): void
    {
        $this->makeVisitInStatus('awaiting_payment');

        $error = $this->walkInFailure();
        self::assertSame('CLINIC_DUPLICATE_ACTIVE_VISIT', $error->errorCode, 'T2: the machine code is unchanged');
        self::assertSame(409, $error->httpStatus, 'T2: the HTTP status is unchanged');
        self::assertSame(self::MSG_SETTLING, $error->getMessage(), 'T2 DEFECT: an awaiting-payment visit is still described as an in-progress consultation');
    }

    // ==================================================================
    // T3 — consultation completed (invoice not yet issued).
    // ==================================================================

    public function testT3CompletedConsultationGetsSettlingMessage(): void
    {
        $this->makeVisitInStatus('consultation_completed');

        $error = $this->walkInFailure();
        self::assertSame('CLINIC_DUPLICATE_ACTIVE_VISIT', $error->errorCode, 'T3: the machine code is unchanged');
        self::assertSame(409, $error->httpStatus, 'T3: the HTTP status is unchanged');
        self::assertSame(self::MSG_SETTLING, $error->getMessage(), 'T3 DEFECT: a completed consultation is still described as an in-progress consultation');
    }

    // ==================================================================
    // T4 — regression: a live visit keeps today's text and shape.
    // ==================================================================

    public function testT4LiveVisitKeepsTodaysMessage(): void
    {
        $this->makeVisitInStatus('waiting');

        $error = $this->walkInFailure();
        self::assertSame('CLINIC_DUPLICATE_ACTIVE_VISIT', $error->errorCode, 'T4: the machine code is unchanged');
        self::assertSame(409, $error->httpStatus, 'T4: the HTTP status is unchanged');
        self::assertSame(self::MSG_LIVE, $error->getMessage(), 'T4: the message of a live visit must not change');
        self::assertSame('waiting', (string) ($error->data['visit_status'] ?? ''), 'T4: the data still names the persisted status');
    }

    // ==================================================================
    // T5 — the same gate guards the check-in path (shared refusal).
    // ==================================================================

    public function testT5CheckInPathCarriesTheSamePaidMessage(): void
    {
        $this->makeVisitInStatus('paid');
        $appointmentId = $this->insertTodayAppointment();

        $error = null;
        try {
            App::visitService()->checkIn($this->secretaryUserId, $this->patientId, $appointmentId);
            self::fail('T5: a second admission for the same patient must be refused');
        } catch (VisitException $e) {
            $error = $e;
        }

        self::assertSame('CLINIC_DUPLICATE_ACTIVE_VISIT', $error->errorCode, 'T5: the check-in path uses the same machine code');
        self::assertSame(409, $error->httpStatus, 'T5: the check-in path uses the same HTTP status');
        self::assertSame(self::MSG_PAID, $error->getMessage(), 'T5 DEFECT: the check-in path does not carry the settled-visit message');
    }

    // ==================================================================
    // Helpers
    // ==================================================================

    private function walkInFailure(): VisitException
    {
        try {
            App::visitService()->walkIn($this->secretaryUserId, $this->patientId, $this->clinicianId);
        } catch (VisitException $e) {
            return $e;
        }

        self::fail('the walk-in of a patient who already holds an active visit must be refused');
    }

    /**
     * Drives ONE real visit through the production state machine to $status and
     * returns its id. Each step asserts the persisted status, so a fixture that
     * misses the state reads as a class-D failure, not as a product RED.
     */
    private function makeVisitInStatus(string $status): int
    {
        $visit = App::visitService()->walkIn($this->secretaryUserId, $this->patientId, $this->clinicianId);
        $visitId = (int) ($visit['id'] ?? 0);
        self::assertGreaterThan(0, $visitId, 'precondition: the walk-in visit exists');
        self::assertSame('waiting', (string) ($visit['status'] ?? ''), 'precondition: a walk-in starts in the queue');

        if ('waiting' === $status) {
            return $visitId;
        }

        $visit = App::visitService()->transition($this->doctorUserId, $visitId, 'call', ['room' => '1']);
        self::assertSame('called', (string) $visit['status'], 'precondition: call');

        $visit = App::visitService()->transition($this->doctorUserId, $visitId, 'start', []);
        self::assertSame('in_consultation', (string) $visit['status'], 'precondition: start');

        $visit = App::visitService()->transition($this->doctorUserId, $visitId, 'complete', []);
        self::assertSame('consultation_completed', (string) $visit['status'], 'precondition: complete');
        if ('consultation_completed' === $status) {
            return $visitId;
        }

        $visit = App::visitService()->transition($this->secretaryUserId, $visitId, 'invoice_ready', []);
        self::assertSame('awaiting_payment', (string) $visit['status'], 'precondition: invoice_ready');
        if ('awaiting_payment' === $status) {
            return $visitId;
        }

        self::assertSame('paid', $status, 'precondition: the requested target status is supported by this helper');
        $row = App::db()->fetchRow('SELECT * FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        self::assertNotNull($row, 'precondition: the persisted visit row');
        $settled = App::visitService()->applyTransition(0, $row, 'settled', [], 'system');
        self::assertSame('paid', (string) $settled['status'], 'precondition: the payment settles the visit');

        return $visitId;
    }

    /** A confirmed appointment for THIS patient/clinician on the Location-local today. */
    private function insertTodayAppointment(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $today = (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                 (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity,
                  booked_count, held_count, is_open, generated_from, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %s, 30, 1, 1, 0, 1, "manual", %s, %s)', // phpcs:ignore
            $this->clinicId,
            $this->locationId,
            $this->clinicianId,
            $today,
            '09:00:00',
            $now,
            $now
        ));
        $slotId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $slotId, 'precondition: the slot row (' . $wpdb->last_error . ')');

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_appointments
                 (clinic_id, location_id, reference_code, patient_id, clinician_id, slot_id, slot_date, slot_time,
                  duration_min, slot_end_time, status, is_walkin_express, confirmed_at, created_at, updated_at)
             VALUES (%d, %d, %s, %d, %d, %d, %s, %s, 30, %s, "confirmed", 0, %s, %s, %s)', // phpcs:ignore
            $this->clinicId,
            $this->locationId,
            'WM5-' . bin2hex(random_bytes(5)),
            $this->patientId,
            $this->clinicianId,
            $slotId,
            $today,
            '09:00:00',
            '09:30:00',
            $now,
            $now,
            $now
        ));
        $appointmentId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $appointmentId, 'precondition: the appointment row (' . $wpdb->last_error . ')');

        return $appointmentId;
    }

    // ==================================================================
    // Fixtures (dynamic ids only)
    // ==================================================================

    private function createOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
             VALUES (%s, %s, "active", %s, %s)', // phpcs:ignore
            'WM5 Org ' . $unique,
            'wm5-org-' . $unique,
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
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                 (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore
            $this->orgId,
            'WM5 Clinic ' . $unique,
            'wm5-clinic-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id, 'precondition: the Clinic id is dynamic');

        return $id;
    }

    private function createLocation(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                 (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            'WM5 Loc ' . $unique,
            'wm5-loc-' . $unique,
            self::TZ,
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
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@wm5.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function insertClinician(int $clinicId, int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            'Dr WM5',
            $wpUserId,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinician row (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertPatient(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore
            $clinicId,
            'MR-WM5-' . bin2hex(random_bytes(4)),
            'WM',
            'Patient',
            '0913' . random_int(1000000, 9999999),
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: patient row (' . $wpdb->last_error . ')');

        return $id;
    }

    /** Cleanup by the real schema — only the rows of THIS test's Organization. */
    private function purgeRows(): void
    {
        global $wpdb;
        $org = (int) $this->orgId;
        if ($org <= 0) {
            return;
        }
        $wpdb->query('UPDATE ' . $wpdb->prefix . 'cpms_appointments a
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = a.clinic_id
                      SET a.active_visit_id = NULL WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE h FROM ' . $wpdb->prefix . 'cpms_visit_status_history h
                      JOIN ' . $wpdb->prefix . 'cpms_visits v ON v.id = h.visit_id
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = v.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE v FROM ' . $wpdb->prefix . 'cpms_visits v
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = v.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE a FROM ' . $wpdb->prefix . 'cpms_appointments a
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = a.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE p FROM ' . $wpdb->prefix . 'cpms_patients p
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = p.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE s FROM ' . $wpdb->prefix . 'cpms_settings s
                      WHERE s.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE a FROM ' . $wpdb->prefix . 'cpms_audit_logs a
                      WHERE a.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_schedule_slots t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE mc FROM ' . $wpdb->prefix . 'cpms_membership_capabilities mc
                      JOIN ' . $wpdb->prefix . 'cpms_clinic_memberships m ON m.id = mc.membership_id
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE m FROM ' . $wpdb->prefix . 'cpms_clinic_memberships m
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE n FROM ' . $wpdb->prefix . 'cpms_notifications n
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = n.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinicians t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_locations t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore
    }
}
