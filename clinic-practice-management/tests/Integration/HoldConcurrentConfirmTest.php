<?php
/**
 * HOLD-RACE-1 item (c) — genuinely concurrent second confirm() on one hold.
 *
 * Layer: SERVICE (BookingService::confirm). Two real OS processes (proc_open,
 * zero inherited DB sockets) each call confirm() on the SAME active hold against
 * a disposable InnoDB schema. A blocking-pipe barrier parks both workers at the
 * account SELECT ... FOR UPDATE (the first locking read), which runs AFTER the
 * active-hold preflight (hold read + status + expiry decision), the idempotency
 * claim, and the non-locking slot read. Both therefore pass the active-hold
 * preflight before either commits; the launcher releases them together and InnoDB
 * row-lock ordering picks the winner. This is a real two-process race, NOT an
 * in-process sequential stale-preflight replay.
 *
 * Asserted outcome: the winner creates one appointment; the loser is denied with
 * the BookingException carrying errorCode CLINIC_HOLD_EXPIRED and httpStatus 422
 * (the locked re-read of the converted hold). No second appointment is created and
 * capacity is not decremented twice (held_count 0, booked_count 1). The REST/HTTP
 * dispatch of this concurrent outcome is not exercised here; the expired-hold 422
 * envelope through rest_do_request is already asserted by the pre-existing
 * Phase8Slice2OtpHoldConfirmRedTest (record-only reference, not changed here).
 *
 * Counterfactual (mutation note, INFERENCE — PHP not executed locally): removing
 * the conditional conversion guard `AND status = 'active'` plus its affected-rows
 * throw (BookingService.php, the `SET status = 'converted'` UPDATE) or the locked
 * re-read status check (`!== 'active'` -> CLINIC_HOLD_EXPIRED) lets the loser also
 * create an appointment, so the one-appointment / one-winner assertions fail.
 *
 * A separate method pins the unchanged sequential-replay behaviour (a converted
 * hold returns the existing appointment). Fixtures live in an IsolatedSchema
 * disposable database dropped in tearDown; the shared WordPress test database is
 * not committed to. The barrier uses blocking pipe reads only — no sleep, usleep,
 * named/global lock, or polling loop.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Db\CpmsDb;
use RuntimeException;
use WP_UnitTestCase;

require_once __DIR__ . '/IsolatedSchema.php';
require_once __DIR__ . '/RealTableMigrations.php';

final class HoldConcurrentConfirmTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use IsolatedSchema;

    private const BARRIER_TIMEOUT_SEC = 30;
    private const EXIT_TIMEOUT_SEC    = 30;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDisposableSchema('hcc');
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
     * (c) two-process race: one winner books once, the loser is denied 422
     * CLINIC_HOLD_EXPIRED, with no second appointment and no double decrement.
     */
    public function testConcurrentConfirmOnSameHoldYieldsOneAppointmentAndLoserDenied(): void
    {
        $this->assertSubprocessBackendAvailable();

        $date  = gmdate('Y-m-d', time() + 11 * 86400);
        $slot  = $this->insertSlot(1, 1, $date);
        $hold  = $this->insertActiveHold($slot, gmdate('Y-m-d H:i:s', time() + 3600) . '.000');
        $token = $hold['token'];

        // Fixture-existence checks before the denied/unchanged assertions.
        self::assertSame('active', $this->holdStatus($hold['id']), 'fixture hold must start active');
        self::assertSame(1, $this->heldCount($slot), 'fixture slot must start with held_count 1');
        self::assertSame(0, $this->bookedCount($slot), 'fixture slot must start with booked_count 0');
        self::assertSame(0, $this->appointmentsForSlot($slot), 'fixture slot must start with no appointment');

        $workerA = $this->spawnConfirmWorker($token, $this->uuid());
        $workerB = $this->spawnConfirmWorker($token, $this->uuid());
        $a       = null;
        $b       = null;
        try {
            $connA = $this->awaitAccountLockBarrier($workerA);
            $connB = $this->awaitAccountLockBarrier($workerB);
            self::assertGreaterThan(0, $connA, 'worker A must report a live connection at the barrier');
            self::assertGreaterThan(0, $connB, 'worker B must report a live connection at the barrier');
            self::assertNotSame($connA, $connB, 'the two workers must use distinct MySQL connections');

            // Both are parked post-preflight; release them together.
            $this->releaseWorker($workerA);
            $this->releaseWorker($workerB);
            $a = $this->reapWorker($workerA);
            $b = $this->reapWorker($workerB);
        } finally {
            $this->terminateWorker($workerA);
            $this->terminateWorker($workerB);
        }

        $payloads = json_encode([$a['payload'], $b['payload']]);
        $winners  = [];
        $losers   = [];
        foreach ([$a, $b] as $outcome) {
            if (($outcome['payload']['ok'] ?? false) === true) {
                $winners[] = $outcome;
            } elseif (($outcome['payload']['error_code'] ?? '') === 'CLINIC_HOLD_EXPIRED') {
                $losers[] = $outcome;
            }
        }
        self::assertCount(1, $winners, 'exactly one concurrent confirm must succeed; payloads=' . $payloads);
        self::assertCount(1, $losers, 'exactly one concurrent confirm must deny CLINIC_HOLD_EXPIRED; payloads=' . $payloads);

        $winner = $winners[0];
        $loser  = $losers[0];
        self::assertSame(0, (int) $winner['exit_code'], 'the winner must exit 0; stderr=' . $winner['stderr']);
        self::assertSame(1, (int) $loser['exit_code'], 'the loser must exit 1 (BookingException); stderr=' . $loser['stderr']);
        self::assertSame(422, (int) ($loser['payload']['http_status'] ?? 0), 'the loser denial must carry httpStatus 422; payload=' . json_encode($loser['payload']));
        self::assertGreaterThan(0, (int) ($winner['payload']['result']['appointment_id'] ?? 0), 'the winner must return an appointment_id; payload=' . json_encode($winner['payload']));

        // Fresh connection observes the committed race outcome.
        $verify = $this->newDisposableConnection();
        try {
            $vdb = new CpmsDb($verify);
            self::assertSame(
                1,
                (int) $vdb->fetchValue('SELECT COUNT(*) FROM ' . $this->rawTable('cpms_appointments') . ' WHERE slot_id = %d', [$slot]),
                'the race must create exactly one appointment; actual=' . $this->appointmentsForSlot($slot)
            );
            self::assertSame('converted', $this->holdStatus($hold['id']), 'the hold must be converted once; actual=' . $this->holdStatus($hold['id']));
            self::assertSame(0, $this->heldCount($slot), 'capacity must not stay decremented twice; actual held_count=' . $this->heldCount($slot));
            self::assertSame(1, $this->bookedCount($slot), 'capacity must be booked exactly once; actual booked_count=' . $this->bookedCount($slot));
        } finally {
            $verify->close();
        }
    }

    /**
     * Sequential-replay regression (NOT a race): a converted hold confirmed again
     * with a fresh key returns the existing appointment and books nothing new.
     */
    public function testSequentialReplayOnConvertedHoldReturnsExistingAppointment(): void
    {
        $date  = gmdate('Y-m-d', time() + 12 * 86400);
        $slot  = $this->insertSlot(1, 1, $date);
        $hold  = $this->insertActiveHold($slot, gmdate('Y-m-d H:i:s', time() + 3600) . '.000');
        $token = $hold['token'];
        $stack = $this->stackOn($this->fixtureWpdb, true, $this->userAId, $this->capturedSessions[$this->userAId]);

        self::assertSame('active', $this->holdStatus($hold['id']), 'fixture hold must start active');

        $first = $this->transactionalCommit(
            $this->fixtureWpdb,
            fn (): array => $stack['service']->confirm($token, $this->userAId, null, $this->uuid())
        );
        $apptId = (int) ($first['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptId, 'the first confirm must create an appointment; view=' . json_encode($first));
        self::assertSame('converted', $this->holdStatus($hold['id']), 'the first confirm must convert the hold');
        self::assertSame(1, $this->appointmentsForSlot($slot), 'the first confirm must create one appointment');

        // Sequential replay with a fresh key returns the existing appointment.
        $second = $this->transactionalCommit(
            $this->fixtureWpdb,
            fn (): array => $stack['service']->confirm($token, $this->userAId, null, $this->uuid())
        );
        self::assertSame($apptId, (int) ($second['appointment_id'] ?? 0), 'sequential replay must return the existing appointment; view=' . json_encode($second));
        self::assertSame(1, $this->appointmentsForSlot($slot), 'sequential replay must not create a second appointment; actual=' . $this->appointmentsForSlot($slot));
        self::assertSame(0, $this->heldCount($slot), 'sequential replay must leave held_count 0; actual=' . $this->heldCount($slot));
        self::assertSame(1, $this->bookedCount($slot), 'sequential replay must leave booked_count 1; actual=' . $this->bookedCount($slot));
    }

    /**
     * Insert an active hold bound to patient A (holder user A) with a real-time
     * future expiry so the preflight expiry decision passes during the race.
     *
     * @return array{id: int, token: string}
     */
    private function insertActiveHold(int $slotId, string $expiresAt): array
    {
        $token = 'tok-hcc-' . bin2hex(random_bytes(8));
        $this->insertRow($this->fixtureWpdb, $this->rawTable('cpms_slot_holds'), [
            'clinic_id'         => $this->clinicId,
            'slot_id'           => $slotId,
            'holder_wp_user_id' => $this->userAId,
            'holder_mobile'     => $this->patientMobile($this->patientAId),
            'token'             => $token,
            'expires_at'        => $expiresAt,
            'status'            => 'active',
            'created_at'        => gmdate('Y-m-d H:i:s') . '.000',
            'patient_id'        => $this->patientAId,
        ]);
        $id = (int) $this->fixtureWpdb->insert_id;
        self::assertGreaterThan(0, $id, 'active hold fixture must persist');

        return ['id' => $id, 'token' => $token];
    }

    private function assertSubprocessBackendAvailable(): void
    {
        $ok = function_exists('proc_open') && defined('PHP_BINARY') && '' !== PHP_BINARY;
        if ('Linux' === PHP_OS_FAMILY) {
            self::assertTrue($ok, 'Linux runtime must provide proc_open and a non-empty PHP_BINARY');

            return;
        }
        if (!$ok) {
            self::markTestSkipped('Subprocess backend requires proc_open and PHP_BINARY; unavailable on OS family: ' . PHP_OS_FAMILY);
        }
    }

    /**
     * Launch one confirm worker with three stdio pipes; other inherited descriptors
     * are pinned to /dev/null so no launcher MySQL socket survives execvp.
     *
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function spawnConfirmWorker(string $token, string $idemKey): array
    {
        $pluginRoot = dirname(__DIR__, 2);
        $testsDir   = rtrim((string) (getenv('WP_TESTS_DIR') ?: '/tmp/wordpress-test-lib'), '/');
        $configPath = (string) (getenv('WP_TESTS_CONFIG_FILE_PATH') ?: $testsDir . '/wp-tests-config.php');
        $workerPath = __DIR__ . '/HoldConcurrentConfirmWorker.php';

        $env = [
            'PATH'                      => (string) getenv('PATH'),
            'HOME'                      => (string) getenv('HOME'),
            'WP_TESTS_DIR'              => $testsDir,
            'WP_TESTS_CONFIG_FILE_PATH' => $configPath,
            'WP_CORE_DIR'               => rtrim((string) ABSPATH, '/'),
            'CPMS_HCC_DB_NAME'          => $this->disposableDb,
            'CPMS_HCC_DB_USER'          => (string) DB_USER,
            'CPMS_HCC_DB_PASSWORD'      => (string) DB_PASSWORD,
            'CPMS_HCC_DB_HOST'          => (string) DB_HOST,
            'CPMS_HCC_TABLE_PREFIX'     => (string) $this->fixtureWpdb->prefix,
            'CPMS_HCC_USER_ID'          => (string) $this->userAId,
            'CPMS_HCC_SLOT_ID'          => '0',
            'CPMS_HCC_PATIENT_ID'       => (string) $this->patientAId,
            'CPMS_HCC_HOLD_TOKEN'       => $token,
            'CPMS_HCC_IDEM_KEY'         => $idemKey,
            'CPMS_HCC_SESSION_TOKEN'    => (string) ($this->capturedTokens[$this->userAId] ?? ''),
            'CPMS_HCC_SESSION_JSON'     => (string) json_encode($this->capturedSessions[$this->userAId] ?? []),
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $fdEntries = @scandir('/proc/self/fd');
        if (is_array($fdEntries)) {
            foreach ($fdEntries as $entry) {
                if (is_string($entry) && ctype_digit($entry)) {
                    $fd = (int) $entry;
                    if ($fd > 2 && !isset($descriptors[$fd]) && false !== @readlink('/proc/self/fd/' . $fd)) {
                        $descriptors[$fd] = ['null'];
                    }
                }
            }
        }

        $process = @proc_open([PHP_BINARY, $workerPath], $descriptors, $pipes, $pluginRoot, $env);
        if (!is_resource($process) || !isset($pipes[0], $pipes[1], $pipes[2])) {
            throw new RuntimeException('failed to launch confirm worker process');
        }
        stream_set_blocking($pipes[1], true);
        stream_set_blocking($pipes[2], true);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * Blocking-read the worker stdout until it parks at the account-lock barrier.
     * Each fgets blocks until a line, EOF, or the stream timeout — no polling.
     *
     * @param array{process: resource, pipes: array<int, resource>} $worker
     */
    private function awaitAccountLockBarrier(array &$worker): int
    {
        stream_set_timeout($worker['pipes'][1], self::BARRIER_TIMEOUT_SEC);
        while (true) {
            $line = fgets($worker['pipes'][1]);
            if (false === $line) {
                $diag = $this->drainStderr($worker);
                $this->terminateWorker($worker);
                self::fail('worker did not reach the account-lock barrier (EOF/timeout); stderr=' . $diag);
            }
            $decoded = json_decode(trim($line), true);
            if (!is_array($decoded)) {
                continue;
            }
            $stage = (string) ($decoded['stage'] ?? '');
            if ('at_account_lock' === $stage) {
                return (int) ($decoded['connection_id'] ?? 0);
            }
            if ('done' === $stage) {
                $this->terminateWorker($worker);
                self::fail('worker finished before reaching the barrier: ' . trim($line));
            }
        }
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $worker
     */
    private function releaseWorker(array &$worker): void
    {
        $written = fwrite($worker['pipes'][0], "go\n");
        fflush($worker['pipes'][0]);
        self::assertSame(3, (int) $written, 'the launcher must write the go line to the worker stdin');
    }

    /**
     * Blocking-read the remaining stdout to EOF, then reap the exit code.
     *
     * @param array{process: resource, pipes: array<int, resource>} $worker
     * @return array{exit_code: int, payload: array<string, mixed>, stderr: string}
     */
    private function reapWorker(array &$worker): array
    {
        stream_set_timeout($worker['pipes'][1], self::EXIT_TIMEOUT_SEC);
        $lines = [];
        while (false !== ($line = fgets($worker['pipes'][1]))) {
            $trimmed = trim($line);
            if ('' !== $trimmed) {
                $lines[] = $trimmed;
            }
        }
        $stderr = (string) stream_get_contents($worker['pipes'][2]);
        foreach ([0, 1, 2] as $idx) {
            if (isset($worker['pipes'][$idx]) && is_resource($worker['pipes'][$idx])) {
                fclose($worker['pipes'][$idx]);
            }
        }
        $worker['pipes'] = [];
        $exitCode        = -1;
        if (isset($worker['process']) && is_resource($worker['process'])) {
            $exitCode           = (int) proc_close($worker['process']);
            $worker['process']  = null;
        }
        $last    = [] !== $lines ? json_decode((string) end($lines), true) : null;

        return [
            'exit_code' => $exitCode,
            'payload'   => is_array($last) ? $last : [],
            'stderr'    => trim($stderr),
        ];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>}|null $worker
     */
    private function terminateWorker(?array &$worker): void
    {
        if (!is_array($worker)) {
            return;
        }
        if (isset($worker['process']) && is_resource($worker['process'])) {
            @proc_terminate($worker['process'], 9);
            foreach ([0, 1, 2] as $idx) {
                if (isset($worker['pipes'][$idx]) && is_resource($worker['pipes'][$idx])) {
                    @fclose($worker['pipes'][$idx]);
                }
            }
            $worker['pipes']   = [];
            @proc_close($worker['process']);
            $worker['process'] = null;
        }
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $worker
     */
    private function drainStderr(array &$worker): string
    {
        if (isset($worker['pipes'][2]) && is_resource($worker['pipes'][2])) {
            stream_set_timeout($worker['pipes'][2], 2);
            return trim((string) stream_get_contents($worker['pipes'][2]));
        }

        return '';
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
