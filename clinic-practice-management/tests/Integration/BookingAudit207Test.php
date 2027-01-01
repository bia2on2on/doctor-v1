<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_UnitTestCase;

/**
 * CPMS-20261224-207 — booking audit claims B1..B5.
 *
 * Real-MySQL fixture on the WordPress test connection. Writes are injected
 * through the WP `query` filter (a real MySQL 1054), so no production code is
 * mocked and no assertion is relaxed. Time is controlled: a fixed decision
 * instant through set_decision_clock_for_tests() and fixed date strings derived
 * from that instant; the wall-clock hour of the run is not an input.
 */
final class BookingAudit207Test extends WP_UnitTestCase
{
    private const CLOCK = '2030-06-01 12:00:00';

    private const EXPIRES_AT = '2030-06-02 12:00:00.000';

    private int $clinicianId;

    private int $patientId;

    private int $patientUserId;

    private int $locationId;

    /** @var callable|null */
    private $fault = null;

    private bool $previousSuppression = false;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        App::settings()->set('booking.min_lead_hours', 2);
        App::settings()->set('booking.max_future_days', 60);
        App::settings()->set('booking.hold_ttl_sec', 600);
        App::settings()->set('booking.cancel_deadline_hours', 24);
        App::settings()->set('booking.reschedule_deadline_hours', 24);

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $this->locationId = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1',
                1
            )
        );
        self::assertGreaterThan(0, $this->locationId, 'a persisted primary Location is required');

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, is_active, created_at, updated_at)
                 VALUES (1, %s, 1, %s, %s)',
                'Dr 207',
                $now,
                $now
            )
        );
        $this->clinicianId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->clinicianId);

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, national_id, birth_date, status, created_at, updated_at)
                 VALUES (1, %s, "Audit", "Patient", %s, %s, "1990-01-01", "active", %s, %s)',
                'MR-207-0001',
                '09121110207',
                PatientTwoProofTestHelper::next_valid_national_id(),
                $now,
                $now
            )
        );
        $this->patientId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->patientId);

        $this->patientUserId = (int) wp_create_user('ba207_' . bin2hex(random_bytes(3)), 'pass-12345', 'ba207@test.local', ['role' => 'cpms_patient']);
        self::assertGreaterThan(0, $this->patientUserId);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patient_user_links
                     (clinic_id, patient_id, wp_user_id, mobile_at_link, is_primary, linked_at)
                 VALUES (1, %d, %d, %s, 1, %s)',
                $this->patientId,
                $this->patientUserId,
                '09121110207',
                $now
            )
        );
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            1,
            $this->patientId,
            ['mobile' => '09121110207', 'seed_session_scope' => true]
        );
    }

    protected function tearDown(): void
    {
        $this->restoreFault();
        App::bookingService()->set_decision_clock_for_tests(null);
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        parent::tearDown();
    }

    // ================= B1 =================

    public function testNonDuplicateHoldInsertFailureFailsRequestAndLeavesCapacityUntouched(): void
    {
        $slot = $this->makeSlot(3, '10:00:00');
        self::assertSame(0, $this->heldCount($slot['id']), 'fixture starts with no held capacity');

        $this->failWrites('cpms_slot_holds', 'insert');
        $thrown = null;
        try {
            App::bookingService()->hold($this->patientUserId, $this->clinicianId, $slot['date'], $slot['time']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $this->restoreFault();

        self::assertInstanceOf(
            \Throwable::class,
            $thrown,
            'a failed hold INSERT that is not the u_hold_active duplicate must fail the request'
        );
        self::assertSame(0, $this->heldCount($slot['id']), 'slot capacity must roll back with the failed hold');
        self::assertSame(0, $this->countRows('cpms_slot_holds'), 'no hold row may survive');
        self::assertSame(0, $this->auditCount('HOLD_CREATED'), 'no success audit may survive');

        $retry = App::bookingService()->hold($this->patientUserId, $this->clinicianId, $slot['date'], $slot['time']);
        self::assertNotEmpty($retry['hold_token'], 'authorized retry after the fault is removed succeeds');
        self::assertSame(1, $this->heldCount($slot['id']), 'positive control: a real hold claims capacity');
        self::assertSame(1, $this->auditCount('HOLD_CREATED'), 'positive control: a real hold writes HOLD_CREATED');
    }

    // ================= B2 =================

    public function testRescheduleZeroRowStatusWriteFailsAndLeavesOneActiveAppointment(): void
    {
        $old = $this->makeSlot(3, '11:00:00', 1, 0, 1);
        $new = $this->makeSlot(5, '12:00:00');
        $apptId = $this->makeAppointment($old);

        $this->failWrites('cpms_appointments', 'update');
        $thrown = null;
        try {
            App::bookingService()->reschedule(
                $this->patientUserId,
                $apptId,
                $this->clinicianId,
                $new['date'],
                $new['time'],
                $this->uuid()
            );
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $this->restoreFault();

        self::assertInstanceOf(\Throwable::class, $thrown, 'a zero-row updateStatus must fail the reschedule');
        $row = $this->appointmentRow($apptId);
        self::assertSame('confirmed', (string) $row['status'], 'the source appointment must stay confirmed');
        self::assertNull($row['rescheduled_to'], 'no reschedule link may survive');
        self::assertSame(1, $this->bookedCount($old['id']), 'the old slot keeps its booking');
        self::assertSame(0, $this->bookedCount($new['id']), 'the target slot must not stay consumed');
        self::assertSame(0, $this->appointmentsForSlot($new['id']), 'the replacement appointment must roll back');
        self::assertSame(1, $this->activeAppointmentCount(), 'the patient must not end with two active appointments');
        self::assertSame(0, $this->auditCount('APPOINTMENT_RESCHEDULED'), 'no success audit may survive');
    }

    public function testNoShowZeroRowStatusWriteFailsAndKeepsConfirmedStatus(): void
    {
        $slot = $this->makeSlot(-3, '13:00:00', 1, 0, 1);
        $apptId = $this->makeAppointment($slot);

        $this->failWrites('cpms_appointments', 'update');
        $thrown = null;
        try {
            App::bookingService()->markNoShowByStaff($this->patientUserId, $apptId, 'عدم حضور بیمار');
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $this->restoreFault();

        self::assertInstanceOf(\Throwable::class, $thrown, 'a zero-row updateStatus must fail the no-show');
        $row = $this->appointmentRow($apptId);
        self::assertSame('confirmed', (string) $row['status'], 'the appointment must keep its confirmed status');
        self::assertNull($row['no_show_at'], 'no no-show timestamp may survive');
        self::assertSame(1, $this->activeAppointmentCount(), 'the patient keeps one active appointment');
        self::assertSame(0, $this->auditCount('APPOINTMENT_NO_SHOW'), 'no success audit may survive');
    }

    // ================= B3 =================

    public function testConfirmRefusesHoldWhoseSlotStartHasPassedAndReleasesCapacity(): void
    {
        $this->pinClock();
        // Three days before the wall clock, so the hour of the run is irrelevant.
        $pastDate = gmdate('Y-m-d', time() - 3 * 86400);
        $slot = $this->makeSlotAt($pastDate, '09:00:00', 1, 1, 0);
        $hold = $this->makeHold($slot['id']);

        self::assertSame('active', $this->holdStatus($hold['id']), 'fixture hold must be active and unexpired');
        self::assertSame(1, $this->heldCount($slot['id']), 'fixture hold must hold one capacity unit');

        $denial = null;
        try {
            App::bookingService()->confirm($hold['token'], $this->patientUserId, null, $this->uuid());
        } catch (BookingException $e) {
            $denial = $e;
        }

        self::assertInstanceOf(BookingException::class, $denial, 'a hold on a started slot must be refused');
        self::assertSame(409, $denial->httpStatus, 'the refusal keeps the established policy status');
        self::assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $denial->getMessage(), 'the refusal message must be Persian');
        self::assertSame('released', $this->holdStatus($hold['id']), 'the denied hold must be released once');
        self::assertSame(0, $this->heldCount($slot['id']), 'held capacity must be returned once');
        self::assertSame(0, $this->bookedCount($slot['id']), 'a refused hold must not book capacity');
        self::assertSame(0, $this->appointmentsForSlot($slot['id']), 'a refused hold must create no appointment');
        self::assertSame(0, $this->auditCount('APPOINTMENT_CREATED'), 'no success audit may survive');
    }

    public function testConfirmPositiveControlFutureSlotStillConfirms(): void
    {
        $this->pinClock();
        $slot = $this->makeSlotAt('2030-06-10', '09:00:00', 1, 1, 0);
        $hold = $this->makeHold($slot['id']);

        $view = App::bookingService()->confirm($hold['token'], $this->patientUserId, null, $this->uuid());
        self::assertGreaterThan(0, (int) ($view['appointment_id'] ?? 0), 'a future slot must still confirm');
        self::assertSame('converted', $this->holdStatus($hold['id']));
        self::assertSame(1, $this->bookedCount($slot['id']));
        self::assertSame(0, $this->heldCount($slot['id']));
    }

    // ================= B4 =================

    /**
     * Contract test for B4 after the 209 owner decision. The manual T8
     * transition is a staff decision guarded by role, reason, machine state,
     * active-Visit and audit, plus the Location-local start boundary. A fixed
     * decision instant and fixed date strings keep the observations
     * independent of the wall-clock hour.
     */
    public function testManualNoShowBeforeStartIsRefusedWhileDueDecisionStaysGuarded(): void
    {
        $this->pinClock();
        $futureSlot   = $this->makeSlotAt('2030-06-03', '09:00:00', 1, 0, 1);
        $futureApptId = $this->makeAppointment($futureSlot);

        $refusal = null;
        try {
            App::bookingService()->markNoShowByStaff($this->patientUserId, $futureApptId, 'عدم حضور به تصمیم پذیرش');
        } catch (BookingException $e) {
            $refusal = $e;
        }
        self::assertInstanceOf(BookingException::class, $refusal, 'a future appointment must be refused before its start');
        self::assertSame('CLINIC_POLICY_VIOLATION', $refusal->errorCode, 'the established policy code');
        self::assertSame(409, $refusal->httpStatus, 'the established HTTP status');
        $futureRow = $this->appointmentRow($futureApptId);
        self::assertSame('confirmed', (string) $futureRow['status'], 'the refusal keeps the status');
        self::assertNull($futureRow['no_show_at'], 'the refusal writes no timestamp');
        self::assertSame(0, $this->auditCount('APPOINTMENT_NO_SHOW'), 'the refusal writes no audit row');

        // Fixture time moved into the past of the pinned decision instant, so
        // the original B4 assertions keep their subjects and messages.
        $slot   = $this->makeSlotAt('2030-05-31', '09:00:00', 1, 0, 1);
        $apptId = $this->makeAppointment($slot);

        $result = App::bookingService()->markNoShowByStaff($this->patientUserId, $apptId, 'عدم حضور به تصمیم پذیرش');
        self::assertSame('no_show', (string) $result['status'], 'an authorized manual decision still commits');
        $row = $this->appointmentRow($apptId);
        self::assertSame('no_show', (string) $row['status']);
        self::assertNotNull($row['no_show_at'], 'the manual decision stamps no_show_at');
        self::assertSame(1, $this->auditCount('APPOINTMENT_NO_SHOW'), 'the manual decision is audited');

        $repeat = null;
        try {
            App::bookingService()->markNoShowByStaff($this->patientUserId, $apptId, 'تکرار');
        } catch (BookingException $e) {
            $repeat = $e;
        }
        self::assertInstanceOf(BookingException::class, $repeat, 'the terminal state still refuses a repeat');
        self::assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $repeat->getMessage(), 'the refusal message is Persian');
    }

    // ================= B5 =================

    public function testConfirmKeyIsBoundToItsHoldAndTrueRetryStillReplays(): void
    {
        $this->pinClock();
        $firstSlot = $this->makeSlotAt('2030-06-10', '09:00:00', 1, 1, 0);
        $secondSlot = $this->makeSlotAt('2030-06-11', '09:00:00', 1, 1, 0);
        $firstHold = $this->makeHold($firstSlot['id']);
        $secondHold = $this->makeHold($secondSlot['id']);
        $key = $this->uuid();

        $first = App::bookingService()->confirm($firstHold['token'], $this->patientUserId, null, $key);
        $firstId = (int) ($first['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $firstId, 'the first hold must create an appointment');

        $second = App::bookingService()->confirm($secondHold['token'], $this->patientUserId, null, $key);
        $secondId = (int) ($second['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $secondId, 'the key must not replay on a different hold');
        self::assertNotSame($firstId, $secondId, 'a different hold must get its own appointment');
        self::assertSame(1, $this->appointmentsForSlot($secondSlot['id']), 'the second hold must convert');
        self::assertSame('converted', $this->holdStatus($secondHold['id']));

        $retry = App::bookingService()->confirm($firstHold['token'], $this->patientUserId, null, $key);
        self::assertSame($firstId, (int) ($retry['appointment_id'] ?? 0), 'a true retry of the same hold replays the first response');
        self::assertSame(2, $this->appointmentsCount(), 'the retry must not create a third appointment');
    }

    // ================= Fixture helpers =================

    /**
     * @return array{id: int, date: string, time: string}
     */
    private function makeSlot(int $dayOffset, string $time, int $capacity = 1, int $held = 0, int $booked = 0): array
    {
        return $this->makeSlotAt(gmdate('Y-m-d', time() + $dayOffset * 86400), $time, $capacity, $held, $booked);
    }

    /**
     * @return array{id: int, date: string, time: string}
     */
    private function makeSlotAt(string $date, string $time, int $capacity, int $held, int $booked): array
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                     (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
                 VALUES (1, %d, %d, %s, %s, 20, %d, %d, %d, 1, %s, %s)',
                $this->locationId,
                $this->clinicianId,
                $date,
                $time,
                $capacity,
                $booked,
                $held,
                $now,
                $now
            )
        );
        self::assertNotFalse($ok, 'fixture slot must persist: ' . $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return ['id' => $id, 'date' => $date, 'time' => $time];
    }

    /** @return array{id: int, token: string} */
    private function makeHold(int $slotId): array
    {
        global $wpdb;
        $token = 'tok-207-' . bin2hex(random_bytes(8));
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_slot_holds
                     (clinic_id, slot_id, holder_wp_user_id, holder_mobile, token, expires_at, status, created_at, patient_id)
                 VALUES (1, %d, %d, %s, %s, %s, "active", %s, %d)',
                $slotId,
                $this->patientUserId,
                '09121110207',
                $token,
                self::EXPIRES_AT,
                App::db()->nowUtcSql(),
                $this->patientId
            )
        );
        self::assertNotFalse($ok, 'fixture hold must persist: ' . $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return ['id' => $id, 'token' => $token];
    }

    /**
     * @param array{id: int, date: string, time: string} $slot
     */
    private function makeAppointment(array $slot): int
    {
        $now = App::db()->nowUtcSql();
        $endTime = (new \DateTimeImmutable($slot['date'] . ' ' . $slot['time'], new \DateTimeZone('UTC')))
            ->add(new \DateInterval('PT20M'))->format('H:i:s');
        $inserted = App::db()->insert('cpms_appointments', [
            'clinic_id'         => 1,
            'location_id'       => $this->locationId,
            'reference_code'    => 'AP-207-' . bin2hex(random_bytes(6)),
            'clinician_id'      => $this->clinicianId,
            'patient_id'        => $this->patientId,
            'slot_id'           => $slot['id'],
            'slot_date'         => $slot['date'],
            'slot_time'         => $slot['time'],
            'duration_min'      => 20,
            'slot_end_time'     => $endTime,
            'wp_user_id'        => $this->patientUserId,
            'status'            => 'confirmed',
            'is_walkin_express' => 0,
            'booked_at'         => $now,
            'confirmed_at'      => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ]);
        self::assertTrue($inserted, 'fixture appointment must persist: ' . App::db()->wpdb()->last_error);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function pinClock(): void
    {
        App::bookingService()->set_decision_clock_for_tests(
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::CLOCK, new \DateTimeZone('UTC'))
        );
    }

    /** Inject one real MySQL 1054 into the given table's INSERT or UPDATE. */
    private function failWrites(string $table, string $kind): void
    {
        global $wpdb;
        self::assertNull($this->fault, 'one injected fault at a time');
        $name = $wpdb->prefix . $table;
        $fault = static function ($query) use ($name, $kind) {
            $sql = (string) $query;
            $verb = $kind === 'insert' ? 'INSERT\s+INTO' : 'UPDATE';
            if (preg_match('/\A\s*' . $verb . '\s+(\S+)/i', $sql, $m) === 1 && str_contains($m[1], $name)) {
                return $kind === 'insert'
                    ? 'INSERT INTO ' . $m[1] . ' (`cpms_fault_injection_no_such_column`) VALUES (1)'
                    : 'UPDATE ' . $m[1] . ' SET `cpms_fault_injection_no_such_column` = 1 WHERE 1 = 0';
            }

            return $query;
        };
        $this->previousSuppression = (bool) $wpdb->suppress_errors(true);
        add_filter('query', $fault, 5);
        $this->fault = $fault;
    }

    private function restoreFault(): void
    {
        if ($this->fault === null) {
            return;
        }
        remove_filter('query', $this->fault, 5);
        $this->fault = null;
        global $wpdb;
        $wpdb->suppress_errors($this->previousSuppression);
        $wpdb->last_error = '';
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function heldCount(int $slotId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$slotId]
        );
    }

    private function bookedCount(int $slotId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT booked_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$slotId]
        );
    }

    private function countRows(string $table): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table($table));
    }

    private function appointmentsForSlot(int $slotId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_appointments') . ' WHERE slot_id = %d',
            [$slotId]
        );
    }

    private function appointmentsCount(): int
    {
        return $this->countRows('cpms_appointments');
    }

    private function activeAppointmentCount(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_appointments')
            . ' WHERE patient_id = %d AND status IN (%s, %s)',
            [$this->patientId, 'pending', 'confirmed']
        );
    }

    /** @return array<string, mixed> */
    private function appointmentRow(int $appointmentId): array
    {
        $row = App::db()->fetchRow(
            'SELECT status, rescheduled_to, no_show_at FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$appointmentId]
        );
        self::assertIsArray($row);

        return $row;
    }

    private function holdStatus(int $holdId): string
    {
        return (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_slot_holds') . ' WHERE id = %d',
            [$holdId]
        );
    }

    private function auditCount(string $action): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s',
            [$action]
        );
    }
}
