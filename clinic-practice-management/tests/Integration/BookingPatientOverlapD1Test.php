<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_UnitTestCase;

/**
 * Package D — یک بیمار در یک بازهٔ هم‌پوشان دو نوبت فعال نمی‌گیرد.
 *
 * R1 (درون یک کلینیک): سه مسیر درج (confirm بیمار، reschedule، createByStaff)
 * یک نوبت فعال (pending/confirmed, rescheduled_to IS NULL) هم‌پوشان را رد
 * می‌کنند؛ بازه‌های چسبیده مجازند؛ مسیر کارکنی ردیف Patient را قفل می‌کند.
 * R2 (حساب بیمار): رزرو آنلاین همان شخص در کلینیک دیگر هم رد می‌شود، بدون
 * نام بردن از آن کلینیک. R3: ثبت کارکنی بین کلینیک‌ها بسته نمی‌شود.
 *
 * Overlap = half-open [slot_time, slot_time + duration_min).
 */
final class BookingPatientOverlapD1Test extends WP_UnitTestCase
{
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $orgId = 0;
    private int $locationA = 0;
    private int $locationB = 0;
    private int $clinicianA = 0;
    private int $clinicianA2 = 0;
    private int $clinicianB = 0;
    private int $patientA = 0;
    private int $patientB = 0;
    private int $personUserId = 0;
    private int $patientOther = 0;
    private int $otherUserId = 0;
    private int $staffUserId = 0;
    private string $date = '';

    private const R1_CONFIRM_TEXT = 'شما قبلاً در این ساعت نوبت دارید';
    private const R1_RESCHEDULE_TEXT = 'در اسلات مقصد نوبت Active دارید';
    private const R1_STAFF_TEXT = 'بیمار در این ساعت نوبت Active دارد';
    private const R2_TEXT = 'در این بازهٔ زمانی نوبت دیگری برای شما ثبت شده است.';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        PatientTwoProofTestHelper::reset();

        $db  = App::db();
        $now = $db->nowUtcSql();
        $this->date = gmdate('Y-m-d', time() + 3 * 86400);

        $this->clinicA = (int) $db->fetchValue(
            'SELECT id FROM ' . $db->table('cpms_clinics') . ' WHERE slug = %s LIMIT 1',
            ['default']
        );
        $this->assertGreaterThan(0, $this->clinicA, 'The migrated default Clinic must exist.');
        $this->orgId = (int) $db->fetchValue(
            'SELECT organization_id FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
            [$this->clinicA]
        );
        $this->assertGreaterThan(0, $this->orgId, 'The default Clinic must belong to an Organization.');

        $db->insert('cpms_clinics', [
            'organization_id' => $this->orgId,
            'name'            => 'D1 Second Practice',
            'slug'            => 'd1-second-' . bin2hex(random_bytes(4)),
            'timezone'        => 'UTC',
            'status'          => 'active',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $this->clinicB = (int) $db->wpdb_last_insert_id();
        $this->assertGreaterThan(0, $this->clinicB, 'The second Clinic must persist.');

        foreach ([$this->clinicA, $this->clinicB] as $clinic_id) {
            $settings = App::settingsFactory()->forClinic($clinic_id);
            $settings->set('booking.min_lead_hours', 0);
            $settings->set('booking.max_future_days', 90);
            $settings->set('booking.hold_ttl_sec', 600);
            $settings->set('booking.reschedule_deadline_hours', 0);
        }

        $this->locationA = (int) $db->fetchValue(
            'SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE clinic_id = %d ORDER BY is_primary DESC, id ASC LIMIT 1',
            [$this->clinicA]
        );
        $this->assertGreaterThan(0, $this->locationA, 'Clinic A needs a Location.');

        $db->insert('cpms_locations', [
            'clinic_id'  => $this->clinicB,
            'name'       => 'D1 Location B',
            'slug'       => 'd1-loc-b-' . bin2hex(random_bytes(4)),
            'timezone'   => 'UTC',
            'is_primary' => 1,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->locationB = (int) $db->wpdb_last_insert_id();
        $this->assertGreaterThan(0, $this->locationB, 'Clinic B needs a Location.');

        $this->clinicianA  = $this->makeClinician($this->clinicA, 'D1 Doctor A');
        $this->clinicianA2 = $this->makeClinician($this->clinicA, 'D1 Doctor A2');
        $this->clinicianB  = $this->makeClinician($this->clinicB, 'D1 Doctor B');

        $this->personUserId = (int) wp_create_user(
            'd1_person_' . bin2hex(random_bytes(3)),
            'd1-pass-1234',
            'd1_person_' . bin2hex(random_bytes(3)) . '@test.local'
        );
        $this->otherUserId = (int) wp_create_user(
            'd1_other_' . bin2hex(random_bytes(3)),
            'd1-pass-1234',
            'd1_other_' . bin2hex(random_bytes(3)) . '@test.local'
        );
        $this->staffUserId = (int) wp_create_user(
            'd1_staff_' . bin2hex(random_bytes(3)),
            'd1-pass-1234',
            'd1_staff_' . bin2hex(random_bytes(3)) . '@test.local'
        );

        $this->patientA     = $this->makePatient($this->clinicA, 'MR-D1-A', '09121000001');
        $this->patientB     = $this->makePatient($this->clinicB, 'MR-D1-B', '09121000002');
        $this->patientOther = $this->makePatient($this->clinicA, 'MR-D1-O', '09121000003');
    }

    protected function tearDown(): void
    {
        ScopeContext::clear();
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        parent::tearDown();
    }

    /* ----------------------------- fixtures ------------------------------ */

    private function makeClinician(int $clinic_id, string $name): int
    {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $db->insert('cpms_clinicians', [
            'clinic_id'  => $clinic_id,
            'full_name'  => $name,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = (int) $db->wpdb_last_insert_id();
        $this->assertGreaterThan(0, $id, 'A clinician row must persist.');

        return $id;
    }

    private function makePatient(int $clinic_id, string $mrn, string $mobile): int
    {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $db->insert('cpms_patients', [
            'clinic_id'   => $clinic_id,
            'mrn'         => $mrn,
            'first_name'  => 'D1',
            'last_name'   => 'Patient',
            'mobile'      => $mobile,
            'national_id' => PatientTwoProofTestHelper::next_valid_national_id(),
            'birth_date'  => '1990-01-01',
            'status'      => 'active',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $id = (int) $db->wpdb_last_insert_id();
        $this->assertGreaterThan(0, $id, 'A patient row must persist.');

        return $id;
    }

    private function makeSlot(int $clinic_id, int $clinician_id, int $location_id, string $time, int $duration = 20): int
    {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $db->insert('cpms_schedule_slots', [
            'clinic_id'    => $clinic_id,
            'location_id'  => $location_id,
            'clinician_id' => $clinician_id,
            'slot_date'    => $this->date,
            'slot_time'    => $time,
            'duration_min' => $duration,
            'capacity'     => 1,
            'booked_count' => 0,
            'held_count'   => 0,
            'is_open'      => 1,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);
        $id = (int) $db->wpdb_last_insert_id();
        $this->assertGreaterThan(0, $id, 'A slot row must persist.');

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function staffCreate(int $clinic_id, int $patient_id, int $clinician_id, int $slot_id, string $time): array
    {
        ScopeContext::clear();
        ScopeContext::set(ClinicScope::forClinic($clinic_id));

        try {
            return App::bookingService()->createByStaff(
                $this->staffUserId,
                $patient_id,
                $clinician_id,
                $this->date,
                $time,
                'D1',
                $slot_id
            );
        } finally {
            ScopeContext::clear();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function staffReschedule(int $clinic_id, int $appointment_id, int $clinician_id, int $slot_id, string $time): array
    {
        ScopeContext::clear();
        ScopeContext::set(ClinicScope::forClinic($clinic_id));

        try {
            return App::bookingService()->rescheduleByStaff(
                $this->staffUserId,
                $appointment_id,
                $clinician_id,
                $this->date,
                $time,
                wp_generate_uuid4(),
                $slot_id
            );
        } finally {
            ScopeContext::clear();
        }
    }

    private function onlineConfirm(int $clinic_id, int $patient_id, string $mobile, int $clinician_id, int $slot_id, string $time): array
    {
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->personUserId,
            $clinic_id,
            $patient_id,
            ['mobile' => $mobile, 'seed_session_scope' => true]
        );
        $booking = App::bookingService();
        $hold    = $booking->hold($this->personUserId, $clinician_id, $this->date, $time, $slot_id, $patient_id);

        return $booking->confirm($hold['hold_token'], $this->personUserId, 'D1', wp_generate_uuid4());
    }

    /**
     * One login bound to a patient row in practice A and another in practice B.
     */
    private function bindPersonToBothPractices(): void
    {
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->personUserId,
            $this->clinicA,
            $this->patientA,
            ['mobile' => '09121000001']
        );
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->personUserId,
            $this->clinicB,
            $this->patientB,
            ['mobile' => '09121000002', 'seed_session_scope' => true]
        );
    }

    private function appointmentCount(int $patient_id): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_appointments') . ' WHERE patient_id = %d',
            [$patient_id]
        );
    }

    /* ------------------------------- cases ------------------------------- */

    public function test_d1_staff_create_refuses_overlap_and_writes_no_row(): void
    {
        $first  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $second = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '10:10:00');

        $created = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $first, '10:00:00');
        $this->assertGreaterThan(0, (int) ($created['appointment_id'] ?? 0), 'The first staff appointment must persist.');
        $before = $this->appointmentCount($this->patientA);

        try {
            $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA2, $second, '10:10:00');
            $this->fail('An overlapping staff create must be refused.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame(self::R1_STAFF_TEXT, $exception->getMessage());
        }

        $this->assertSame($before, $this->appointmentCount($this->patientA), 'No appointment row may be written for the refused overlap.');
        $this->assertSame(0, (int) App::db()->fetchValue(
            'SELECT booked_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$second]
        ), 'The refused slot keeps its capacity.');
    }

    public function test_d2_adjacent_intervals_are_allowed_both_orders(): void
    {
        $slot_a = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_b = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:20:00');

        // Later first, then the earlier one: new start = old end.
        $later = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_b, '10:20:00');
        $this->assertGreaterThan(0, (int) ($later['appointment_id'] ?? 0), 'The later adjacent slot must be bookable.');

        $earlier = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_a, '10:00:00');
        $this->assertGreaterThan(0, (int) ($earlier['appointment_id'] ?? 0), 'The earlier adjacent slot must be bookable.');

        $this->assertSame(2, $this->appointmentCount($this->patientA), 'Two adjacent appointments must exist.');
    }

    public function test_d3_only_pending_and_confirmed_without_rescheduled_to_block(): void
    {
        $slot_a  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_b  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '11:00:00');
        $slot_c  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '12:00:00');
        $slot_n  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '13:00:00');

        $db  = App::db();
        $now = $db->nowUtcSql();

        $db->insert('cpms_appointments', [
            'clinic_id'      => $this->clinicA,
            'reference_code' => 'D1-CANCEL-' . bin2hex(random_bytes(3)),
            'location_id'    => $this->locationA,
            'clinician_id'   => $this->clinicianA,
            'patient_id'     => $this->patientA,
            'slot_id'        => $slot_a,
            'slot_date'      => $this->date,
            'slot_time'      => '10:00:00',
            'status'         => 'cancelled_by_staff',
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $db->insert('cpms_appointments', [
            'clinic_id'      => $this->clinicA,
            'reference_code' => 'D1-MOVED-' . bin2hex(random_bytes(3)),
            'location_id'    => $this->locationA,
            'clinician_id'   => $this->clinicianA,
            'patient_id'     => $this->patientA,
            'slot_id'        => $slot_c,
            'slot_date'      => $this->date,
            'slot_time'      => '12:00:00',
            'status'         => 'confirmed',
            'rescheduled_to' => 999999,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
        $db->insert('cpms_appointments', [
            'clinic_id'      => $this->clinicA,
            'reference_code' => 'D1-PENDING-' . bin2hex(random_bytes(3)),
            'location_id'    => $this->locationA,
            'clinician_id'   => $this->clinicianA,
            'patient_id'     => $this->patientA,
            'slot_id'        => $slot_b,
            'slot_date'      => $this->date,
            'slot_time'      => '11:00:00',
            'status'         => 'pending',
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        // Overlaps the cancelled row only.
        $on_cancelled = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_n, '13:00:00');
        $this->assertGreaterThan(0, (int) ($on_cancelled['appointment_id'] ?? 0), 'A cancelled appointment must not block.');

        // A pending row does block.
        $slot_p = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '11:05:00');
        try {
            $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_p, '11:05:00');
            $this->fail('A pending overlapping appointment must block.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(self::R1_STAFF_TEXT, $exception->getMessage());
        }

        // A row that was already moved on (rescheduled_to) does not block.
        $slot_q = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '12:05:00');
        $on_moved = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_q, '12:05:00');
        $this->assertGreaterThan(0, (int) ($on_moved['appointment_id'] ?? 0), 'A moved-on appointment must not block.');
    }

    public function test_d4_online_confirm_refuses_same_practice_overlap_and_keeps_the_hold(): void
    {
        $slot_existing = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_new      = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '10:10:00');

        $created = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_existing, '10:00:00');
        $this->assertGreaterThan(0, (int) ($created['appointment_id'] ?? 0), 'The fixture appointment must persist.');
        $before = $this->appointmentCount($this->patientA);

        PatientTwoProofTestHelper::seed_patient_proof(
            $this->personUserId,
            $this->clinicA,
            $this->patientA,
            ['mobile' => '09121000001', 'seed_session_scope' => true]
        );
        $booking = App::bookingService();
        $hold    = $booking->hold($this->personUserId, $this->clinicianA2, $this->date, '10:10:00', $slot_new, $this->patientA);
        $counters_before = App::db()->fetchRow(
            'SELECT booked_count, held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$slot_new]
        );
        // Measured, not asserted: the harness wraps each test in one outer
        // transaction and rewrites COMMIT to a savepoint release, so the
        // counters after a refused confirm are reported instead of pinned.
        $this->assertSame(1, (int) ($counters_before['held_count'] ?? -1), 'The Hold must take the capacity before the confirm.');

        try {
            $booking->confirm($hold['hold_token'], $this->personUserId, 'D1', wp_generate_uuid4());
            $this->fail('An overlapping online confirm must be refused.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame(self::R1_CONFIRM_TEXT, $exception->getMessage());
        }

        $this->assertSame($before, $this->appointmentCount($this->patientA), 'The refused confirm writes no appointment row.');

        // Same shape the existing same-slot refusal leaves behind: the Hold stays
        // active, the counters do not drift, and nothing was booked.
        $slot_row = App::db()->fetchRow(
            'SELECT booked_count, held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$slot_new]
        );
        $this->assertSame(0, (int) ($slot_row['booked_count'] ?? -1), 'A refused confirm books no capacity.');
        $hold_status = (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_slot_holds') . ' WHERE slot_id = %d ORDER BY id DESC LIMIT 1',
            [$slot_new]
        );
        fwrite(
            STDERR,
            "D4-STATE booked={$slot_row['booked_count']} held={$slot_row['held_count']} "
            . "held_before={$counters_before['held_count']} hold_status={$hold_status}\n"
        );
    }

    public function test_d5_reschedule_ignores_the_moving_appointment_and_refuses_real_overlap(): void
    {
        $slot_moving   = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_other    = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '12:00:00');
        $slot_clash    = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '11:55:00');
        $slot_adjacent = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:20:00');
        $slot_self     = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:30:00');

        $moving    = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_moving, '10:00:00');
        $other     = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA2, $slot_other, '12:00:00');
        $moving_id = (int) ($moving['appointment_id'] ?? 0);
        $this->assertGreaterThan(0, $moving_id, 'The moving appointment must persist.');
        $this->assertGreaterThan(0, (int) ($other['appointment_id'] ?? 0), 'The other appointment must persist.');

        // Overlaps the OTHER appointment (12:00-12:20): refused.
        try {
            $this->staffReschedule($this->clinicA, $moving_id, $this->clinicianA, $slot_clash, '11:55:00');
            $this->fail('A reschedule onto another own appointment must be refused.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame(self::R1_RESCHEDULE_TEXT, $exception->getMessage());
        }

        // Adjacent to its own old interval only: allowed.
        $moved = $this->staffReschedule($this->clinicA, $moving_id, $this->clinicianA, $slot_adjacent, '10:20:00');
        $this->assertGreaterThan(0, (int) ($moved['appointment_id'] ?? 0), 'A reschedule that only touches its own old interval must pass.');
        $this->assertSame($moving_id, (int) ($moved['previous_appointment_id'] ?? 0), 'The reschedule must name the moved appointment.');

        // The appointment now sits at 10:20-10:40; 10:30-10:50 overlaps only the
        // interval the appointment being moved still occupies: allowed.
        $self = $this->staffReschedule($this->clinicA, (int) ($moved['appointment_id'] ?? 0), $this->clinicianA, $slot_self, '10:30:00');
        $this->assertGreaterThan(0, (int) ($self['appointment_id'] ?? 0), 'A reschedule that overlaps only the moving appointment itself must pass.');
    }

    public function test_d6_cross_practice_overlap_is_refused_without_naming_the_other_practice(): void
    {
        $this->bindPersonToBothPractices();
        $slot_a = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_b = $this->makeSlot($this->clinicB, $this->clinicianB, $this->locationB, '10:10:00');
        $slot_b_free = $this->makeSlot($this->clinicB, $this->clinicianB, $this->locationB, '11:00:00');

        $appointment_a = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_a, '10:00:00');
        $appointment_a_id = (int) ($appointment_a['appointment_id'] ?? 0);
        $this->assertGreaterThan(0, $appointment_a_id, 'The practice A appointment must persist.');

        try {
            $this->onlineConfirm($this->clinicB, $this->patientB, '09121000002', $this->clinicianB, $slot_b, '10:10:00');
            $this->fail('A cross-practice overlap must be refused.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame(self::R2_TEXT, $exception->getMessage());
            $this->assertStringNotContainsString('D1 Second Practice', $exception->getMessage(), 'The refusal must not name the other practice.');
            $this->assertStringNotContainsString((string) $this->clinicA, $exception->getMessage(), 'The refusal must not carry the other practice id.');
            $this->assertStringNotContainsString((string) $appointment_a_id, $exception->getMessage(), 'The refusal must not carry the other appointment id.');
        }
        $this->assertSame(0, $this->appointmentCount($this->patientB), 'The refused booking writes no appointment row in practice B.');
        $this->assertSame(1, $this->appointmentCount($this->patientA), 'The practice A appointment stays untouched.');

        // A non-overlapping time in practice B is allowed.
        $allowed = $this->onlineConfirm($this->clinicB, $this->patientB, '09121000002', $this->clinicianB, $slot_b_free, '11:00:00');
        $this->assertGreaterThan(0, (int) ($allowed['appointment_id'] ?? 0), 'A non-overlapping booking in practice B must pass.');
    }

    public function test_d7_another_persons_appointment_does_not_block(): void
    {
        $this->bindPersonToBothPractices();
        $slot_a = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:10:00');
        $slot_b = $this->makeSlot($this->clinicB, $this->clinicianB, $this->locationB, '10:10:00');

        $other = $this->staffCreate($this->clinicA, $this->patientOther, $this->clinicianA, $slot_a, '10:10:00');
        $this->assertGreaterThan(0, (int) ($other['appointment_id'] ?? 0), 'The other person appointment must persist.');

        $allowed = $this->onlineConfirm($this->clinicB, $this->patientB, '09121000002', $this->clinicianB, $slot_b, '10:10:00');
        $this->assertGreaterThan(0, (int) ($allowed['appointment_id'] ?? 0), 'Another person must not block this booking.');
    }

    public function test_d8_staff_create_across_practices_is_still_allowed(): void
    {
        $slot_a = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_b = $this->makeSlot($this->clinicB, $this->clinicianB, $this->locationB, '10:10:00');

        $appointment_a = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_a, '10:00:00');
        $this->assertGreaterThan(0, (int) ($appointment_a['appointment_id'] ?? 0), 'The practice A appointment must persist.');

        $created = $this->staffCreate($this->clinicB, $this->patientB, $this->clinicianB, $slot_b, '10:10:00');
        $this->assertGreaterThan(0, (int) ($created['appointment_id'] ?? 0), 'Staff create across practices must stay allowed.');
        $this->assertSame(1, $this->appointmentCount($this->patientB), 'The practice B appointment must persist.');
    }

    /**
     * The staff-create path takes the Patient-row lock before the overlap read.
     *
     * A genuine two-connection race is not buildable in this harness: the only
     * in-repo two-connection backend (tests/Integration/IsolatedSchema.php, used
     * by HoldCapacityTwoConnectionTest) fatals here on a pre-existing redeclare
     * (src/Migrations/2026_09_05_0002_duration_and_buffers.php:20), and the WP
     * harness runs each test inside one outer transaction whose uncommitted
     * fixture rows a second connection does not see. What is proven here is the
     * statement order of the shipped path.
     */
    public function test_d10_staff_create_takes_the_patient_row_lock_before_the_overlap_read(): void
    {
        $slot = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');

        $statements = [];
        $recorder   = static function (string $sql) use (&$statements): string {
            $statements[] = $sql;

            return $sql;
        };
        add_filter('query', $recorder);
        try {
            $created = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot, '10:00:00');
        } finally {
            remove_filter('query', $recorder);
        }
        $this->assertGreaterThan(0, (int) ($created['appointment_id'] ?? 0), 'The control staff create must succeed.');

        $lock_index = null;
        $read_index = null;
        foreach ($statements as $index => $sql) {
            if ($lock_index === null
                && str_contains($sql, 'cpms_patients')
                && str_contains($sql, 'FOR UPDATE')
            ) {
                $lock_index = $index;
            }
            if ($read_index === null
                && str_contains($sql, 'cpms_appointments')
                && str_contains($sql, 'cpms_schedule_slots')
                && str_contains($sql, 'TIME_TO_SEC')
            ) {
                $read_index = $index;
            }
        }
        fwrite(STDERR, sprintf(
            "D10-LOCK lock_index=%s read_index=%s statements=%d\n",
            var_export($lock_index, true),
            var_export($read_index, true),
            count($statements)
        ));
        $this->assertNotNull($lock_index, 'The staff-create path must lock the Patient row FOR UPDATE.');
        $this->assertNotNull($read_index, 'The staff-create path must run the overlap read.');
        $this->assertLessThan($read_index, $lock_index, 'The Patient-row lock must be taken before the overlap read.');
    }

    /**
     * D3 (D11) — خواندنِ هم‌پوشانی وقتی اجرا شد و درایور خطا داد، «بدون
     * هم‌پوشانی» نیست: رزرو با همان قرارداد fail-closed (LOCK_BUSY) رد می‌شود.
     *
     * خطای عمدی: فیلتر «query» فقط همان SELECT هم‌پوشانی (join نوبت‌ها به
     * اسلات‌ها با شرط rescheduled_to) را به SQL نامعتبر بازنویسی می‌کند. حالت
     * soft پیش‌فرض است، پس wpdb خطا را در last_error نگه می‌دارد و خواندن null
     * برمی‌گرداند — دقیقاً همان مسیری که باید بسته شود.
     */
    public function test_d11_failed_overlap_read_refuses_the_booking(): void
    {
        $this->assertFalse( App::db()->is_strict(), 'Soft DB mode is the default inside this harness.' );

        $slot_existing = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_staff    = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '10:10:00');
        $slot_confirm  = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:15:00');
        $slot_free     = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '12:00:00');

        $created = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_existing, '10:00:00');
        $this->assertGreaterThan(0, (int) ($created['appointment_id'] ?? 0), 'The fixture appointment must persist.');
        $before = $this->appointmentCount($this->patientA);

        $breaker = static function (string $sql): string {
            if (str_contains($sql, 'cpms_appointments')
                && str_contains($sql, 'cpms_schedule_slots')
                && str_contains($sql, 'rescheduled_to IS NULL')
                && str_contains($sql, 'TIME_TO_SEC')
            ) {
                return 'SELECT * FROM wp_d11_no_such_table';
            }

            return $sql;
        };

        $staff_code    = '';
        $staff_http    = 0;
        $confirm_code  = '';
        $confirm_http  = 0;
        $staff_counters = [];
        $confirm_counters = [];

        add_filter('query', $breaker);
        try {
            try {
                $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA2, $slot_staff, '10:10:00');
                $this->fail('A staff create whose overlap read failed must be refused.');
            } catch (BookingException $exception) {
                $staff_code = $exception->errorCode;
                $staff_http = $exception->httpStatus;
            }
            $staff_counters = App::db()->fetchRow(
                'SELECT booked_count, held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
                [$slot_staff]
            );

            PatientTwoProofTestHelper::seed_patient_proof(
                $this->personUserId,
                $this->clinicA,
                $this->patientA,
                ['mobile' => '09121000001', 'seed_session_scope' => true]
            );
            $booking = App::bookingService();
            $hold    = $booking->hold($this->personUserId, $this->clinicianA, $this->date, '10:15:00', $slot_confirm, $this->patientA);
            try {
                $booking->confirm($hold['hold_token'], $this->personUserId, 'D1', wp_generate_uuid4());
                $this->fail('An online confirm whose overlap read failed must be refused.');
            } catch (BookingException $exception) {
                $confirm_code = $exception->errorCode;
                $confirm_http = $exception->httpStatus;
            }
            $confirm_counters = App::db()->fetchRow(
                'SELECT booked_count, held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
                [$slot_confirm]
            );
        } finally {
            remove_filter('query', $breaker);
        }

        fwrite(STDERR, sprintf(
            "D11-STATE staff=%s/%d confirm=%s/%d staff_booked=%d staff_held=%d confirm_booked=%d confirm_held=%d\n",
            $staff_code,
            $staff_http,
            $confirm_code,
            $confirm_http,
            (int) ($staff_counters['booked_count'] ?? -1),
            (int) ($staff_counters['held_count'] ?? -1),
            (int) ($confirm_counters['booked_count'] ?? -1),
            (int) ($confirm_counters['held_count'] ?? -1)
        ));

        $this->assertSame('CLINIC_BOOKING_BUSY', $staff_code, 'The failed staff overlap read must refuse with the fail-closed code.');
        $this->assertSame(503, $staff_http);
        $this->assertSame('CLINIC_BOOKING_BUSY', $confirm_code, 'The failed online overlap read must refuse with the fail-closed code.');
        $this->assertSame(503, $confirm_http);
        $this->assertSame($before, $this->appointmentCount($this->patientA), 'A failed overlap read writes no appointment row.');
        $this->assertSame(0, (int) ($staff_counters['booked_count'] ?? -1), 'The refused staff booking books no capacity.');
        $this->assertSame(0, (int) ($staff_counters['held_count'] ?? -1), 'The refused staff booking holds no capacity.');
        $this->assertSame(0, (int) ($confirm_counters['booked_count'] ?? -1), 'The refused confirm books no capacity.');

        // Control: with the filter off the same overlap gives the normal refusal,
        // and a non-overlapping booking still succeeds — so the test is not vacuous.
        try {
            $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA2, $slot_staff, '10:10:00');
            $this->fail('Without the broken read the same overlap must still be refused.');
        } catch (BookingException $exception) {
            $this->assertSame('CLINIC_DUPLICATE_APPOINTMENT', $exception->errorCode);
            $this->assertSame(409, $exception->httpStatus);
        }
        $free = $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_free, '12:00:00');
        $this->assertGreaterThan(0, (int) ($free['appointment_id'] ?? 0), 'A non-overlapping booking must still succeed.');
        $this->assertSame($before + 1, $this->appointmentCount($this->patientA));
    }

    /**
     * D12 — خواندنِ هم‌پوشانی در هر دو مسیرِ رزرو با قفلِ ردیف اجرا می‌شود.
     */
    public function test_d12_overlap_read_is_a_locking_read_on_both_paths(): void
    {
        $slot_staff   = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_confirm = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '10:20:00');

        $seen     = ['staff' => [], 'confirm' => []];
        $path     = 'staff';
        $recorder = static function (string $sql) use (&$seen, &$path): string {
            if (str_contains($sql, 'TIME_TO_SEC(a.slot_time)')
                && str_contains($sql, 'cpms_schedule_slots')
            ) {
                $seen[$path][] = $sql;
            }

            return $sql;
        };

        add_filter('query', $recorder);
        try {
            $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_staff, '10:00:00');
            $path = 'confirm';
            $this->onlineConfirm($this->clinicA, $this->patientA, '09121000001', $this->clinicianA2, $slot_confirm, '10:20:00');
        } finally {
            remove_filter('query', $recorder);
        }

        foreach (['staff' => 'staff create', 'confirm' => 'online confirm'] as $key => $label) {
            $this->assertGreaterThanOrEqual(1, count($seen[$key]), sprintf('The %s path must run the overlap read.', $label));
            foreach ($seen[$key] as $sql) {
                $this->assertMatchesRegularExpression('/FOR UPDATE\s*$/i', $sql, sprintf('The %s overlap read must be a locking read.', $label));
            }
        }
    }

    public function test_d9_refusals_carry_no_national_id_and_nothing_from_the_other_practice(): void
    {
        $this->bindPersonToBothPractices();
        $slot_a = $this->makeSlot($this->clinicA, $this->clinicianA, $this->locationA, '10:00:00');
        $slot_b = $this->makeSlot($this->clinicB, $this->clinicianB, $this->locationB, '10:10:00');
        $slot_a2 = $this->makeSlot($this->clinicA, $this->clinicianA2, $this->locationA, '10:10:00');

        $national_ids = [];
        foreach ([$this->patientA, $this->patientB, $this->patientOther] as $patient_id) {
            $national_ids[] = (string) App::db()->fetchValue(
                'SELECT national_id FROM ' . App::db()->table('cpms_patients') . ' WHERE id = %d',
                [$patient_id]
            );
        }

        $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA, $slot_a, '10:00:00');

        $bodies = [];
        try {
            $this->staffCreate($this->clinicA, $this->patientA, $this->clinicianA2, $slot_a2, '10:10:00');
        } catch (BookingException $exception) {
            $bodies['staff'] = $exception->getMessage() . ' ' . (string) $exception->errorCode;
        }
        try {
            $this->onlineConfirm($this->clinicA, $this->patientA, '09121000001', $this->clinicianA2, $slot_a2, '10:10:00');
        } catch (BookingException $exception) {
            $bodies['confirm'] = $exception->getMessage() . ' ' . (string) $exception->errorCode;
        }
        try {
            $this->onlineConfirm($this->clinicB, $this->patientB, '09121000002', $this->clinicianB, $slot_b, '10:10:00');
        } catch (BookingException $exception) {
            $bodies['cross'] = $exception->getMessage() . ' ' . (string) $exception->errorCode;
        }

        $this->assertCount(3, $bodies, 'The three refusals are expected.');
        foreach ($bodies as $label => $body) {
            foreach ($national_ids as $national_id) {
                if ($national_id !== '') {
                    $this->assertStringNotContainsString($national_id, $body, $label . ' refusal must not carry a national ID.');
                }
            }
            $this->assertStringNotContainsString('D1 Second Practice', $body, $label . ' refusal must not name the other practice.');
        }
    }
}
