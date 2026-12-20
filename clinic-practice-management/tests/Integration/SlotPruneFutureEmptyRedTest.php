<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\ScheduleRepository;
use ClinicCore\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_UnitTestCase;

/**
 * Defect 1 — «پاک‌سازیِ Slotهای خالیِ آینده» نباید با `fk_appt_slot` شکست بخورد
 * و ردیف‌های بازمانده نباید «باز» باقی بمانند.
 *
 * CONTRACT UNDER TEST
 *  1. `ScheduleRepository::deleteFutureEmptySlots()` ردیفِ خالیِ آینده‌ای که هنوز
 *     یک ردیف `cpms_appointments` به آن اشاره می‌کند را حذف نمی‌کند و ردیف‌های
 *     آزادِ همان cohort را حذف می‌کند؛ یعنی DELETE به‌خاطر FK به‌طورِ کلی شکست
 *     نمی‌خورد و شمارشِ برگشتی گویاست (رفتار امروز: یک خطای FK کلِ DELETE را
 *     باطل می‌کند، تابع 0 برمی‌گرداند و هیچ ردیفی هم حذف نمی‌شود).
 *  2. `ScheduleService::regenerate()` (مسیر واقعی `update()` + Job واقعی
 *     `slots.generate`) ردیفِ خالیِ بازِ آینده‌ای که پس از پاک‌سازی باقی می‌ماند و
 *     ساعتش در شبکهٔ تولیدِ برنامهٔ ذخیره‌شده نیست را می‌بندد (`is_open = 0`) تا
 *     نوبتِ ناموجود به‌عنوان ساعتِ آزاد عرضه نشود.
 *  3. رگرسیون: ردیف‌هایی که رزرو/Hold دارند نه حذف می‌شوند و نه بسته.
 *
 * FIXTURE RULES (same shape as Phase6ScheduleExceptionLocationTest /
 * ScheduleSlotOpenStateC1RedTest): dynamic Organization + dynamic
 * Clinic/Location ids, durable memberships through the production primitive,
 * the trusted Clinic through an explicit ClinicScope, and material fixture
 * insertions asserted so a fixture failure reads as class D.
 */
final class SlotPruneFutureEmptyRedTest extends WP_UnitTestCase
{
    /** Location/clinic timezone used by the fixtures of this suite. */
    private const TZ = 'Asia/Tehran';

    private int $orgId = 0;

    private int $clinicId = 0;

    private int $locationId = 0;

    private int $clinicianId = 0;

    private int $managerId = 0;

    private int $patientId = 0;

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
        $this->locationId = $this->createLocation($this->clinicId, 1);

        $doctorUserId = $this->makeUser('sp_m5_doctor', 'cpms_doctor');
        $this->clinicianId = $this->insertClinician($this->clinicId, $doctorUserId);
        self::assertGreaterThan(0, cpms_test_seed_membership($doctorUserId, $this->clinicId, 'cpms_doctor'), 'precondition: the professional participates durably in the Clinic');

        $this->managerId = $this->makeUser('sp_m5_manager', 'cpms_manager');
        self::assertGreaterThan(0, cpms_test_seed_membership($this->managerId, $this->clinicId, 'cpms_manager'), 'precondition: the manager membership');

        $this->patientId = $this->insertPatient($this->clinicId);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        $this->purgeRows();
        parent::tearDown();
    }

    // ==================================================================
    // T1 — the prune itself must survive `fk_appt_slot`.
    // ==================================================================

    public function testT1PruneSkipsRowsStillReferencedByAnAppointment(): void
    {
        $date = $this->localDate('+2 days');

        $free = $this->insertSlot($this->clinicId, $this->locationId, $date, '10:00:00');
        $referenced = $this->insertSlot($this->clinicId, $this->locationId, $date, '10:30:00');
        $appointmentId = $this->insertAppointment($this->clinicId, $this->locationId, $referenced, $date, '10:30:00');
        self::assertGreaterThan(0, $appointmentId, 'precondition: the appointment row referencing the slot exists');

        $repository = new ScheduleRepository(App::db());
        $deleted = $repository->deleteFutureEmptySlots($this->clinicianId, $this->clinicId, $this->locationId, $this->localDate('+0 days'));

        self::assertSame(
            1,
            $deleted,
            'T1 DEFECT: the prune must delete the free future row and skip the appointment-referencing one. '
            . 'With no appointment predicate the DELETE violates fk_appt_slot as a whole, so nothing is deleted and the call answers 0.'
        );
        self::assertNull($this->slotRow($free), 'T1: the genuinely free future row is pruned');
        self::assertNotNull($this->slotRow($referenced), 'T1: a row still referenced by an appointment survives the prune');
        self::assertSame(1, (int) ($this->slotRow($referenced)['is_open'] ?? -1), 'T1: the surviving referenced row is not closed by the prune itself');
    }

    // ==================================================================
    // T2 — regeneration closes empty future rows whose start the saved
    //      schedule no longer produces. REAL path: ScheduleService::update()
    //      (which calls regenerate()) + the slots.generate job.
    // ==================================================================

    public function testT2RegenerateClosesRemainingEmptyRowsOutsideTheNewGrid(): void
    {
        $date = $this->localDate('+1 day');
        $dow = self::iranianDow($date);

        $scheduleId = $this->insertScheduleRowRaw($this->clinicId, $this->locationId, $dow, '09:00:00', '10:30:00', 30);
        self::assertGreaterThan(0, $scheduleId, 'precondition: the schedule row of that weekday exists');

        $this->sweep();
        $before = $this->slotsOfDay($this->clinicId, $this->locationId, $date);
        self::assertSame(['09:00', '09:30', '10:00'], $this->slotTimesOf($before), 'precondition: the real generator produced the 30-minute grid of the shift');
        $orphanId = (int) ($before[2]['id'] ?? 0);
        self::assertGreaterThan(0, $orphanId, 'precondition: the 10:00 row id');

        $appointmentId = $this->insertAppointment($this->clinicId, $this->locationId, $orphanId, $date, '10:00:00');
        self::assertGreaterThan(0, $appointmentId, 'precondition: a historical appointment still references the 10:00 row');

        // The shift is shortened to 09:00–09:30: the saved schedule now produces
        // only the 09:00 start, so the 10:00 start no longer exists.
        $this->withScope($this->clinicId, fn (): array => App::scheduleService()->update($this->managerId, $scheduleId, ['end_time' => '09:30:00']));
        $this->sweep();

        $after = $this->slotsOfDay($this->clinicId, $this->locationId, $date);
        $byTime = array_column($after, 'is_open', 'slot_time');

        self::assertArrayNotHasKey('09:30:00', $byTime, 'T2: the empty 09:30 row of the old grid is recycled away');
        self::assertArrayHasKey('10:00:00', $byTime, 'T2: the appointment-referencing row survives (fk_appt_slot)');
        self::assertSame(
            0,
            (int) $byTime['10:00:00'],
            'T2 DEFECT: an empty future row whose start the saved schedule no longer produces stays open (is_open = 1) and keeps being offered as a free slot'
        );
        self::assertSame(1, (int) ($byTime['09:00:00'] ?? -1), 'T2: the produced 09:00 row stays open');
    }

    // ==================================================================
    // T3 — regression guard: booked and held rows are neither deleted nor
    //      closed by regeneration, whatever the shift does.
    // ==================================================================

    public function testT3RegenerationLeavesBookedAndHeldRowsOpen(): void
    {
        $date = $this->localDate('+2 days');
        $dow = self::iranianDow($date);

        $scheduleId = $this->insertScheduleRowRaw($this->clinicId, $this->locationId, $dow, '11:00:00', '12:00:00', 30);
        self::assertGreaterThan(0, $scheduleId, 'precondition: the schedule row of that weekday exists');

        $this->sweep();
        $rows = $this->slotsOfDay($this->clinicId, $this->locationId, $date);
        self::assertSame(['11:00', '11:30'], $this->slotTimesOf($rows), 'precondition: the generator produced the grid');

        $bookedId = (int) $rows[0]['id'];
        $heldId = (int) $rows[1]['id'];
        $this->setSlotCounters($bookedId, 1, 0);
        $this->setSlotCounters($heldId, 0, 1);
        $this->insertAppointment($this->clinicId, $this->locationId, $bookedId, $date, '11:00:00', 'confirmed');

        $this->withScope($this->clinicId, fn (): array => App::scheduleService()->update($this->managerId, $scheduleId, ['end_time' => '11:30:00']));
        $this->sweep();

        $booked = $this->slotRow($bookedId);
        $held = $this->slotRow($heldId);
        self::assertNotNull($booked, 'T3: the booked row remains present after regeneration');
        self::assertSame(1, (int) ($booked['is_open'] ?? -1), 'T3: the booked row keeps is_open = 1');
        self::assertSame(1, (int) ($booked['booked_count'] ?? -1), 'T3: the booked row keeps its reservation snapshot');
        self::assertNotNull($held, 'T3: the held row remains present after regeneration');
        self::assertSame(1, (int) ($held['held_count'] ?? -1), 'T3: the held row keeps its hold');
    }

    // ==================================================================
    // Helpers — clock / scope / real operational path
    // ==================================================================

    private function localDate(string $offset): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(self::TZ))
            ->modify($offset)
            ->format('Y-m-d');
    }

    /** Gregorian date → Iranian weekday (0=شنبه … 6=جمعه), same mapping as the handler. */
    private static function iranianDow(string $ymd): int
    {
        $map = [0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 0];
        $weekday = (int) (new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone(self::TZ)))->format('w');

        return $map[$weekday];
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withScope(int $clinicId, callable $fn)
    {
        $previous = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic($clinicId));
        try {
            return $fn();
        } finally {
            App::replaceExplicitScope($previous);
        }
    }

    /** REAL production operational path: enqueue → runTick → dispatcher → SlotsGenerateHandler. */
    private function sweep(): void
    {
        $jobId = App::jobs()->enqueue('slots.generate', [], new DateTimeImmutable('now', new DateTimeZone('UTC')), 3, 3);
        self::assertGreaterThan(0, $jobId, 'precondition: slots.generate enqueued');
        App::runTick(20);

        $job = App::db()->fetchRow(
            'SELECT status, last_error FROM ' . App::db()->table('cpms_jobs') . ' WHERE id = %d',
            [$jobId]
        );
        self::assertSame(
            'success',
            (string) ($job['status'] ?? ''),
            'PRECONDITION (M-2 wiring): slots.generate must complete through the real production path. last_error=' . (string) ($job['last_error'] ?? '')
        );
    }

    // ==================================================================
    // Helpers — data
    // ==================================================================

    private function insertSlot(int $clinicId, int $locationId, string $date, string $time, int $booked = 0, int $held = 0, int $isOpen = 1): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $res = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                 (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity,
                  booked_count, held_count, is_open, generated_from, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %s, 30, 1, %d, %d, %d, "manual", %s, %s)', // phpcs:ignore
            $clinicId,
            $locationId,
            $this->clinicianId,
            $date,
            $time,
            $booked,
            $held,
            $isOpen,
            $now,
            $now
        ));
        self::assertNotFalse($res, 'precondition: slot row inserted (' . $wpdb->last_error . ')');
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: slot row id (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertAppointment(int $clinicId, int $locationId, int $slotId, string $date, string $time, string $status = 'cancelled_by_staff'): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $end = (new DateTimeImmutable($date . ' ' . $time, new DateTimeZone(self::TZ)))->modify('+30 minutes')->format('H:i:s');
        $res = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_appointments
                 (clinic_id, location_id, reference_code, patient_id, clinician_id, slot_id, slot_date, slot_time,
                  duration_min, slot_end_time, status, is_walkin_express, confirmed_at, created_at, updated_at)
             VALUES (%d, %d, %s, %d, %d, %d, %s, %s, 30, %s, %s, 0, %s, %s, %s)', // phpcs:ignore
            $clinicId,
            $locationId,
            'SP-' . bin2hex(random_bytes(5)),
            $this->patientId,
            $this->clinicianId,
            $slotId,
            $date,
            $time,
            $end,
            $status,
            $now,
            $now,
            $now
        ));
        self::assertNotFalse($res, 'precondition: appointment row inserted (' . $wpdb->last_error . ')');

        return (int) $wpdb->insert_id;
    }

    private function insertScheduleRowRaw(int $clinicId, int $locationId, int $dayOfWeek, string $startTime, string $endTime, int $durationMin): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $res = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule
                 (clinic_id, location_id, clinician_id, day_of_week, start_time, end_time,
                  appointment_duration_min, slot_capacity, is_active, created_at, updated_at)
             VALUES (%d, %d, %d, %d, %s, %s, %d, 1, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            $locationId,
            $this->clinicianId,
            $dayOfWeek,
            $startTime,
            $endTime,
            $durationMin,
            $now,
            $now
        ));
        self::assertNotFalse($res, 'precondition: schedule row inserted (' . $wpdb->last_error . ')');

        return (int) $wpdb->insert_id;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function slotRow(int $id): ?array
    {
        return App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [$id]
        );
    }

    private function setSlotCounters(int $id, int $booked, int $held): void
    {
        global $wpdb;
        $res = $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_schedule_slots SET booked_count = %d, held_count = %d WHERE id = %d', // phpcs:ignore
            $booked,
            $held,
            $id
        ));
        self::assertSame(1, (int) $res, 'precondition: counters updated (' . $wpdb->last_error . ')');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function slotsOfDay(int $clinicId, int $locationId, string $date): array
    {
        $rows = App::db()->fetchAll(
            'SELECT id, slot_date, slot_time, booked_count, held_count, is_open FROM ' . App::db()->table('cpms_schedule_slots')
            . ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s ORDER BY slot_time ASC',
            [$clinicId, $locationId, $this->clinicianId, $date]
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function slotTimesOf(array $rows): array
    {
        return array_map(static fn (array $r): string => substr((string) $r['slot_time'], 0, 5), $rows);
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
            'SP M5 Org ' . $unique,
            'sp-m5-org-' . $unique,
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
            'SP M5 Clinic ' . $unique,
            'sp-m5-clinic-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id, 'precondition: the Clinic id is dynamic');

        return $id;
    }

    private function createLocation(int $clinicId, int $isPrimary): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                 (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            'SP M5 Loc ' . $unique,
            'sp-m5-loc-' . $unique,
            self::TZ,
            $isPrimary,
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
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@sp-m5.test');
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
            'Dr SP M5',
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
            'MR-SPM5-' . bin2hex(random_bytes(4)),
            'SP',
            'Patient',
            '0912' . random_int(1000000, 9999999),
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
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_schedule_exceptions t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_schedule t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE mc FROM ' . $wpdb->prefix . 'cpms_membership_capabilities mc
                      JOIN ' . $wpdb->prefix . 'cpms_clinic_memberships m ON m.id = mc.membership_id
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE m FROM ' . $wpdb->prefix . 'cpms_clinic_memberships m
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinician_locations t
                      WHERE t.location_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . '))'); // phpcs:ignore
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
