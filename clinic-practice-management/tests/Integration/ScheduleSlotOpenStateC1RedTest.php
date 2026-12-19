<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Booking\SlotOpenStateService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\LocationRepository;
use ClinicCore\Infrastructure\Repository\ScheduleRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use ClinicCore\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use WP_UnitTestCase;

/**
 * C1 — «باز/بسته کردن Slotهای آزادِ یک روز» (فقط سمت داده).
 *
 * CONTRACT UNDER TEST
 *  1. `list_day()` یک روز از یک Location را با وضعیت هر ردیف برمی‌گرداند
 *     (free / booked / held / closed / past) و ردیفِ بسته را تا زمانی که
 *     برنامهٔ آن روز + استثناها همان ساعت را تولید می‌کنند نشان می‌دهد.
 *  2. `close()` یک UPDATE شرطیِ تک‌ردیفی می‌زند که tenant (clinic, location,
 *     clinician) و «خالی و باز بودن» را در WHERE دارد؛ ردیفی که بین خواندن و
 *     نوشتن رزرو/Hold گرفته refuse می‌شود، نه بسته.
 *  3. `reopen()` همان شکل را برمی‌گرداند و کدهای not_found / already_open /
 *     past / not_in_schedule را گزارش می‌کند.
 *  4. ورودیِ بد (بیش از ۱۰۰ شناسه، فهرست خالی، شناسهٔ غیرعددی، تاریخ بدشکل)
 *     InvalidArgumentException می‌دهد و چیزی نمی‌نویسد.
 *  5. هر فراخوانیِ close/reopen دقیقاً یک رخداد Audit دارد (actor، شناسه‌ها،
 *     تاریخ) و داده‌ی شخصی در آن نیست.
 *  6. B2 — ردیفِ بسته در بازتولید (deleteFutureEmptySlots + Job واقعی
 *     slots.generate) زنده می‌ماند و ردیفِ بازِ خالی همچنان بازتولید می‌شود.
 *  7. B3 — استثنای holiday/leave/blocked با تاریخِ «امروزِ محلیِ Location» در
 *     همان تراکنشِ createException ردیف‌های خالیِ بعد از «اکنون» را می‌بندد؛
 *     open_override و تاریخِ دیگر چیزی نمی‌بندند؛ حذفِ استثنا چیزی باز نمی‌کند.
 *
 * FIXTURE RULES (same shape as Phase6ScheduleExceptionLocationTest): dynamic
 * Organization + dynamic Clinic/Location ids, durable memberships through the
 * production primitive, the trusted Clinic through an explicit ClinicScope, and
 * material fixture insertions asserted so a fixture failure reads as class D.
 */
final class ScheduleSlotOpenStateC1RedTest extends WP_UnitTestCase
{
    /** Location/clinic timezone used by the fixtures of this suite. */
    private const TZ = 'Asia/Tehran';

    /** Slot-generation horizon (offsets 1..7 from the Location-local today). */
    private const HORIZON = 7;

    private int $orgId = 0;

    /** Trusted Clinic. */
    private int $clinicA = 0;

    /** Foreign Clinic. */
    private int $clinicB = 0;

    /** A's primary ACTIVE Location. */
    private int $locA1 = 0;

    /** A's secondary ACTIVE Location. */
    private int $locA2 = 0;

    /** B's primary ACTIVE Location (foreign to the trusted Clinic A). */
    private int $locB1 = 0;

    private int $professionalUserId = 0;

    private int $clinicianId = 0;

    /** Staff actors with the already-required Phase 3 permission. */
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

        self::assertContains(self::TZ, timezone_identifiers_list(), 'ENVIRONMENT precondition: the PHP timezone database provides ' . self::TZ);

        $this->orgId = $this->createOrganization();
        $this->clinicA = $this->createClinic('A');
        $this->clinicB = $this->createClinic('B');
        $this->locA1 = $this->createLocation($this->clinicA, 1, 'A1');
        $this->locA2 = $this->createLocation($this->clinicA, 0, 'A2');
        $this->locB1 = $this->createLocation($this->clinicB, 1, 'B1');

        $this->professionalUserId = $this->makeUser('c1s_prof', RolesAndCapabilities::ROLE_DOCTOR);
        $this->clinicianId = $this->insertClinician($this->clinicA, $this->professionalUserId, 'Dr C1 Professional');
        self::assertGreaterThan(0, cpms_test_seed_membership($this->professionalUserId, $this->clinicA, RolesAndCapabilities::ROLE_DOCTOR));
        self::assertGreaterThan(0, cpms_test_seed_membership($this->professionalUserId, $this->clinicB, RolesAndCapabilities::ROLE_DOCTOR));

        $this->managerAId = $this->makeUser('c1s_mgr_a', RolesAndCapabilities::ROLE_MANAGER);
        self::assertGreaterThan(0, cpms_test_seed_membership($this->managerAId, $this->clinicA, RolesAndCapabilities::ROLE_MANAGER));
        $this->managerBId = $this->makeUser('c1s_mgr_b', RolesAndCapabilities::ROLE_MANAGER);
        self::assertGreaterThan(0, cpms_test_seed_membership($this->managerBId, $this->clinicB, RolesAndCapabilities::ROLE_MANAGER));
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
    // T1 — closing an empty future row withdraws it from the public
    //      availability path.
    // ==================================================================

    public function testT1CloseEmptyFutureRowWithdrawsItFromAvailability(): void
    {
        $date = $this->localDate('+1 day');
        $first = $this->insertSlot($this->clinicA, $this->locA1, $date, '09:00:00');
        $second = $this->insertSlot($this->clinicA, $this->locA1, $date, '09:30:00');

        self::assertSame(['09:00', '09:30'], $this->availabilityTimes($this->clinicA, $this->locA1, $date), 'precondition: both rows are offered before the call');

        $result = $this->service()->close($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$first, $second]);

        self::assertSame([$first, $second], $result['closed'], 'T1: both empty rows are reported closed');
        self::assertSame([], $result['refused'], 'T1: no refusal for two empty open rows');
        self::assertSame(0, (int) ($this->slotRow($first)['is_open'] ?? -1), 'T1: the durable is_open flag of the first row is 0');
        self::assertSame(0, (int) ($this->slotRow($second)['is_open'] ?? -1), 'T1: the durable is_open flag of the second row is 0');
        self::assertSame([], $this->availabilityTimes($this->clinicA, $this->locA1, $date), 'T1: a closed row is no longer offered by the availability path');
    }

    // ==================================================================
    // T2 — refusals: booked, held, already closed, foreign tenant.
    // ==================================================================

    public function testT2CloseRefusesBookedHeldClosedAndForeignRows(): void
    {
        $date = $this->localDate('+1 day');

        $booked = $this->insertSlot($this->clinicA, $this->locA1, $date, '10:00:00', 1, 0);
        $held = $this->insertSlot($this->clinicA, $this->locA1, $date, '10:30:00', 0, 1);
        $closed = $this->insertSlot($this->clinicA, $this->locA1, $date, '11:00:00', 0, 0, 0);
        $otherLocation = $this->insertSlot($this->clinicA, $this->locA2, $date, '11:30:00');
        $otherClinic = $this->insertSlot($this->clinicB, $this->locB1, $date, '12:00:00');
        $absent = 900000000;

        $result = $this->service()->close(
            $this->clinicA,
            $this->locA1,
            $this->clinicianId,
            $this->managerAId,
            [$booked, $held, $closed, $otherLocation, $otherClinic, $absent]
        );

        self::assertSame([], $result['closed'], 'T2: nothing is closed when the ids of the call are refused');
        self::assertSame('has_booking', $result['refused'][$booked] ?? null, 'T2: a row that carries a booking is refused with has_booking');
        self::assertSame('has_hold', $result['refused'][$held] ?? null, 'T2: a row that carries a hold is refused with has_hold');
        self::assertSame('already_closed', $result['refused'][$closed] ?? null, 'T2: a row whose is_open flag is already 0 is refused with already_closed');
        self::assertSame('not_found', $result['refused'][$otherLocation] ?? null, 'T2: a row of another Location of the same Clinic is not reachable from this call');
        self::assertSame('not_found', $result['refused'][$otherClinic] ?? null, 'T2: a row of another Clinic is not reachable from this call');
        self::assertSame('not_found', $result['refused'][$absent] ?? null, 'T2: an absent id is refused with not_found');
        self::assertSame(1, (int) ($this->slotRow($booked)['is_open'] ?? -1), 'T2: the booked row keeps is_open = 1');
        self::assertSame(1, (int) ($this->slotRow($held)['is_open'] ?? -1), 'T2: the held row keeps is_open = 1');
        self::assertSame(1, (int) ($this->slotRow($otherLocation)['is_open'] ?? -1), 'T2: the other Location row keeps is_open = 1');
    }

    // ==================================================================
    // T3 — the UPDATE is conditional: a row that gained a booking between
    //      the read and the write is refused, not closed.
    // ==================================================================

    public function testT3CloseIsConditionalWhenTheRowGainsABookingAfterTheRead(): void
    {
        $date = $this->localDate('+1 day');
        $slotId = $this->insertSlot($this->clinicA, $this->locA1, $date, '13:00:00');

        self::assertSame(0, (int) ($this->slotRow($slotId)['booked_count'] ?? -1), 'precondition: the row starts empty');

        // The concurrent writer wins the race: the row is booked after the
        // decision to close it was taken and before the UPDATE.
        $this->setSlotCounters($slotId, 1, 0);

        // The repository write is conditional on the counters it read: with
        // booked_count = 1 the UPDATE matches no row and answers 0.
        $repository = new SlotRepository(App::db());
        $affected = $repository->close_if_empty($slotId, $this->clinicA, $this->locA1, $this->clinicianId);

        self::assertSame(0, $affected, 'T3: close_if_empty answers 0 when booked_count became 1 after the open row was read');
        self::assertSame(1, (int) ($this->slotRow($slotId)['is_open'] ?? -1), 'T3: the conditional UPDATE leaves is_open = 1');

        $result = $this->service()->close($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$slotId]);

        self::assertSame([], $result['closed'], 'T3: the row is not reported closed');
        self::assertSame('has_booking', $result['refused'][$slotId] ?? null, 'T3: the refusal names the reason the UPDATE did not match');
        self::assertSame(1, (int) ($this->slotRow($slotId)['is_open'] ?? -1), 'T3: the booked row keeps is_open = 1');
    }

    // ==================================================================
    // T4 — the "later than now" rule uses the Location-local clock: today
    //      00:00 is behind it, today 23:55 is ahead of it.
    //      CLOCK NOTE: this case reads the wall clock only inside the first
    //      minute after local midnight and inside the last five minutes of
    //      the local day; the guard below turns those minutes into an
    //      INCONCLUSIVE skip instead of a product RED.
    // ==================================================================

    public function testT4CloseUsesTheLocationLocalClockForToday(): void
    {
        $localNow = $this->localNow();
        if ('00:00' === $localNow->format('H:i') || $localNow->format('H:i') >= '23:55') {
            self::markTestSkipped('INCONCLUSIVE (not a product RED): the Location-local wall clock is inside a boundary minute of this case');
        }

        $today = $localNow->format('Y-m-d');
        $behind = $this->insertSlot($this->clinicA, $this->locA1, $today, '00:00:00');
        $ahead = $this->insertSlot($this->clinicA, $this->locA1, $today, '23:55:00');

        $result = $this->service()->close($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$behind, $ahead]);

        self::assertSame('past', $result['refused'][$behind] ?? null, 'T4: a row of today whose start is behind the Location clock is refused with past');
        self::assertSame(1, (int) ($this->slotRow($behind)['is_open'] ?? -1), 'T4: the refused row keeps its durable state');
        self::assertSame([$ahead], $result['closed'], 'T4: a row of today whose start is ahead of the Location clock is closed');
        self::assertSame(0, (int) ($this->slotRow($ahead)['is_open'] ?? -1), 'T4: the durable is_open flag of the ahead row is 0');
    }

    // ==================================================================
    // T5 — reopening restores the row to the availability path.
    // ==================================================================

    public function testT5ReopenRestoresTheRowToAvailability(): void
    {
        $date = $this->localDate('+1 day');
        self::assertGreaterThan(0, $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($date), '14:00:00', '15:00:00', 30), 'precondition: schedule row inserted');
        $slotId = $this->insertSlot($this->clinicA, $this->locA1, $date, '14:00:00', 0, 0, 0);

        self::assertSame([], $this->availabilityTimes($this->clinicA, $this->locA1, $date), 'precondition: a closed row is not offered');

        $result = $this->service()->reopen($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$slotId]);

        self::assertSame([$slotId], $result['reopened'], 'T5: the closed row is reported reopened');
        self::assertSame([], $result['refused'], 'T5: no refusal for a closed row of a generated day');
        self::assertSame(1, (int) ($this->slotRow($slotId)['is_open'] ?? -1), 'T5: the durable is_open flag is 1 again');
        self::assertSame(['14:00'], $this->availabilityTimes($this->clinicA, $this->locA1, $date), 'T5: the reopened row is offered again by the availability path');
    }

    // ==================================================================
    // T6 — reopening refusals: absent, already open, past, not produced by
    //      the Schedule of that day.
    // ==================================================================

    public function testT6ReopenRefusals(): void
    {
        $tomorrow = $this->localDate('+1 day');
        $today = $this->localDate('+0 days');
        $yesterday = $this->localDate('-1 day');

        // Tomorrow carries an ACTIVE shift 14:00-15:00 (30 min): 14:00 and
        // 14:30 are produced, 15:00 is not.
        self::assertGreaterThan(0, $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($tomorrow), '14:00:00', '15:00:00', 30), 'precondition: schedule row inserted');

        $open = $this->insertSlot($this->clinicA, $this->locA1, $tomorrow, '14:00:00');
        $notGenerated = $this->insertSlot($this->clinicA, $this->locA1, $tomorrow, '15:00:00', 0, 0, 0);
        $past = $this->insertSlot($this->clinicA, $this->locA1, $yesterday, '14:00:00', 0, 0, 0);
        $todayBehind = $this->insertSlot($this->clinicA, $this->locA1, $today, '00:00:00', 0, 0, 0);
        $absent = 900000001;

        $result = $this->service()->reopen(
            $this->clinicA,
            $this->locA1,
            $this->clinicianId,
            $this->managerAId,
            [$open, $notGenerated, $past, $todayBehind, $absent]
        );

        self::assertSame([], $result['reopened'], 'T6: nothing is reopened when the ids of the call are refused');
        self::assertSame('already_open', $result['refused'][$open] ?? null, 'T6: an open row is refused with already_open');
        self::assertSame('not_in_schedule', $result['refused'][$notGenerated] ?? null, 'T6: a closed row whose start the Schedule of that day does not produce is refused with not_in_schedule');
        self::assertSame('past', $result['refused'][$past] ?? null, 'T6: a closed row of a past date is refused with past');
        self::assertSame('past', $result['refused'][$todayBehind] ?? null, 'T6: a closed row of today behind the Location clock is refused with past');
        self::assertSame('not_found', $result['refused'][$absent] ?? null, 'T6: an absent id is refused with not_found');
        self::assertSame(0, (int) ($this->slotRow($notGenerated)['is_open'] ?? -1), 'T6: the refused row keeps is_open = 0');
        self::assertSame(0, (int) ($this->slotRow($past)['is_open'] ?? -1), 'T6: the past row keeps is_open = 0');
    }

    // ==================================================================
    // T7 — bad input raises InvalidArgumentException and writes nothing.
    // ==================================================================

    public function testT7BadInputRaisesAndWritesNothing(): void
    {
        $date = $this->localDate('+1 day');
        $slotId = $this->insertSlot($this->clinicA, $this->locA1, $date, '09:00:00');
        $auditBefore = $this->auditCount();

        $cases = [
            'empty id list' => [[], $this->clinicA, $this->locA1, $this->clinicianId, $date],
            'more than the id bound' => [array_fill(0, SlotOpenStateService::MAX_SLOT_IDS + 1, $slotId), $this->clinicA, $this->locA1, $this->clinicianId, $date],
            'non numeric id' => [['09:00'], $this->clinicA, $this->locA1, $this->clinicianId, $date],
            'zero id' => [[0], $this->clinicA, $this->locA1, $this->clinicianId, $date],
            'zero clinic' => [[$slotId], 0, $this->locA1, $this->clinicianId, $date],
            'zero location' => [[$slotId], $this->clinicA, 0, $this->clinicianId, $date],
            'zero clinician' => [[$slotId], $this->clinicA, $this->locA1, 0, $date],
        ];

        foreach ($cases as $label => $case) {
            try {
                $this->service()->close($case[1], $case[2], $case[3], $this->managerAId, $case[0]);
                self::fail('T7: close() accepted bad input (' . $label . ')');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage(), 'T7: the invalid-argument message is populated (' . $label . ')');
            }
        }

        foreach (['2026-13-01', '2026-02-30', '01-01-2026', ''] as $badDate) {
            try {
                $this->service()->list_day($this->clinicA, $this->locA1, $this->clinicianId, $badDate);
                self::fail('T7: list_day() accepted a malformed date (' . $badDate . ')');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage(), 'T7: the invalid-argument message is populated (' . $badDate . ')');
            }
        }

        self::assertSame(1, (int) ($this->slotRow($slotId)['is_open'] ?? -1), 'T7: the row is untouched by the rejected calls');
        self::assertSame($auditBefore, $this->auditCount(), 'T7: a rejected call writes no audit row');
    }

    // ==================================================================
    // T8 — one audit row per call, with the actor, the date and the ids,
    //      and no personal data.
    // ==================================================================

    public function testT8OneAuditRowPerCallWithoutPersonalData(): void
    {
        $date = $this->localDate('+1 day');
        self::assertGreaterThan(0, $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($date), '16:00:00', '17:00:00', 30), 'precondition: schedule row inserted');
        $first = $this->insertSlot($this->clinicA, $this->locA1, $date, '16:00:00');
        $second = $this->insertSlot($this->clinicA, $this->locA1, $date, '16:30:00');

        $closed = $this->service()->close($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$first, $second]);
        self::assertSame([$first, $second], $closed['closed'], 'precondition: two rows closed before the audit assertion');

        $closeRows = $this->auditRows('SCHEDULE_SLOTS_CLOSED');
        self::assertCount(1, $closeRows, 'T8: one close call writes one audit row');
        $closeRow = $closeRows[0];
        self::assertSame((string) $this->managerAId, (string) ($closeRow['actor_wp_user_id'] ?? ''), 'T8: the audit row carries the actor of the call');
        self::assertSame((string) $this->clinicA, (string) ($closeRow['clinic_id'] ?? ''), 'T8: the audit row carries the trusted Clinic');
        $closeAfter = json_decode((string) ($closeRow['after_json'] ?? ''), true);
        self::assertIsArray($closeAfter, 'T8: the audit payload is a JSON object');
        self::assertSame(['date', 'slot_ids'], array_keys($closeAfter), 'T8: the audit payload carries only the date and the slot ids');
        self::assertSame($date, (string) ($closeAfter['date'] ?? ''), 'T8: the audit payload carries the day of the call');
        self::assertSame([$first, $second], array_map('intval', (array) ($closeAfter['slot_ids'] ?? [])), 'T8: the audit payload carries the ids closed by the call');

        $reopened = $this->service()->reopen($this->clinicA, $this->locA1, $this->clinicianId, $this->managerAId, [$first]);
        self::assertSame([$first], $reopened['reopened'], 'precondition: the row reopened before the audit assertion');

        $reopenRows = $this->auditRows('SCHEDULE_SLOTS_REOPENED');
        self::assertCount(1, $reopenRows, 'T8: one reopen call writes one audit row');
        $reopenAfter = json_decode((string) ($reopenRows[0]['after_json'] ?? ''), true);
        self::assertSame([$first], array_map('intval', (array) ($reopenAfter['slot_ids'] ?? [])), 'T8: the reopen audit payload carries the id of the call');
    }

    // ==================================================================
    // T9 — list_day(): state of each row and the visibility rule of closed
    //      rows (a closed row is listed while the day still produces it).
    // ==================================================================

    public function testT9ListDayStatesAndClosedRowVisibility(): void
    {
        $date = $this->localDate('+1 day');
        self::assertGreaterThan(0, $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($date), '10:00:00', '12:00:00', 30), 'precondition: schedule row inserted');

        $free = $this->insertSlot($this->clinicA, $this->locA1, $date, '10:00:00');
        $booked = $this->insertSlot($this->clinicA, $this->locA1, $date, '10:30:00', 1, 0);
        $held = $this->insertSlot($this->clinicA, $this->locA1, $date, '11:00:00', 0, 1);
        $closed = $this->insertSlot($this->clinicA, $this->locA1, $date, '11:30:00', 0, 0, 0);
        $closedOutsideSchedule = $this->insertSlot($this->clinicA, $this->locA1, $date, '12:00:00', 0, 0, 0);

        $rows = $this->service()->list_day($this->clinicA, $this->locA1, $this->clinicianId, $date);

        self::assertSame(['10:00', '10:30', '11:00', '11:30'], array_column($rows, 'time'), 'T9: the day is listed by start time and a closed row outside the produced grid is not listed');
        self::assertSame(
            [$free, $booked, $held, $closed],
            array_column($rows, 'id'),
            'T9: the listed ids are the produced rows of that day'
        );
        self::assertSame(
            [SlotOpenStateService::STATE_FREE, SlotOpenStateService::STATE_BOOKED, SlotOpenStateService::STATE_HELD, SlotOpenStateService::STATE_CLOSED],
            array_column($rows, 'state'),
            'T9: free / booked / held / closed are reported per row'
        );
        self::assertGreaterThan(0, $closedOutsideSchedule, 'T9 (fixture guard): the row outside the produced grid was inserted');
        self::assertNotContains($closedOutsideSchedule, array_column($rows, 'id'), 'T9: a closed row whose start the day does not produce is not listed');
        self::assertTrue((bool) $rows[0]['is_open'], 'T9: the free row reports is_open = true');
        self::assertSame(1, (int) $rows[1]['booked_count'], 'T9: the booked row reports its booked_count');
        self::assertSame(1, (int) $rows[2]['held_count'], 'T9: the held row reports its held_count');

        $today = $this->localDate('+0 days');
        $behind = $this->insertSlot($this->clinicA, $this->locA1, $today, '00:00:00');
        $todayRows = $this->service()->list_day($this->clinicA, $this->locA1, $this->clinicianId, $today);
        $byId = array_column($todayRows, 'state', 'id');
        self::assertSame(SlotOpenStateService::STATE_PAST, $byId[$behind] ?? null, 'T9: an open empty row behind the Location clock is reported as past');
    }

    // ==================================================================
    // T10 — B2: a closed row survives regeneration, while an open empty row
    //       keeps being recycled by it. REAL path: ScheduleService::update()
    //       (which calls regenerate()) + the slots.generate job.
    // ==================================================================

    public function testT10ClosedRowSurvivesRegeneration(): void
    {
        $date = $this->localDate('+1 day');
        $scheduleId = $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($date), '09:00:00', '10:00:00', 30);
        self::assertGreaterThan(0, $scheduleId, 'precondition: schedule row inserted');
        $this->setClinicHorizon($this->clinicA, self::HORIZON);

        $this->sweep();
        $rows = $this->slotsOfDay($this->clinicA, $this->locA1, $date);
        self::assertSame(['09:00', '09:30'], $this->slotTimesOf($rows), 'precondition: the real generator produced the 09:00 and 09:30 rows');

        $closedId = (int) $rows[0]['id'];
        $this->closeRowDirectly($closedId);
        self::assertSame(0, (int) ($this->slotRow($closedId)['is_open'] ?? -1), 'precondition: the 09:00 row is closed');

        $this->withScope($this->clinicA, fn (): array => App::scheduleService()->update($this->managerAId, $scheduleId, ['end_time' => '10:30:00']));
        $this->sweep();

        $after = $this->slotRow($closedId);
        self::assertNotNull(
            $after,
            'T10 DEFECT: a closed empty row of a future day was deleted by regeneration (deleteFutureEmptySlots has no is_open predicate); '
            . 'the closed state of a day does not survive a Schedule edit.'
        );
        self::assertSame(0, (int) $after['is_open'], 'T10: the closed row is still closed after regeneration');
        $afterRows = $this->slotsOfDay($this->clinicA, $this->locA1, $date);
        self::assertSame(['09:00', '09:30', '10:00'], $this->slotTimesOf($afterRows), 'T10: regeneration still produced the extended grid');
        self::assertSame(
            [0, 1, 1],
            array_map(static fn (array $r): int => (int) $r['is_open'], $afterRows),
            'T10: the closed row stays closed while the open empty rows of the day are recycled'
        );
        self::assertSame(['09:30', '10:00'], $this->availabilityTimes($this->clinicA, $this->locA1, $date), 'T10: the availability path offers the open rows and not the closed one');
    }

    // ==================================================================
    // T11 — B3: a `blocked` exception on the Location-local today closes the
    //       empty rows later than now that overlap the range, inside the
    //       createException transaction; booked, held, earlier and
    //       out-of-range rows keep their state.
    //      CLOCK NOTE: the fixture is built relative to the Location clock;
    //      when the remaining part of the local day is too short for the
    //      offsets below, the case is an INCONCLUSIVE skip.
    // ==================================================================

    public function testT11BlockedExceptionClosesLaterOverlappingEmptyRowsOfToday(): void
    {
        $localNow = $this->localNow();
        if ($localNow->format('H:i') < '00:45' || $localNow->format('H:i') > '21:45') {
            self::markTestSkipped('INCONCLUSIVE (not a product RED): the Location-local wall clock leaves too little of the day for the fixture offsets');
        }

        $today = $localNow->format('Y-m-d');
        $behind = $localNow->modify('-30 minutes')->format('H:i:s');
        $range_from = $localNow->modify('+30 minutes')->format('H:i:s');
        $in_range_booked = $localNow->modify('+45 minutes')->format('H:i:s');
        $in_range_empty = $localNow->modify('+60 minutes')->format('H:i:s');
        $in_range_held = $localNow->modify('+75 minutes')->format('H:i:s');
        $outside_range = $localNow->modify('+120 minutes')->format('H:i:s');
        $range_to = $outside_range;

        $behindId = $this->insertSlot($this->clinicA, $this->locA1, $today, $behind);
        $firstId = $this->insertSlot($this->clinicA, $this->locA1, $today, $range_from);
        $bookedId = $this->insertSlot($this->clinicA, $this->locA1, $today, $in_range_booked, 1, 0);
        $secondId = $this->insertSlot($this->clinicA, $this->locA1, $today, $in_range_empty);
        $heldId = $this->insertSlot($this->clinicA, $this->locA1, $today, $in_range_held, 0, 1);
        $outsideId = $this->insertSlot($this->clinicA, $this->locA1, $today, $outside_range);

        $this->createExceptionViaService($this->clinicA, [
            'clinician_id' => $this->clinicianId,
            'date' => $today,
            'type' => 'blocked',
            'start_time' => substr($range_from, 0, 5),
            'end_time' => substr($range_to, 0, 5),
            'location_id' => $this->locA1,
            'reason' => 'C1 T11 blocked range',
        ]);

        self::assertSame(0, (int) ($this->slotRow($firstId)['is_open'] ?? -1), 'T11: the empty row at the start of the range is closed by the exception');
        self::assertSame(0, (int) ($this->slotRow($secondId)['is_open'] ?? -1), 'T11: the second empty row inside the range is closed by the exception');
        self::assertSame(1, (int) ($this->slotRow($bookedId)['is_open'] ?? -1), 'T11: a booked row inside the range keeps is_open = 1');
        self::assertSame(1, (int) ($this->slotRow($heldId)['is_open'] ?? -1), 'T11: a held row inside the range keeps is_open = 1');
        self::assertSame(1, (int) ($this->slotRow($outsideId)['is_open'] ?? -1), 'T11: a row at the exclusive end of the range keeps is_open = 1');
        self::assertSame(1, (int) ($this->slotRow($behindId)['is_open'] ?? -1), 'T11: a row behind the Location clock keeps is_open = 1');
    }

    // ==================================================================
    // T12 — B3 scope: holiday closes the day, open_override closes nothing,
    //       another date closes nothing, deleting an exception reopens
    //       nothing.
    //      CLOCK NOTE: same relative-offset guard as T11.
    // ==================================================================

    public function testT12HolidayClosesTheDayAndOtherCasesCloseNothing(): void
    {
        $localNow = $this->localNow();
        if ($localNow->format('H:i') < '00:45' || $localNow->format('H:i') > '21:45') {
            self::markTestSkipped('INCONCLUSIVE (not a product RED): the Location-local wall clock leaves too little of the day for the fixture offsets');
        }

        $today = $localNow->format('Y-m-d');
        $behind = $localNow->modify('-30 minutes')->format('H:i:s');
        $ahead = $localNow->modify('+30 minutes')->format('H:i:s');
        $aheadSecond = $localNow->modify('+60 minutes')->format('H:i:s');

        // (a) holiday for today at A1 closes the empty rows ahead of the clock.
        $holidayBehind = $this->insertSlot($this->clinicA, $this->locA1, $today, $behind);
        $holidayAhead = $this->insertSlot($this->clinicA, $this->locA1, $today, $ahead);
        $holidayBooked = $this->insertSlot($this->clinicA, $this->locA1, $today, $aheadSecond, 1, 0);

        $holidayView = $this->createExceptionViaService($this->clinicA, [
            'clinician_id' => $this->clinicianId,
            'date' => $today,
            'type' => 'holiday',
            'location_id' => $this->locA1,
            'reason' => 'C1 T12 holiday',
        ]);

        self::assertSame(0, (int) ($this->slotRow($holidayAhead)['is_open'] ?? -1), 'T12a: a holiday of today closes the empty row ahead of the clock');
        self::assertSame(1, (int) ($this->slotRow($holidayBehind)['is_open'] ?? -1), 'T12a: the holiday leaves the row behind the clock untouched');
        self::assertSame(1, (int) ($this->slotRow($holidayBooked)['is_open'] ?? -1), 'T12a: the holiday leaves the booked row untouched');

        // (b) open_override for today at A2 closes nothing.
        $overrideRow = $this->insertSlot($this->clinicA, $this->locA2, $today, $ahead);
        $this->createExceptionViaService($this->clinicA, [
            'clinician_id' => $this->clinicianId,
            'date' => $today,
            'type' => 'open_override',
            'start_time' => substr($ahead, 0, 5),
            'end_time' => substr($aheadSecond, 0, 5),
            'location_id' => $this->locA2,
            'reason' => 'C1 T12 open override',
        ]);
        self::assertSame(1, (int) ($this->slotRow($overrideRow)['is_open'] ?? -1), 'T12b: an open_override closes no row');

        // (c) a leave for another date closes no row of today, and none of tomorrow.
        $tomorrow = $this->localDate('+1 day');
        self::assertGreaterThan(0, $this->insertScheduleRowRaw($this->clinicA, $this->locA1, self::iranianDow($tomorrow), '08:00:00', '09:00:00', 30), 'precondition: tomorrow schedule row inserted');
        $this->setClinicHorizon($this->clinicA, self::HORIZON);
        $this->sweep();
        $tomorrowOpenBefore = $this->countOpenSlots($this->clinicA, $this->locA1, $tomorrow);
        self::assertGreaterThan(0, $tomorrowOpenBefore, 'precondition: tomorrow carries open rows generated through the real job');

        $this->createExceptionViaService($this->clinicA, [
            'clinician_id' => $this->clinicianId,
            'date' => $tomorrow,
            'type' => 'leave',
            'location_id' => $this->locA1,
            'reason' => 'C1 T12 leave of another date',
        ]);
        self::assertSame(0, $this->countClosedSlots($this->clinicA, $this->locA1, $tomorrow), 'T12c: a leave of another date closes no row of that date');
        self::assertSame(0, $this->countClosedSlots($this->clinicA, $this->locA2, $today), 'T12c: a leave of another date closes no row of today');

        // (d) deleting the holiday does not reopen what it closed.
        $this->withScope($this->clinicA, fn (): array => App::scheduleService()->deleteException($this->managerAId, (int) $holidayView['id']));
        self::assertSame(
            0,
            (int) ($this->slotRow($holidayAhead)['is_open'] ?? -1),
            'T12d: deleting the exception reopens nothing'
        );
    }


    // ==================================================================
    // Helpers — service under test
    // ==================================================================

    private function service(): SlotOpenStateService
    {
        return new SlotOpenStateService(
            App::db(),
            new SlotRepository(App::db()),
            new ScheduleRepository(App::db()),
            new LocationRepository(App::db()),
            App::audit()
        );
    }

    // ==================================================================
    // Helpers — clock
    // ==================================================================

    private function localNow(): DateTimeImmutable
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::TZ));
    }

    private function localDate(string $offset): string
    {
        return $this->localNow()->modify($offset)->format('Y-m-d');
    }

    /** Gregorian date → Iranian weekday (0=شنبه … 6=جمعه), same mapping as the handler. */
    private static function iranianDow(string $ymd): int
    {
        $map = [0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 0];
        $w = (int) (new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone(self::TZ)))->format('w');

        return $map[$w];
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

    /**
     * REAL production operational path: enqueue → App::runTick → dispatcher →
     * SlotsGenerateHandler. Skips (does not fail) when the Location-local
     * calendar date flips mid-sweep — that would be an INCONCLUSIVE run.
     */
    private function sweep(): void
    {
        $before = new DateTimeImmutable('now', new DateTimeZone('UTC'));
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
            'PRECONDITION (M-2 wiring): slots.generate must complete through the real production path. last_error='
            . (string) ($job['last_error'] ?? '')
        );

        $after = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $tz = new DateTimeZone(self::TZ);
        if ($before->setTimezone($tz)->format('Y-m-d') !== $after->setTimezone($tz)->format('Y-m-d')) {
            self::markTestSkipped('INCONCLUSIVE (not a product RED): the Location-local calendar date changed during the sweep');
        }
    }

    private function setClinicHorizon(int $clinicId, int $days): void
    {
        Settings::flushCache();
        (new Settings(App::db(), $clinicId, App::audit()))->set('booking.max_future_days', $days);
        Settings::flushCache();
        App::resetScope();
        SystemClinicResolver::flush();
        App::settingsFactory()->reset();
        self::assertSame(
            $days,
            (int) (new Settings(App::db(), $clinicId, App::audit()))->get('booking.max_future_days', 30),
            'precondition: per-Clinic horizon persisted'
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function createExceptionViaService(int $clinicId, array $fields): array
    {
        return $this->withScope($clinicId, fn (): array => App::scheduleService()->createException($this->managerAId, $fields));
    }

    /**
     * @return list<string> "H:i" starts offered by the real availability path
     *                      for one Location on one date
     */
    private function availabilityTimes(int $clinicId, int $locationId, string $date): array
    {
        $result = $this->withScope(
            $clinicId,
            fn (): array => App::bookingService()->availability($this->clinicianId, $date, $date, $clinicId)
        );
        $times = [];
        foreach ((array) ($result['days'] ?? []) as $day) {
            if ((string) ($day['date'] ?? '') !== $date) {
                continue;
            }
            foreach ((array) ($day['slots'] ?? []) as $row) {
                if ((int) ($row['location_id'] ?? 0) === $locationId) {
                    $times[] = (string) ($row['time'] ?? '');
                }
            }
        }
        sort($times);

        return $times;
    }

    // ==================================================================
    // Helpers — durable state
    // ==================================================================

    private function insertSlot(
        int $clinicId,
        int $locationId,
        string $date,
        string $time,
        int $booked = 0,
        int $held = 0,
        int $isOpen = 1
    ): int {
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
        App::db()->execute(
            'UPDATE ' . App::db()->table('cpms_schedule_slots') . ' SET booked_count = %d, held_count = %d WHERE id = %d',
            [$booked, $held, $id]
        );
        self::assertSame($booked, (int) ($this->slotRow($id)['booked_count'] ?? -1), 'precondition: booked_count persisted');
    }

    private function closeRowDirectly(int $id): void
    {
        App::db()->execute(
            'UPDATE ' . App::db()->table('cpms_schedule_slots') . ' SET is_open = 0 WHERE id = %d',
            [$id]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function slotsOfDay(int $clinicId, int $locationId, string $date): array
    {
        return App::db()->fetchAll(
            'SELECT id, slot_time, is_open FROM ' . App::db()->table('cpms_schedule_slots') .
            ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s ORDER BY slot_time, id',
            [$clinicId, $locationId, $this->clinicianId, $date]
        );
    }

    /**
     * @param list<array<string, mixed>> $rows Rows carrying a `slot_time` column.
     * @return list<string> "H:i"
     */
    private function slotTimesOf(array $rows): array
    {
        return array_map(static fn (array $r): string => substr((string) $r['slot_time'], 0, 5), $rows);
    }

    private function countClosedSlots(int $clinicId, int $locationId, string $date): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule_slots') .
            ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s AND is_open = 0',
            [$clinicId, $locationId, $this->clinicianId, $date]
        );
    }

    private function countOpenSlots(int $clinicId, int $locationId, string $date): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule_slots') .
            ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s AND is_open = 1',
            [$clinicId, $locationId, $this->clinicianId, $date]
        );
    }

    private function auditCount(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditRows(string $action): array
    {
        return App::db()->fetchAll(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s ORDER BY id',
            [$action]
        );
    }

    private function insertScheduleRowRaw(
        int $clinicId,
        int $locationId,
        int $dayOfWeek,
        string $startTime,
        string $endTime,
        int $durationMin
    ): int {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $res = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule
                 (clinic_id, location_id, clinician_id, day_of_week, start_time, end_time,
                  appointment_duration_min, slot_capacity, is_active, created_at, updated_at)
             VALUES (%d, %d, %d, %d, %s, %s, %d, %d, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            $locationId,
            $this->clinicianId,
            $dayOfWeek,
            $startTime,
            $endTime,
            $durationMin,
            1,
            $now,
            $now
        ));
        self::assertNotFalse($res, 'precondition: schedule row inserted (' . $wpdb->last_error . ')');

        return (int) $wpdb->insert_id;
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
            'C1S Org ' . $unique,
            'c1s-org-' . $unique,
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
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                 (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore
            $this->orgId,
            'C1S Clinic ' . $tag . ' ' . $unique,
            'c1s-clinic-' . strtolower($tag) . '-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id, 'precondition: the Clinic id is dynamic');
        self::assertSame($this->orgId, (int) App::db()->fetchValue('SELECT organization_id FROM ' . App::db()->table('cpms_clinics') . ' WHERE id = %d', [$id]), 'precondition: the Clinic is bound to the explicit Organization');

        return $id;
    }

    private function createLocation(int $clinicId, int $isPrimary, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                 (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore
            $clinicId,
            'C1S Loc ' . $tag . ' ' . $unique,
            'c1s-loc-' . strtolower($tag) . '-' . $unique,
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
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@c1s.test');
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
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore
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
     * Cleanup by the real schema — only the rows of THIS test's Organization.
     */
    private function purgeRows(): void
    {
        global $wpdb;
        $org = (int) $this->orgId;
        if ($org <= 0) {
            return;
        }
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
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinician_locations t
                      JOIN ' . $wpdb->prefix . 'cpms_locations l ON l.id = t.location_id
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = l.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE mc FROM ' . $wpdb->prefix . 'cpms_membership_capabilities mc
                      JOIN ' . $wpdb->prefix . 'cpms_clinic_memberships m ON m.id = mc.membership_id
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE m FROM ' . $wpdb->prefix . 'cpms_clinic_memberships m
                      JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id
                      WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinicians t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_locations t
                      WHERE t.clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org . ')'); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore
    }
}
