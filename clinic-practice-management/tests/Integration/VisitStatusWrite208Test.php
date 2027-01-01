<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * CPMS-20261224-208 S2 — appointment status writes inside VisitService.
 *
 * The three status-changing updateStatus() calls are driven on the real
 * service through reflection (private helpers), inside the same
 * CpmsDb::transactional() boundary their callers use. A real MySQL 1054 is
 * injected with the WP `query` filter, so updateStatus() reports zero rows in
 * soft mode and the enclosing operation must fail and roll back.
 */
final class VisitStatusWrite208Test extends WP_UnitTestCase
{
    private int $location_id = 0;

    private int $clinician_id = 0;

    private int $patient_id = 0;

    /** @var callable|null */
    private $fault = null;

    private bool $previous_suppression = false;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        App::replaceExplicitScope(ClinicScope::forClinic(1));

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $this->location_id = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1',
            1
        ));
        self::assertGreaterThan(0, $this->location_id, 'a persisted primary Location is required');

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, is_active, created_at, updated_at)
             VALUES (1, %s, 1, %s, %s)',
            'Dr 208 ' . bin2hex(random_bytes(3)),
            $now,
            $now
        ));
        $this->clinician_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->clinician_id, 'fixture clinician must persist: ' . $wpdb->last_error);

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
             VALUES (1, %s, %s, %s, %s, %s, %s, %s)',
            'MR-208-' . bin2hex(random_bytes(4)),
            'Visit',
            'Status',
            '0912' . (string) random_int(100000000, 999999999),
            'active',
            $now,
            $now
        ));
        $this->patient_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->patient_id, 'fixture patient must persist: ' . $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        $this->restore_fault();
        App::resetScope();
        parent::tearDown();
    }

    /** Line ~2103: pending -> confirmed on check-in. */
    public function testConfirmAppointmentZeroRowWriteFailsAndRollsBack(): void
    {
        $id = $this->make_appointment('pending');
        $appt = $this->appointment($id);
        self::assertSame('pending', $appt['status']);

        $this->fail_appointment_updates();
        $this->assert_operation_fails('confirmAppointment', [$appt, App::db()->nowUtcSql(), 1]);

        self::assertSame('pending', $this->appointment($id)['status'], 'status write rolled back');
        self::assertNull($this->appointment($id)['confirmed_at']);
        self::assertSame(0, $this->action_count('APPOINTMENT_CONFIRMED'), 'no unpaired audit row');

        $this->restore_fault();
        $this->run_in_transaction('confirmAppointment', [$this->appointment($id), App::db()->nowUtcSql(), 1]);
        self::assertSame('confirmed', $this->appointment($id)['status']);
        self::assertSame(1, $this->action_count('APPOINTMENT_CONFIRMED'));
    }

    /** Line ~2135: CONFIRMED -> no_show in the retained (R4-inert) sweep helper. */
    public function testNoShowZeroRowWriteFailsAndRollsBack(): void
    {
        $id = $this->make_appointment('confirmed');
        $appt = $this->appointment($id);

        $this->fail_appointment_updates();
        $this->assert_operation_fails('markAppointmentNoShow', [$appt, App::db()->nowUtcSql(), null]);

        self::assertSame('confirmed', $this->appointment($id)['status'], 'status write rolled back');
        self::assertSame(0, $this->action_count('APPOINTMENT_NO_SHOW'), 'no unpaired audit row');

        $this->restore_fault();
        $this->run_in_transaction('markAppointmentNoShow', [$this->appointment($id), App::db()->nowUtcSql(), null]);
        self::assertSame('no_show', $this->appointment($id)['status']);
        self::assertSame(1, $this->action_count('APPOINTMENT_NO_SHOW'));
    }

    /** Line ~2163: CONFIRMED -> completed when the referenced Visit checks out. */
    public function testCompleteReferencedZeroRowWriteFailsAndRollsBack(): void
    {
        $id = $this->make_appointment('confirmed');

        $this->fail_appointment_updates();
        $this->assert_operation_fails('completeReferencedAppointment', [$id, 1]);

        self::assertSame('confirmed', $this->appointment($id)['status'], 'status write rolled back');
        self::assertSame(0, $this->action_count('APPOINTMENT_COMPLETED'), 'no unpaired audit row');

        $this->restore_fault();
        $this->run_in_transaction('completeReferencedAppointment', [$id, 1]);
        self::assertSame('completed', $this->appointment($id)['status']);
        self::assertSame(1, $this->action_count('APPOINTMENT_COMPLETED'));
    }

    /**
     * Legitimate zero-row witness: a terminal appointment only clears its
     * active_visit_id pointer; with NULL already stored, that cleanup UPDATE
     * affects zero rows and the operation still returns without an audit row.
     * This branch is not a status transition and is not guarded.
     */
    public function testTerminalAppointmentCleanupWithoutStatusChangeStaysAllowed(): void
    {
        $id = $this->make_appointment('no_show');

        $this->run_in_transaction('completeReferencedAppointment', [$id, 1]);

        self::assertSame('no_show', $this->appointment($id)['status']);
        self::assertSame(0, $this->action_count('APPOINTMENT_COMPLETED'));
    }

    /** @return array<string, mixed> */
    private function appointment(int $id): array
    {
        $row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$id]
        );
        self::assertIsArray($row);

        return $row;
    }

    private function make_appointment(string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $date = gmdate('Y-m-d', time() + 3 * 86400);
        $time = '10:00:00';
        $end = (new \DateTimeImmutable($date . ' ' . $time, new \DateTimeZone('UTC')))
            ->add(new \DateInterval('PT20M'))->format('H:i:s');
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                 (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
             VALUES (1, %d, %d, %s, %s, 20, 1, 0, 0, 1, %s, %s)',
            $this->location_id,
            $this->clinician_id,
            $date,
            $time,
            $now,
            $now
        ));
        $slot_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $slot_id, 'fixture slot must persist: ' . $wpdb->last_error);

        $inserted = App::db()->insert('cpms_appointments', [
            'clinic_id' => 1,
            'location_id' => $this->location_id,
            'reference_code' => 'AP-208-' . bin2hex(random_bytes(6)),
            'clinician_id' => $this->clinician_id,
            'patient_id' => $this->patient_id,
            'slot_id' => $slot_id,
            'slot_date' => $date,
            'slot_time' => $time,
            'duration_min' => 20,
            'slot_end_time' => $end,
            'status' => $status,
            'is_walkin_express' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertTrue($inserted, 'fixture appointment must persist: ' . App::db()->wpdb()->last_error);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function action_count(string $action): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s',
            [$action]
        );
    }

    /** @param array<int, mixed> $args */
    private function invoke(string $method, array $args): void
    {
        $service = App::visitService();
        (new \ReflectionMethod($service, $method))->invokeArgs($service, $args);
    }

    /** @param array<int, mixed> $args */
    private function run_in_transaction(string $method, array $args): void
    {
        App::db()->transactional(function () use ($method, $args): void {
            $this->invoke($method, $args);
        });
    }

    /** @param array<int, mixed> $args */
    private function assert_operation_fails(string $method, array $args): void
    {
        $failed = false;
        try {
            $this->run_in_transaction($method, $args);
        } catch (\RuntimeException $e) {
            $failed = true;
        }
        self::assertTrue($failed, 'a zero-row status write must fail the operation');
    }

    /** One real MySQL 1054 on UPDATE wp_cpms_appointments; soft mode returns 0. */
    private function fail_appointment_updates(): void
    {
        global $wpdb;
        self::assertNull($this->fault, 'one injected fault at a time');
        $name = $wpdb->prefix . 'cpms_appointments';
        $fault = static function ($query) use ($name) {
            $sql = (string) $query;
            if (preg_match('/\A\s*UPDATE\s+(\S+)/i', $sql, $m) === 1 && str_contains($m[1], $name)) {
                return 'UPDATE ' . $m[1] . ' SET `cpms_208_fault_no_such_column` = 1 WHERE 1 = 0';
            }

            return $query;
        };
        $this->previous_suppression = (bool) $wpdb->suppress_errors(true);
        add_filter('query', $fault, 5);
        $this->fault = $fault;
    }

    private function restore_fault(): void
    {
        if ($this->fault === null) {
            return;
        }
        remove_filter('query', $this->fault, 5);
        $this->fault = null;
        global $wpdb;
        $wpdb->suppress_errors($this->previous_suppression);
        $wpdb->last_error = '';
    }
}
