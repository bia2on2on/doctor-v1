<?php
/**
 * HOLD-GUARD-4 — DB unique guard: one active hold per (patient, slot).
 *
 * Product rule under test: a patient holds at most one active place of a slot,
 * while two different patients may hold two places of a capacity-2 slot. The
 * authority is the schema object added by migration 0033 (`active_hold`
 * generated column + UNIQUE `u_hold_active`), not a pre-read.
 *
 * ACTOR table (who drives each flow):
 *   flow 1  account A (patient A)            first hold, positive control
 *   flow 2  account B linked to patient A    second account, same subject
 *   flow 3  account A (patient A)            same-account replay
 *   flow 4  account A + account B            patients A and B, capacity 2
 *   flow 5  account A (patient A)            expired / released / converted rows
 *   flow 6  fixture INSERT on the harness    raw duplicate, no service involved
 *   flow 7  migration 0033 up() on fixture   preflight refusal, twice
 *   flow 8  BackupSqlDumper + loader         dump/load of a hold row
 *   flow 9  account A (patient A)            stale row of the same account
 *   flow 10 account B linked to patient A    stale row of another account
 *   flow 11 HoldsExpireHandler               job run after the stale close
 *
 * Each flow runs in an IsolatedSchema disposable database built from the real
 * migrations and dropped in tearDown(); no row reaches the shared WordPress
 * test database. Expiry is produced by a direct UPDATE of `expires_at` into the
 * past (no sleep). DDL appears only inside RealTableMigrations::withRealTables().
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Application\Jobs\HoldsExpireHandler;
use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use RuntimeException;
use Throwable;
use WP_UnitTestCase;

require_once __DIR__ . '/IsolatedSchema.php';
require_once __DIR__ . '/RealTableMigrations.php';

final class HoldDuplicateGuardTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use IsolatedSchema;

    private const TAKEN_MESSAGE = 'این نوبت پیش‌تر گرفته شده';

    protected function setUp(): void
    {
        parent::setUp();
        try {
            $this->createDisposableSchema('hgd');
        } catch (\PHPUnit\Framework\SkippedTest $skip) {
            if ('Linux' === PHP_OS_FAMILY) {
                self::fail('Linux runtime must create the disposable schema without skipping: ' . $skip->getMessage());
            }

            throw $skip;
        }
        $this->migrateDisposableSchema();
        $this->seedWpUsers();
        $this->seedOrganizationGraph();
        $this->seedPatientsAndLinks();
        $this->seedSessions([$this->userAId, $this->userBId]);
    }

    protected function tearDown(): void
    {
        try {
            $this->dropDisposableSchema();
        } finally {
            parent::tearDown();
        }
    }

    /** Flow 1 — positive control: the first hold of a patient on a free slot persists. */
    public function testFlow1FirstHoldOfAPatientOnAFreeSlotSucceeds(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(1, 0, $date);

        $hold = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);

        self::assertNotSame('', (string) ($hold['hold_token'] ?? ''), 'the first hold must return a token');
        self::assertSame(1, $this->heldCount($slotId), 'held_count after the first hold');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'active rows for the subject');
        self::assertSame(
            '1',
            (string) $this->fixtureDb()->fetchValue(
                'SELECT active_hold FROM %i WHERE slot_id = %d AND patient_id = %d',
                [$this->rawTable('cpms_slot_holds'), $slotId, $this->patientAId]
            ),
            'the generated column must mark the active row'
        );
    }

    /** Flow 2 — a second account for the same patient and slot is refused with 409 and no token. */
    public function testFlow2SecondAccountSamePatientAndSlotIsRefusedWith409(): void
    {
        $this->assertGuardObjectsExist();
        $this->linkAccountToPatient($this->userBId, $this->patientAId);
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(2, 0, $date);

        $first = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        self::assertNotSame('', (string) ($first['hold_token'] ?? ''));
        self::assertSame(1, $this->heldCount($slotId), 'fixture: one place taken before the second account');
        $this->bindSecondAccount($this->userBId, $this->patientAId, $this->userAId);

        $error = $this->holdFailure($this->userBId, $this->patientAId, $slotId, $date);

        self::assertSame('CLINIC_SLOT_TAKEN', $error->errorCode, 'error code for the second account');
        self::assertSame(409, $error->httpStatus, 'HTTP status for the second account');
        self::assertSame(self::TAKEN_MESSAGE, $error->getMessage(), 'operator-facing message');
        self::assertSame([], $error->data, 'a refused hold carries no token payload');
        self::assertSame(1, $this->heldCount($slotId), 'held_count must be unchanged by the refusal');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'still one active row for the subject');
        self::assertSame(
            1,
            (int) $this->fixtureDb()->fetchValue('SELECT COUNT(*) FROM %i WHERE slot_id = %d', [$this->rawTable('cpms_slot_holds'), $slotId]),
            'the refused account must leave no hold row behind'
        );
    }

    /** Flow 3 — same-account replay keeps the pre-PR reuse answer (BookingService :599-606). */
    public function testFlow3SameAccountReplayReturnsTheSameTokenWithoutANewRow(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(2, 0, $date);

        $first  = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $second = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);

        self::assertSame((string) $first['hold_token'], (string) $second['hold_token'], 'replay must reuse the token');
        self::assertSame(1, $this->heldCount($slotId), 'replay must not claim a second place');
        self::assertSame(
            1,
            (int) $this->fixtureDb()->fetchValue('SELECT COUNT(*) FROM %i WHERE slot_id = %d', [$this->rawTable('cpms_slot_holds'), $slotId]),
            'replay must not insert a second row'
        );
    }

    /** Flow 4 — two different patients hold two places of one capacity-2 slot. */
    public function testFlow4TwoDifferentPatientsShareACapacityTwoSlot(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(2, 0, $date);

        $holdA = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $holdB = $this->holdFor($this->userBId, $this->patientBId, $slotId, $date);

        self::assertNotSame('', (string) ($holdA['hold_token'] ?? ''));
        self::assertNotSame('', (string) ($holdB['hold_token'] ?? ''));
        self::assertNotSame((string) $holdA['hold_token'], (string) $holdB['hold_token'], 'two subjects, two tokens');
        self::assertSame(2, $this->heldCount($slotId), 'both places of the slot are held');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId));
        self::assertSame(1, $this->activeRows($slotId, $this->patientBId));
    }

    /** Flow 5 — expired, released and converted rows leave room for a new hold of the same subject. */
    public function testFlow5NonActiveRowsLeaveRoomForANewHoldOfTheSamePatient(): void
    {
        $this->assertGuardObjectsExist();
        $date = $this->futureDate();
        // u_slot (0001 :199) is UNIQUE (clinician_id, slot_date, slot_time) and the
        // fixture helper fixes slot_time at 09:00:00 (IsolatedSchema :684), so the
        // three cases of this flow use three dates of the same clinician.
        $releasedDate  = gmdate('Y-m-d', time() + 5 * 86400);
        $convertedDate = gmdate('Y-m-d', time() + 6 * 86400);

        // expired: produced by the real minute job on a backdated active row.
        $expiredSlot = $this->insertSlot(1, 0, $date);
        $expiredHold = $this->holdFor($this->userAId, $this->patientAId, $expiredSlot, $date);
        $expiredId   = $this->holdIdByToken((string) $expiredHold['hold_token']);
        $this->backdateHold($expiredId);
        // The test bootstrap rewrites the marked START TRANSACTION of the handler
        // into a SAVEPOINT (integration-bootstrap :310-315), so the job runs inside
        // an open transaction on this connection, as HoldFractionalReleaseTest :127-130 does.
        $freed = $this->transactionalCommit(
            $this->fixtureWpdb,
            fn (): int => (new HoldsExpireHandler($this->fixtureDb()))([])
        );
        self::assertSame(1, $freed, 'fixture: the job closed the backdated row');
        self::assertSame('expired', $this->holdStatus($expiredId), 'fixture: row is expired before the new hold');
        self::assertSame(0, $this->heldCount($expiredSlot), 'fixture: capacity returned by the job');

        // released / converted: DB state as the production transitions leave it
        // (BookingService :1223 and :1156); held_count already returned.
        $releasedSlot = $this->insertSlot(1, 0, $releasedDate);
        $releasedId   = $this->fixtureHold($releasedSlot, $this->userAId, $this->patientAId, 'released');
        $convertedSlot = $this->insertSlot(1, 0, $convertedDate);
        $convertedId   = $this->fixtureHold($convertedSlot, $this->userAId, $this->patientAId, 'converted');
        self::assertSame('released', $this->holdStatus($releasedId));
        self::assertSame('converted', $this->holdStatus($convertedId));

        foreach ([[$expiredSlot, $expiredId, 'expired', $date], [$releasedSlot, $releasedId, 'released', $releasedDate], [$convertedSlot, $convertedId, 'converted', $convertedDate]] as [$slotId, $oldId, $status, $slotDate]) {
            $again = $this->holdFor($this->userAId, $this->patientAId, $slotId, $slotDate);
            self::assertNotSame('', (string) ($again['hold_token'] ?? ''), 'a new hold must succeed after ' . $status);
            self::assertSame($status, $this->holdStatus($oldId), 'the ' . $status . ' row keeps its status');
            self::assertSame(1, $this->heldCount($slotId), 'held_count after the new hold on the ' . $status . ' slot');
            self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'one active row after ' . $status);
        }
    }

    /** Flow 6 — the database itself refuses a second active row for one patient and slot. */
    public function testFlow6RawSecondActiveRowIsRefusedByTheDatabase(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(2, 0, $date);
        $holds  = $this->rawTable('cpms_slot_holds');

        $firstId = $this->fixtureHold($slotId, $this->userAId, $this->patientAId, 'active');
        self::assertGreaterThan(0, $firstId, 'fixture: the first active row must exist');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'fixture: one active row before the raw duplicate');

        $suppressed = $this->fixtureWpdb->suppress_errors(true);
        $accepted   = $this->fixtureWpdb->insert(
            $holds,
            [
                'clinic_id'         => $this->clinicId,
                'slot_id'           => $slotId,
                'holder_wp_user_id' => $this->userBId,
                'patient_id'        => $this->patientAId,
                'token'             => 'tok-hgd-' . bin2hex(random_bytes(8)),
                'expires_at'        => gmdate('Y-m-d H:i:s', time() + 600) . '.000',
                'status'            => 'active',
                'created_at'        => gmdate('Y-m-d H:i:s') . '.000',
            ]
        );
        $error = (string) $this->fixtureWpdb->last_error;
        $this->fixtureWpdb->suppress_errors($suppressed);

        self::assertFalse($accepted, 'the raw duplicate INSERT must be refused; error=' . $error);
        self::assertStringContainsString('Duplicate entry', $error, 'server error text');
        self::assertStringContainsString('u_hold_active', $error, 'the refusing index must be the hold guard');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'still one active row after the refusal');
    }

    /** Flow 7 — migration preflight refuses duplicate active groups, changes nothing, refuses again. */
    public function testFlow7MigrationPreflightRefusesDuplicateActiveGroupsAndChangesNothing(): void
    {
        $this->assertGuardObjectsExist();
        $date      = $this->futureDate();
        $slotId    = $this->insertSlot(2, 0, $date);
        $db        = $this->fixtureDb();
        $migration = $this->guardMigration();

        $this->withRealTables(function () use ($db, $migration, $slotId): void {
            // Build the pre-0033 table shape with the migration's own down().
            ($migration['down'])($db);
            self::assertSame([false, false], $this->guardObjectFlags(), 'fixture: guard objects removed before the preflight');

            $firstId  = $this->fixtureHold($slotId, $this->userAId, $this->patientAId, 'active');
            $secondId = $this->fixtureHold($slotId, $this->userBId, $this->patientAId, 'active');
            self::assertSame(2, $this->activeRows($slotId, $this->patientAId), 'fixture: two active rows for one subject');

            $messages = [];
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                $caught = null;
                try {
                    ($migration['up'])($db);
                } catch (Throwable $failure) {
                    $caught = $failure;
                }
                self::assertInstanceOf(RuntimeException::class, $caught, 'preflight attempt ' . $attempt . ' must refuse');
                $messages[] = $caught->getMessage();
                self::assertStringContainsString('Migration 0033 aborted', $caught->getMessage());
                self::assertStringContainsString('wait one minute and re-run', $caught->getMessage());
                self::assertStringContainsString('No data was changed.', $caught->getMessage());
                self::assertSame([false, false], $this->guardObjectFlags(), 'no DDL after refusal ' . $attempt);
                self::assertSame(2, $this->activeRows($slotId, $this->patientAId), 'rows untouched after refusal ' . $attempt);
                self::assertSame('active', $this->holdStatus($firstId));
                self::assertSame('active', $this->holdStatus($secondId));
            }
            self::assertSame($messages[0], $messages[1], 'the refusal is repeatable with the same operator text');

            // Positive control: with the duplicate closed the same up() applies both objects.
            $db->query('DELETE FROM %i WHERE id = %d', [$this->rawTable('cpms_slot_holds'), $secondId]);
            ($migration['up'])($db);
            self::assertSame([true, true], $this->guardObjectFlags(), 'up() must apply the guard once the duplicate is closed');
        });
    }

    /** Flow 8 — dump and load carry the hold row without naming the generated column. */
    public function testFlow8DumpAndLoadCarryHoldRowsWithoutTheGeneratedColumn(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(1, 0, $date);
        $hold   = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $holdId = $this->holdIdByToken((string) $hold['hold_token']);
        $db     = $this->fixtureDb();
        $holds  = $this->rawTable('cpms_slot_holds');
        $file   = sys_get_temp_dir() . '/cpms-hgd-dump-' . bin2hex(random_bytes(6)) . '.sql';

        try {
            // Dumper :54 and loader :102 open a marked transaction that the test
            // bootstrap turns into a SAVEPOINT, so both run inside an open
            // transaction on this connection (HoldFractionalReleaseTest :127-130).
            $this->transactionalCommit(
                $this->fixtureWpdb,
                static fn (): array => (new BackupSqlDumper($db))->dumpToFile($file)
            );
            self::assertFileExists($file);
            $dump = (string) file_get_contents($file);

            $matched = preg_match('/INSERT INTO `' . preg_quote($holds, '/') . '` \(([^)]*)\) VALUES/', $dump, $match);
            self::assertSame(1, $matched, 'the dump must carry the hold row');
            $columns = (string) $match[1];
            self::assertStringNotContainsString('active_hold', $columns, 'dumped hold columns: ' . $columns);
            self::assertStringContainsString('patient_id', $columns, 'the subject column stays in the dump');
            self::assertStringContainsString('GENERATED', $dump, 'the schema definition keeps the generated column');

            $version = (string) $db->fetchValue('SELECT MAX(version) FROM %i', [$this->rawTable('cpms_schema_migrations')]);
            $this->emptyFixtureTarget();
            self::assertSame(
                0,
                (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [$holds]),
                'fixture: the target hold table is empty before the load'
            );

            $loader = new RestoreTableLoader($db);
            $plan   = $loader->preflight(new RestoreDumpReader($file), $version);
            $this->transactionalCommit(
                $this->fixtureWpdb,
                static function () use ($loader, $plan, $file): void {
                    $loader->load($plan, new RestoreDumpReader($file));
                }
            );

            $row = $db->fetchRow('SELECT status, active_hold, patient_id FROM %i WHERE id = %d', [$holds, $holdId]);
            self::assertIsArray($row, 'the hold row must be back after the load');
            self::assertSame('active', (string) $row['status'], 'loaded status');
            self::assertSame('1', (string) $row['active_hold'], 'the engine recomputed the generated column on load');
            self::assertSame((string) $this->patientAId, (string) $row['patient_id'], 'loaded subject');
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** Flow 9 — a stale active row of the same account is closed before the new hold. */
    public function testFlow9StaleRowOfTheSameAccountIsClosedBeforeTheNewHold(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(1, 0, $date);

        $first = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $oldId = $this->holdIdByToken((string) $first['hold_token']);
        $this->backdateHold($oldId);
        self::assertSame('active', $this->holdStatus($oldId), 'fixture: the stale row is still active');
        self::assertSame(1, $this->heldCount($slotId), 'fixture: the stale row still holds the place');

        $again = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);

        self::assertNotSame('', (string) ($again['hold_token'] ?? ''), 'the new hold must succeed');
        self::assertNotSame((string) $first['hold_token'], (string) $again['hold_token'], 'a fresh token is minted');
        self::assertSame('expired', $this->holdStatus($oldId), 'the stale row must be closed');
        self::assertSame(1, $this->heldCount($slotId), 'capacity returned once and claimed once');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'one active row for the subject');
    }

    /** Flow 10 — a stale active row of another account is closed before the new hold. */
    public function testFlow10StaleRowOfAnotherAccountIsClosedBeforeTheNewHold(): void
    {
        $this->assertGuardObjectsExist();
        $this->linkAccountToPatient($this->userBId, $this->patientAId);
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(1, 0, $date);

        $first = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $oldId = $this->holdIdByToken((string) $first['hold_token']);
        $this->backdateHold($oldId);
        self::assertSame('active', $this->holdStatus($oldId), 'fixture: the other account row is still active');
        self::assertSame(1, $this->heldCount($slotId), 'fixture: the place is still held');
        $this->bindSecondAccount($this->userBId, $this->patientAId, $this->userAId);

        $other = $this->holdFor($this->userBId, $this->patientAId, $slotId, $date);

        self::assertNotSame('', (string) ($other['hold_token'] ?? ''), 'the other account must get a hold');
        self::assertSame('expired', $this->holdStatus($oldId), 'the other account row must be closed');
        self::assertSame(1, $this->heldCount($slotId), 'capacity returned once and claimed once');
        self::assertSame(1, $this->activeRows($slotId, $this->patientAId), 'one active row for the subject');
        self::assertSame(
            (string) $this->userBId,
            (string) $this->fixtureDb()->fetchValue(
                "SELECT holder_wp_user_id FROM %i WHERE slot_id = %d AND status = 'active'",
                [$this->rawTable('cpms_slot_holds'), $slotId]
            ),
            'the surviving active row belongs to the second account'
        );
    }

    /** Flow 11 — the minute job after the stale close does not return the capacity twice. */
    public function testFlow11ExpireJobAfterTheStaleCloseLeavesHeldCountUnchanged(): void
    {
        $this->assertGuardObjectsExist();
        $date   = $this->futureDate();
        $slotId = $this->insertSlot(1, 0, $date);

        $first = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $oldId = $this->holdIdByToken((string) $first['hold_token']);
        $this->backdateHold($oldId);
        $again = $this->holdFor($this->userAId, $this->patientAId, $slotId, $date);
        $newId = $this->holdIdByToken((string) $again['hold_token']);
        self::assertSame('expired', $this->holdStatus($oldId), 'fixture: the stale row was closed by hold()');
        self::assertSame(1, $this->heldCount($slotId), 'fixture: held_count before the job run');

        $freed = (new HoldsExpireHandler($this->fixtureDb()))([]);

        self::assertSame(0, $freed, 'the job must find no row to close');
        self::assertSame(1, $this->heldCount($slotId), 'held_count after the job run');
        self::assertSame('active', $this->holdStatus($newId), 'the new hold stays active');
    }

    // ---------------------------------------------------------------- helpers

    private function fixtureDb(): CpmsDb
    {
        return new CpmsDb($this->fixtureWpdb);
    }

    private function futureDate(): string
    {
        return gmdate('Y-m-d', time() + 4 * 86400);
    }

    /** @return array{0: bool, 1: bool} column present, index present */
    private function guardObjectFlags(): array
    {
        $db    = $this->fixtureDb();
        $holds = $this->rawTable('cpms_slot_holds');

        return [
            $db->fetchRow('SHOW COLUMNS FROM %i LIKE %s', [$holds, 'active_hold']) !== null,
            $db->fetchRow('SHOW INDEX FROM %i WHERE Key_name = %s', [$holds, 'u_hold_active']) !== null,
        ];
    }

    private function assertGuardObjectsExist(): void
    {
        self::assertSame(
            [true, true],
            $this->guardObjectFlags(),
            'fixture: migration 0033 must have added active_hold and u_hold_active to the isolated schema'
        );
    }

    /** @return array<string, mixed> */
    private function guardMigration(): array
    {
        $path = rtrim((string) constant('CPMS_PLUGIN_DIR'), '/') . '/src/Migrations/2026_11_20_0033_hold_active_unique_guard.php';
        self::assertFileExists($path, 'the migration under test must exist');
        $migration = require $path;
        self::assertIsArray($migration);
        self::assertSame('2026_11_20_0033', (string) $migration['version']);

        return $migration;
    }

    /** Second account linked to the same patient record (link row only). */
    private function linkAccountToPatient(int $userId, int $patientId): void
    {
        $db     = $this->fixtureDb();
        $now    = gmdate('Y-m-d H:i:s');
        $mobile = (string) $db->fetchValue('SELECT mobile FROM %i WHERE id = %d', [$this->rawTable('cpms_patients'), $patientId]);
        self::assertNotSame('', $mobile, 'fixture: the shared patient must carry a mobile');

        $this->insertRow($this->fixtureWpdb, $this->rawTable('cpms_patient_user_links'), [
            'clinic_id'      => $this->clinicId,
            'patient_id'     => $patientId,
            'wp_user_id'     => $userId,
            'mobile_at_link' => $mobile,
            'is_primary'     => 0,
            'linked_at'      => $now,
        ]);
    }

    /**
     * Hand the live binding of one patient to the second account, then record the
     * session proofs hold() requires. PatientLoginRepository :343-350 refuses a
     * competing live binding (u_pl_live), so the first account severs its own
     * binding through the production API before the second one is created; the
     * hold row of the first account is left as it is.
     */
    private function bindSecondAccount(int $userId, int $patientId, int $previousUserId): void
    {
        $db     = $this->fixtureDb();
        $logins = new PatientLoginRepository($db);
        self::assertTrue(
            $logins->sever_binding($previousUserId, $this->clinicId, $patientId),
            'fixture: the first account must release the live binding of the shared patient'
        );

        $mobile = (string) $db->fetchValue('SELECT mobile FROM %i WHERE id = %d', [$this->rawTable('cpms_patients'), $patientId]);
        $token  = $this->capturedTokens[$userId];
        $binding = $logins->upsert_active_binding($userId, $this->clinicId, $patientId, $db->nowUtcSql());
        $proofStore = new PatientSessionProofStore();
        $proofStore->record_mobile_proof($userId, $mobile, null, $token);
        $proofStore->record_binding_proof($userId, $this->clinicId, $patientId, (int) $binding['id'], (string) $binding['verified_at'], null, $token);
        $this->capturedSessions[$userId] = (array) \WP_Session_Tokens::get_instance($userId)->get($token);
    }

    /** @return array<string, mixed> */
    private function holdFor(int $userId, int $patientId, int $slotId, string $date): array
    {
        $stack = $this->stackOn($this->fixtureWpdb, true, $userId, $this->capturedSessions[$userId]);

        return (array) $this->transactionalCommit(
            $this->fixtureWpdb,
            fn (): array => $stack['service']->hold($userId, $this->clinicianId, $date, '09:00:00', $slotId, $patientId)
        );
    }

    private function holdFailure(int $userId, int $patientId, int $slotId, string $date): BookingException
    {
        $stack  = $this->stackOn($this->fixtureWpdb, true, $userId, $this->capturedSessions[$userId]);
        $caught = null;
        try {
            $this->transactionalCommit(
                $this->fixtureWpdb,
                fn (): array => $stack['service']->hold($userId, $this->clinicianId, $date, '09:00:00', $slotId, $patientId)
            );
        } catch (BookingException $error) {
            $caught = $error;
        }
        self::assertInstanceOf(BookingException::class, $caught, 'the second account must be refused by hold()');

        return $caught;
    }

    private function heldCount(int $slotId): int
    {
        return (int) $this->fixtureDb()->fetchValue('SELECT held_count FROM %i WHERE id = %d', [$this->rawTable('cpms_schedule_slots'), $slotId]);
    }

    private function activeRows(int $slotId, int $patientId): int
    {
        return (int) $this->fixtureDb()->fetchValue(
            "SELECT COUNT(*) FROM %i WHERE slot_id = %d AND patient_id = %d AND status = 'active'",
            [$this->rawTable('cpms_slot_holds'), $slotId, $patientId]
        );
    }

    private function holdStatus(int $holdId): string
    {
        return (string) $this->fixtureDb()->fetchValue('SELECT status FROM %i WHERE id = %d', [$this->rawTable('cpms_slot_holds'), $holdId]);
    }

    private function holdIdByToken(string $token): int
    {
        $id = (int) $this->fixtureDb()->fetchValue('SELECT id FROM %i WHERE token = %s', [$this->rawTable('cpms_slot_holds'), $token]);
        self::assertGreaterThan(0, $id, 'fixture: the hold row must exist for its token');

        return $id;
    }

    /** Expiry by data, not by waiting: move expires_at one hour into the past. */
    private function backdateHold(int $holdId): void
    {
        $changed = $this->fixtureDb()->execute(
            'UPDATE %i SET expires_at = %s WHERE id = %d',
            [$this->rawTable('cpms_slot_holds'), gmdate('Y-m-d H:i:s', time() - 3600) . '.000', $holdId]
        );
        self::assertSame(1, $changed, 'fixture: the backdate must touch exactly the intended row');
    }

    private function fixtureHold(int $slotId, int $userId, int $patientId, string $status): int
    {
        $this->insertRow($this->fixtureWpdb, $this->rawTable('cpms_slot_holds'), [
            'clinic_id'         => $this->clinicId,
            'slot_id'           => $slotId,
            'holder_wp_user_id' => $userId,
            'patient_id'        => $patientId,
            'token'             => 'tok-hgd-' . bin2hex(random_bytes(8)),
            'expires_at'        => gmdate('Y-m-d H:i:s', time() + 600) . '.000',
            'status'            => $status,
            'created_at'        => gmdate('Y-m-d H:i:s') . '.000',
        ]);
        $id = (int) $this->fixtureWpdb->insert_id;
        self::assertGreaterThan(0, $id, 'fixture: the hold row must persist');

        return $id;
    }

    /** Empty the disposable target without DDL, keeping the ledger the loader reads. */
    private function emptyFixtureTarget(): void
    {
        $db   = $this->fixtureDb();
        $keep = [$this->rawTable('cpms_schema_migrations'), $this->rawTable('cpms_audit_seq')];
        $rows = $db->fetchAll(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND TABLE_NAME LIKE %s',
            [$db->esc_like($this->fixtureWpdb->prefix . 'cpms_') . '%']
        );
        self::assertNotSame([], $rows, 'fixture: the disposable schema must carry CPMS tables');
        self::assertTrue((bool) $db->query('SET FOREIGN_KEY_CHECKS = 0'));
        foreach ($rows as $row) {
            $table = (string) $row['table_name'];
            if (in_array($table, $keep, true)) {
                continue;
            }
            self::assertTrue((bool) $db->query('DELETE FROM %i', [$table]), 'clearing ' . $table);
        }
        self::assertTrue((bool) $db->query('SET FOREIGN_KEY_CHECKS = 1'));
    }
}
