<?php
/**
 * HOLD-RACE-1 item (a) — fractional-second hold release inside confirm().
 *
 * Layer: SERVICE (BookingService::confirm on a disposable InnoDB schema).
 * This file does not dispatch REST/HTTP; the BookingException it asserts carries
 * the httpStatus the REST envelope maps, but the concurrent HTTP dispatch is not
 * exercised here. The REST envelope for an expired hold (422 CLINIC_HOLD_EXPIRED)
 * is already asserted through rest_do_request by the pre-existing
 * Phase8Slice2OtpHoldConfirmRedTest (record-only reference, not changed here).
 *
 * Defect proven on main: confirm() decides expiry with the sub-second PHP instant
 * $this->now() (BookingService.php, `$this->toDateTime(... expires_at ...) <= $now`)
 * while the conditional release bound came from CpmsDb::nowUtcSql(), which is
 * second-truncated to `.000`. A hold expiring at T.500 confirmed at T.700 in the
 * same second was denied 422 yet the release UPDATE matched zero rows
 * (`expires_at <= T.000` is false for T.500), so the hold stayed `active` and its
 * capacity stayed decremented until a later worker pass.
 *
 * Fix under test: one decision instant ($now) feeds BOTH the expiry predicate and
 * the conditional release bound (`$now->format('Y-m-d H:i:s.v')`), with a narrow
 * injectable clock seam (set_decision_clock_for_tests) so the boundary is fixed.
 *
 * Counterfactual (mutation note, INFERENCE — PHP not executed locally): restoring
 * the release bound to `$this->db->nowUtcSql()` at the confirm() preflight makes
 * testFractionalExpiredHoldIsReleasedOnceAndCapacityReturnsOnceInSameConfirmCall
 * fail: the release matches zero rows, the hold stays `active` and held_count
 * stays 1, so the status/counter assertions fail. The positive control pins the
 * live-within-the-same-second booking path (conversion guard).
 *
 * Fixtures live in an IsolatedSchema disposable database dropped in tearDown;
 * zero rows are committed to the shared WordPress test database. Time moves only
 * in test data (fixed clock); there is no sleep, usleep, or polling here.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Application\Jobs\HoldsExpireHandler;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_UnitTestCase;

require_once __DIR__ . '/IsolatedSchema.php';
require_once __DIR__ . '/RealTableMigrations.php';

final class HoldFractionalReleaseTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use IsolatedSchema;

    private const EXPIRES_AT = '2030-05-15 14:30:10.500';
    private const NOW_AFTER  = '2030-05-15 14:30:10.700';
    private const NOW_BEFORE = '2030-05-15 14:30:10.300';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDisposableSchema('hfr');
        $this->migrateDisposableSchema();
        $this->seedWpUsers();
        $this->seedOrganizationGraph();
        $this->seedPatientsAndLinks();
        $this->seedSessions([$this->userAId]);
    }

    protected function tearDown(): void
    {
        try {
            $this->dropDisposableSchema();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * (a) core flow: T.500 expiry, confirm at T.700 in the same second denies 422
     * and, in that same call, releases the hold once and returns capacity once; a
     * later worker pass and a replay cause no second release.
     */
    public function testFractionalExpiredHoldIsReleasedOnceAndCapacityReturnsOnceInSameConfirmCall(): void
    {
        $db    = new CpmsDb($this->fixtureWpdb);
        $date  = gmdate('Y-m-d', time() + 9 * 86400);
        $slot  = $this->insertSlot(1, 1, $date);
        $hold  = $this->insertFractionalHold($slot, self::EXPIRES_AT);
        $token = $hold['token'];

        // Fixture-existence checks before the denied/unchanged assertions.
        self::assertSame('active', $this->holdStatus($hold['id']), 'fixture hold must start active');
        self::assertSame(
            self::EXPIRES_AT,
            (string) $db->fetchValue('SELECT expires_at FROM ' . $this->rawTable('cpms_slot_holds') . ' WHERE id = %d', [$hold['id']]),
            'DATETIME(3) must preserve the .500 millisecond fraction'
        );
        self::assertSame(1, $this->heldCount($slot), 'fixture slot must start with held_count 1');
        self::assertSame(0, $this->bookedCount($slot), 'fixture slot must start with booked_count 0');
        self::assertSame(0, $this->appointmentsForSlot($slot), 'fixture slot must start with no appointment');

        $stack = $this->stackOn($this->fixtureWpdb, true, $this->userAId, $this->capturedSessions[$this->userAId]);
        $stack['service']->set_decision_clock_for_tests(
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW_AFTER, new \DateTimeZone('UTC'))
        );

        $denied = $this->confirmExpectingDenial($stack['service'], $token, $this->uuid());
        self::assertSame(
            'CLINIC_HOLD_EXPIRED',
            $denied->errorCode,
            'confirm at T.700 on a T.500 hold must deny CLINIC_HOLD_EXPIRED; actual=' . $denied->errorCode
        );
        self::assertSame(422, $denied->httpStatus, 'expired fractional hold must map to 422; actual=' . $denied->httpStatus);

        // Same-call release: hold transitioned and capacity returned exactly once.
        self::assertSame('expired', $this->holdStatus($hold['id']), 'the same confirm call must transition the hold to expired; actual=' . $this->holdStatus($hold['id']));
        self::assertSame(
            self::EXPIRES_AT,
            (string) $db->fetchValue('SELECT expires_at FROM ' . $this->rawTable('cpms_slot_holds') . ' WHERE id = %d', [$hold['id']]),
            'the release must leave the backdated expires_at byte-for-byte unchanged'
        );
        self::assertSame(0, $this->heldCount($slot), 'capacity must return exactly once in the same call; actual held_count=' . $this->heldCount($slot));
        self::assertSame(0, $this->bookedCount($slot), 'an expired hold must not book capacity; actual booked_count=' . $this->bookedCount($slot));
        self::assertSame(0, $this->appointmentsForSlot($slot), 'an expired hold must create no appointment; actual=' . $this->appointmentsForSlot($slot));

        // A later worker pass causes no second release (hold already expired).
        $freed = $this->transactionalCommit(
            $this->fixtureWpdb,
            static fn (): int => (new HoldsExpireHandler($db))([])
        );
        self::assertSame(0, (int) $freed, 'the worker pass must free nothing after the same-call release; actual freed=' . $freed);
        self::assertSame(0, $this->heldCount($slot), 'the worker pass must not release capacity a second time; actual held_count=' . $this->heldCount($slot));
        self::assertSame('expired', $this->holdStatus($hold['id']), 'the worker pass must keep the hold expired');

        // A replay with a fresh key is denied at the first gate and releases nothing.
        $replay = $this->confirmExpectingDenial($stack['service'], $token, $this->uuid());
        self::assertSame('CLINIC_HOLD_EXPIRED', $replay->errorCode, 'replay on the expired hold must deny CLINIC_HOLD_EXPIRED; actual=' . $replay->errorCode);
        self::assertSame(422, $replay->httpStatus, 'replay denial must map to 422; actual=' . $replay->httpStatus);
        self::assertSame(0, $this->heldCount($slot), 'the replay must not release capacity again; actual held_count=' . $this->heldCount($slot));
        self::assertSame(0, $this->appointmentsForSlot($slot), 'the replay must create no appointment; actual=' . $this->appointmentsForSlot($slot));
    }

    /**
     * Positive control: a T.500 hold confirmed at T.300 in the same second is still
     * live and books successfully (the fractional decision is not "expire the whole
     * second"). Pins the live booking path so the denied assertions above are not
     * an artifact of a broken stack.
     */
    public function testPositiveControlHoldStillLiveWithinSameSecondConfirmsSuccessfully(): void
    {
        $date  = gmdate('Y-m-d', time() + 10 * 86400);
        $slot  = $this->insertSlot(1, 1, $date);
        $hold  = $this->insertFractionalHold($slot, self::EXPIRES_AT);
        $token = $hold['token'];

        self::assertSame('active', $this->holdStatus($hold['id']), 'fixture hold must start active');
        self::assertSame(1, $this->heldCount($slot), 'fixture slot must start with held_count 1');

        $stack = $this->stackOn($this->fixtureWpdb, true, $this->userAId, $this->capturedSessions[$this->userAId]);
        $stack['service']->set_decision_clock_for_tests(
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW_BEFORE, new \DateTimeZone('UTC'))
        );

        $view = $this->transactionalCommit(
            $this->fixtureWpdb,
            fn (): array => $stack['service']->confirm($token, $this->userAId, null, $this->uuid())
        );
        self::assertIsArray($view, 'a live fractional hold must confirm to an appointment view');
        self::assertGreaterThan(0, (int) ($view['appointment_id'] ?? 0), 'the live hold must create an appointment; actual view=' . json_encode($view));

        self::assertSame('converted', $this->holdStatus($hold['id']), 'a confirmed hold must be converted; actual=' . $this->holdStatus($hold['id']));
        self::assertSame(0, $this->heldCount($slot), 'a confirmed hold must move held capacity to booked; actual held_count=' . $this->heldCount($slot));
        self::assertSame(1, $this->bookedCount($slot), 'a confirmed hold must book exactly one unit; actual booked_count=' . $this->bookedCount($slot));
        self::assertSame(1, $this->appointmentsForSlot($slot), 'a confirmed hold must create exactly one appointment; actual=' . $this->appointmentsForSlot($slot));
    }

    /**
     * Insert an active hold bound to patient A with a millisecond expires_at.
     *
     * @return array{id: int, token: string}
     */
    private function insertFractionalHold(int $slotId, string $expiresAt): array
    {
        $token = 'tok-hfr-' . bin2hex(random_bytes(8));
        $this->insertRow($this->fixtureWpdb, $this->rawTable('cpms_slot_holds'), [
            'clinic_id'         => $this->clinicId,
            'slot_id'           => $slotId,
            'holder_wp_user_id' => $this->userAId,
            'holder_mobile'     => $this->patientMobile($this->patientAId),
            'token'             => $token,
            'expires_at'        => $expiresAt,
            'status'            => 'active',
            'created_at'        => '2030-05-15 14:20:10.000',
            'patient_id'        => $this->patientAId,
        ]);
        $id = (int) $this->fixtureWpdb->insert_id;
        self::assertGreaterThan(0, $id, 'fractional hold fixture must persist');

        return ['id' => $id, 'token' => $token];
    }

    /**
     * Run confirm() inside a real outer transaction and COMMIT even on the expected
     * denial, so the same-call release (a released savepoint) persists for assertion.
     */
    private function confirmExpectingDenial(BookingService $service, string $token, string $idemKey): BookingException
    {
        $this->fixtureWpdb->query('START TRANSACTION');
        $denied = null;
        try {
            $service->confirm($token, $this->userAId, null, $idemKey);
        } catch (BookingException $e) {
            $denied = $e;
        }
        $this->fixtureWpdb->query('COMMIT');
        self::assertInstanceOf(
            BookingException::class,
            $denied,
            'confirm on the expired fractional hold must deny with a BookingException; actual=no exception (confirm succeeded)'
        );

        return $denied;
    }

    private function patientMobile(int $patientId): string
    {
        $mobile = (string) $this->fixtureWpdb->get_var(
            $this->fixtureWpdb->prepare(
                'SELECT mobile FROM ' . $this->rawTable('cpms_patients') . ' WHERE id = %d LIMIT 1',
                $patientId
            )
        );
        self::assertNotSame('', $mobile, 'patient fixture must carry a mobile');

        return $mobile;
    }

    private function holdStatus(int $holdId): string
    {
        return (string) $this->fixtureWpdb->get_var(
            $this->fixtureWpdb->prepare('SELECT status FROM ' . $this->rawTable('cpms_slot_holds') . ' WHERE id = %d', $holdId)
        );
    }

    private function heldCount(int $slotId): int
    {
        return (int) $this->fixtureWpdb->get_var(
            $this->fixtureWpdb->prepare('SELECT held_count FROM ' . $this->rawTable('cpms_schedule_slots') . ' WHERE id = %d', $slotId)
        );
    }

    private function bookedCount(int $slotId): int
    {
        return (int) $this->fixtureWpdb->get_var(
            $this->fixtureWpdb->prepare('SELECT booked_count FROM ' . $this->rawTable('cpms_schedule_slots') . ' WHERE id = %d', $slotId)
        );
    }

    private function appointmentsForSlot(int $slotId): int
    {
        return (int) $this->fixtureWpdb->get_var(
            $this->fixtureWpdb->prepare('SELECT COUNT(*) FROM ' . $this->rawTable('cpms_appointments') . ' WHERE slot_id = %d', $slotId)
        );
    }
}
