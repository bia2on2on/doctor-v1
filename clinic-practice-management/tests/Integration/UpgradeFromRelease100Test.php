<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Upgrade path from Release 1.0 (commit 110a3bca) to the current schema head.
 *
 * The upgrade under test is the operator action "replace the plugin files with
 * the newer build": the stored ledger is at 2026_10_31_0031, the code ships
 * 2026_11_20_0032 and 2026_11_20_0033, and the migrator has to finish the
 * upgrade on a populated Clinic without touching the rows that already exist.
 *
 * Cells:
 *  (a) rollback to 2026_10_31_0031, then migrate: seeded ids survive, the
 *      patient-login table and the hold guard objects appear, the second run is
 *      a no-op.
 *  (b) delete ONLY the 0033 ledger row, then migrate: the guard re-applies with
 *      no duplicate object and the next run is a no-op.
 *  (c) remove one cpms_* capability from the manager role, then register: the
 *      capability is restored and a role outside the five CPMS roles is left
 *      as it was.
 *
 * DDL (migrate / rollbackOne) runs only inside withRealTables(), following the
 * established UpgradeSafetyTest pattern; the rollback loop below is the same
 * one-step-at-a-time rollbackOne() loop that test already uses, kept local so
 * the older file stays untouched.
 */
final class UpgradeFromRelease100Test extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const UPGRADE_FROM_VERSION = '2026_10_31_0031';
    private const PATIENT_LOGINS_VERSION = '2026_11_20_0032';
    private const HOLD_GUARD_VERSION = '2026_11_20_0033';
    // CPMS-20261224-065 (combined tree) — schema-head expectation updated, no method
    // deleted and no assertion removed. OLD: '2026_12_24_0035'. NEW: '2026_12_25_0038', because this combine
    // delivers 0035 (building practices, CPMS-20261224-030e), 0037 (recall and
    // pattern SMS, CPMS-20261224-052) and 0038 (clinic holidays,
    // CPMS-20261224-059), and 0038 is the last of the three.
    // CPMS-20261224-086: OLD 0038; NEW 0039 after adding the payment method enum value.
    private const HEAD_VERSION = '2026_12_26_0039';

    private bool $didDdl = false;

    private int $userId = 0;
    private int $clinicId = 0;
    private int $organizationId = 0;
    private int $locationId = 0;
    private int $clinicianId = 0;
    private int $patientId = 0;
    private int $slotId = 0;
    private int $holdId = 0;

    private string $foreignRoleKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->didDdl = false;

        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion(), 'fixture: the schema starts at the head');

        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        delete_transient('cpms_migrate_lock');
        delete_transient('cpms_activation_redirect_uid');

        $db = App::db();
        $now = $db->nowUtcSql();
        $unique = bin2hex(random_bytes(4));

        self::assertTrue(
            $db->insert('cpms_organizations', [
                'name' => 'Upgrade100 Org ' . $unique,
                'slug' => 'upg100-org-' . $unique,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ])
        );
        $this->organizationId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->organizationId);

        self::assertTrue(
            $db->insert('cpms_clinics', [
                'name' => 'Upgrade100 Clinic ' . $unique,
                'slug' => 'upg100-clinic-' . $unique,
                'timezone' => 'Asia/Tehran',
                'organization_id' => $this->organizationId,
                'created_at' => $now,
                'updated_at' => $now,
            ])
        );
        $this->clinicId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->clinicId);

        self::assertTrue(
            $db->insert('cpms_locations', [
                'clinic_id' => $this->clinicId,
                'name' => 'Upgrade100 Location ' . $unique,
                'slug' => 'upg100-loc-' . $unique,
                'timezone' => 'Asia/Tehran',
                'is_primary' => 1,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])
        );
        $this->locationId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->locationId);

        self::assertTrue(
            $db->insert('cpms_clinicians', [
                'clinic_id' => $this->clinicId,
                'full_name' => 'Dr Upgrade100 ' . $unique,
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])
        );
        $this->clinicianId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->clinicianId);

        $this->userId = (int) self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->userId);
        // One membership per (Clinic, user): the manager preset carries CONFIG,
        // which the profile write below requires.
        cpms_test_seed_membership($this->userId, $this->clinicId, RolesAndCapabilities::ROLE_MANAGER);
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId)->withOrganization($this->organizationId));

        // Patient through the real service (the Release 1.0 row that the
        // upgrade has to carry over).
        $created = App::patientService()->create(
            [
                'first_name' => 'Upgrade',
                'last_name' => 'Release100',
                'mobile' => '0912' . (string) random_int(1000000, 9999999),
            ],
            $this->userId
        );
        $this->patientId = (int) $created['id'];
        self::assertGreaterThan(0, $this->patientId, 'fixture: the service must persist the patient');

        // Clinic data through the real service (CONFIG-authorized profile write).
        App::clinic_profile_service()->updateProfile($this->userId, $this->clinicId, [
            'name' => 'Upgrade100 Clinic renamed ' . $unique,
            'address' => 'Upgrade100 address',
            'phone' => '02112345678',
        ]);

        // Slot + hold rows are fixtures on purpose: BookingService::hold() needs
        // a two-proof patient session, and the login/proof path depends on
        // cpms_patient_logins, which a Release 1.0 database does not have yet.
        // The migration guard itself only reads cpms_slot_holds, so one active
        // row of the seeded patient on the seeded slot is the honest fixture.
        self::assertTrue(
            $db->insert('cpms_schedule_slots', [
                'clinic_id' => $this->clinicId,
                'location_id' => $this->locationId,
                'clinician_id' => $this->clinicianId,
                'slot_date' => '2026-12-01',
                'slot_time' => '09:00:00',
                'duration_min' => 30,
                'capacity' => 1,
                'booked_count' => 0,
                'held_count' => 1,
                'is_open' => 1,
                'generated_from' => 'manual',
                'created_at' => $now,
                'updated_at' => $now,
            ])
        );
        $this->slotId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->slotId);

        self::assertTrue(
            $db->insert('cpms_slot_holds', [
                'clinic_id' => $this->clinicId,
                'slot_id' => $this->slotId,
                'holder_wp_user_id' => $this->userId,
                'holder_mobile' => '0912' . (string) random_int(1000000, 9999999),
                'patient_id' => $this->patientId,
                'token' => 'upg100-' . bin2hex(random_bytes(8)),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + 600) . '.000',
                'status' => 'active',
                'created_at' => $now,
            ])
        );
        $this->holdId = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $this->holdId);

        // A Release 1.0 site carries the shipped role templates (no admin
        // override option), which is what cell (c) restores against.
        delete_option(RolesAndCapabilities::OPTION_OVERRIDE);
        RolesAndCapabilities::register();
    }

    protected function tearDown(): void
    {
        try {
            RolesAndCapabilities::register();
            if ($this->foreignRoleKey !== '') {
                remove_role($this->foreignRoleKey);
                $this->foreignRoleKey = '';
            }

            if ($this->didDdl) {
                $this->withRealTables(static fn (): array => App::migrations()->migrate());
            }

            $this->deleteSeededRows();

            if ($this->didDdl) {
                App::db()->query('COMMIT');
            }

            App::resetScope();
            ScopeContext::clear();
            Settings::flushCache();
            delete_transient('cpms_migrate_lock');
            delete_transient('cpms_activation_redirect_uid');
            wp_set_current_user(0);
        } finally {
            parent::tearDown();
        }
    }

    /**
     * (a) Release 1.0 schema (0031) upgraded by the shipped migrator.
     *
     * Reached guard: src/Migrations/2026_11_20_0032_patient_logins.php:25
     *   (CREATE TABLE IF NOT EXISTS {$logins}) and
     * src/Migrations/2026_11_20_0033_hold_active_unique_guard.php:73 and :79
     *   (ADD COLUMN active_hold / ADD UNIQUE KEY u_hold_active), both reached
     *   because the 0031 rollback dropped the two objects first.
     *
     * Fails without: the 0032 create (the login table is absent and the
     * emptiness assertion has nothing to read), the 0033 ALTERs (the guard
     * objects stay absent), the ledger dedupe in
     * src/Migrations/MigrationRunner.php:97 (the second migrate() run would
     * return the versions again instead of an empty list), or an upgrade that
     * wrote to cpms_slot_holds: the held row must keep its clinic, slot and
     * patient association, which a NULL patient_id would break.
     */
    public function testARelease100SchemaUpgradesToHeadAndKeepsSeededRows(): void
    {
        $db = App::db();
        $this->didDdl = true;

        $patientBefore = $this->patientRow($db, $this->patientId);
        $clinicBefore = $this->clinicRow($db, $this->clinicId);
        $holdBefore = $this->holdRow($db, $this->holdId);
        self::assertNotNull($patientBefore, 'fixture: the seeded patient exists before the upgrade');
        self::assertNotNull($clinicBefore, 'fixture: the seeded Clinic exists before the upgrade');
        self::assertNotNull($holdBefore, 'fixture: the seeded hold exists before the upgrade');

        // Full row of the real hold table, so the association the fixture set
        // (Clinic, slot, patient) is compared after the upgrade instead of the
        // token alone. active_hold and patient_id come from 0033 and 0022.
        $holdColumnsBefore = $this->holdAllColumns($db, $this->holdId);
        self::assertNotNull($holdColumnsBefore, 'fixture: the full hold row must be readable before the upgrade');
        foreach (['id', 'clinic_id', 'slot_id', 'patient_id', 'token', 'status'] as $column) {
            self::assertArrayHasKey($column, $holdColumnsBefore, 'fixture: the hold row carries ' . $column);
        }
        self::assertNotNull($holdColumnsBefore['clinic_id'], 'fixture: the seeded hold carries its Clinic association');
        self::assertNotNull($holdColumnsBefore['slot_id'], 'fixture: the seeded hold carries its slot association');
        self::assertNotNull($holdColumnsBefore['patient_id'], 'fixture: the seeded hold carries its patient association');
        self::assertSame($this->clinicId, (int) $holdColumnsBefore['clinic_id'], 'fixture: the hold belongs to the seeded Clinic');
        self::assertSame($this->slotId, (int) $holdColumnsBefore['slot_id'], 'fixture: the hold belongs to the seeded slot');
        self::assertSame($this->patientId, (int) $holdColumnsBefore['patient_id'], 'fixture: the hold belongs to the seeded patient');

        // The positive state the absence assertions below need to be meaningful:
        // the login table and the guard objects exist before the rollback.
        self::assertSame(1, $this->tableCount($db, 'cpms_patient_logins'), 'fixture: the login table exists before the rollback');
        self::assertSame([true, true], $this->guardObjectFlags($db), 'fixture: the guard objects exist before the rollback');

        $this->withRealTables(function () use ($db, $patientBefore, $clinicBefore, $holdBefore, $holdColumnsBefore): void {
            $this->rollbackToVersion(self::UPGRADE_FROM_VERSION);
            self::assertSame(self::UPGRADE_FROM_VERSION, App::migrations()->currentVersion());
            self::assertSame(
                0,
                $this->tableCount($db, 'cpms_patient_logins'),
                'fixture: a Release 1.0 database has no cpms_patient_logins table'
            );
            self::assertSame([false, false], $this->guardObjectFlags($db), 'fixture: a Release 1.0 database has no hold guard objects');

            $applied = App::migrations()->migrate();

            // CPMS-20261224-065 (combined tree) — migration-sequence expectation updated.
            // OLD: [PATIENT_LOGINS, HOLD_GUARD, '2026_11_20_0034', HEAD_VERSION(=0035)].
            // NEW: the same three plus 0035, 0037, 0038 and 0039 in runner order, ending at the
            // combined head. The seeded-row assertions around this line are unchanged.
            self::assertSame(
                [
                    self::PATIENT_LOGINS_VERSION,
                    self::HOLD_GUARD_VERSION,
                    '2026_11_20_0034',
                    '2026_12_24_0035',
                    '2026_12_24_0037',
                    '2026_12_25_0038',
                    self::HEAD_VERSION,
                ],
                $applied
            );
            self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
            self::assertFalse(App::migrations()->has_pending_migrations());

            // Seeded rows keep their ids and their content.
            self::assertSame($patientBefore, $this->patientRow($db, $this->patientId));
            self::assertSame($clinicBefore, $this->clinicRow($db, $this->clinicId));
            self::assertSame(1, (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_patients') . ' WHERE id = %d AND clinic_id = %d',
                [$this->patientId, $this->clinicId]
            ));

            // 0032 created the login table; a Release 1.0 patient has no login row.
            self::assertSame(
                $db->table('cpms_patient_logins'),
                $db->fetchValue('SHOW TABLES LIKE %s', [$db->table('cpms_patient_logins')])
            );
            self::assertSame(
                0,
                (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_patient_logins')),
                'the table the upgrade creates starts with no row'
            );
            self::assertNotNull(
                $db->fetchRow('SHOW INDEX FROM ' . $db->table('cpms_patient_logins') . ' WHERE Key_name = %s', ['u_pl_bind']),
                'the login table carries its published unique key'
            );

            // 0033 created the generated column and the unique index.
            self::assertSame([true, true], $this->guardObjectFlags($db));
            $column = $db->fetchRow('SHOW COLUMNS FROM ' . $db->table('cpms_slot_holds') . ' LIKE %s', ['active_hold']);
            self::assertNotNull($column, 'the active_hold column must exist after the upgrade');
            self::assertStringContainsString('tinyint', strtolower((string) $column['Type']));
            self::assertSame(
                ['active_hold', 'patient_id', 'slot_id'],
                $this->indexColumns($db, 'u_hold_active'),
                'the unique index covers the hold identity in the published order'
            );
            self::assertSame(
                [0, 0, 0],
                $this->indexUniqueness($db, 'u_hold_active'),
                'each column of u_hold_active belongs to one unique index'
            );

            // The pre-existing active hold stays, keeps its Clinic/slot/patient
            // association, and the engine recomputes the generated column.
            $holdAfter = $this->holdRow($db, $this->holdId);
            self::assertNotNull($holdAfter, 'the seeded hold must survive the upgrade');
            self::assertSame('active', (string) $holdAfter['status']);
            self::assertSame('1', (string) $holdAfter['active_hold']);
            self::assertSame((string) $holdBefore['token'], (string) $holdAfter['token']);

            $holdColumnsAfter = $this->holdAllColumns($db, $this->holdId);
            self::assertNotNull($holdColumnsAfter, 'the full hold row must be readable after the upgrade');
            foreach (['clinic_id', 'slot_id', 'patient_id'] as $column) {
                self::assertNotNull($holdColumnsAfter[$column] ?? null, 'the upgraded hold keeps ' . $column);
                self::assertSame(
                    $holdColumnsBefore[$column],
                    $holdColumnsAfter[$column],
                    'the upgrade must not change the hold association column ' . $column
                );
            }
            self::assertSame($this->clinicId, (int) $holdColumnsAfter['clinic_id'], 'the hold still belongs to the seeded Clinic');
            self::assertSame($this->slotId, (int) $holdColumnsAfter['slot_id'], 'the hold still belongs to the seeded slot');
            self::assertSame($this->patientId, (int) $holdColumnsAfter['patient_id'], 'the hold still belongs to the seeded patient');

            // Second run is a no-op.
            self::assertSame([], App::migrations()->migrate());
            self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
            self::assertSame($patientBefore, $this->patientRow($db, $this->patientId));
            self::assertSame([true, true], $this->guardObjectFlags($db));
        });
    }

    /**
     * (b) Only the 0033 ledger row is missing; the migrator re-applies it.
     *
     * Reached guard: src/Migrations/2026_11_20_0033_hold_active_unique_guard.php:50
     *   (the early return when both guard objects are already present, so the
     *   re-apply writes the ledger row without a second ALTER).
     *
     * Fails without: the SHOW COLUMNS / SHOW INDEX reads at :47-48 — if either
     * reported nothing, the early return would not be taken and the re-apply
     * would try to ADD an existing object, ending in an error instead of the
     * single ledger row; and without the ledger insert at
     * src/Migrations/MigrationRunner.php:115 the version would stay pending.
     * Removing the early return alone does not change the outcome: the
     * per-object checks at :71 and :77 skip the same two ALTERs.
     */
    public function testBDeletedHoldGuardLedgerRowReappliesOnceAndStaysAtHead(): void
    {
        $db = App::db();
        $this->didDdl = true;

        self::assertSame([true, true], $this->guardObjectFlags($db), 'fixture: the guard objects exist before the ledger row is removed');
        self::assertSame(1, $this->tableCount($db, 'cpms_patient_logins'), 'fixture: the login table exists before the ledger row is removed');
        $patientBefore = $this->patientRow($db, $this->patientId);
        self::assertNotNull($patientBefore, 'fixture: the seeded patient exists before the ledger row is removed');
        $holdBefore = $this->holdRow($db, $this->holdId);
        self::assertNotNull($holdBefore, 'fixture: the seeded hold exists before the ledger row is removed');
        self::assertSame($this->patientId, (int) $holdBefore['patient_id'], 'fixture: the seeded hold keeps its patient association');

        $this->withRealTables(function () use ($db, $patientBefore, $holdBefore): void {
            $deleted = $db->execute(
                'DELETE FROM ' . $db->table('cpms_schema_migrations') . ' WHERE version = %s',
                [self::HOLD_GUARD_VERSION]
            );
            self::assertSame(1, $deleted, 'fixture: exactly the 0033 ledger row is removed');
            self::assertSame(
                0,
                (int) $db->fetchValue(
                    'SELECT COUNT(*) FROM ' . $db->table('cpms_schema_migrations') . ' WHERE version = %s',
                    [self::HOLD_GUARD_VERSION]
                )
            );
            // The ledger keeps the newer row, so the stored head does not move;
            // the missing row is still reported as pending and is re-applied once.
            self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
            self::assertTrue(App::migrations()->has_pending_migrations());

            self::assertSame([self::HOLD_GUARD_VERSION], App::migrations()->migrate());
            self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
            self::assertFalse(App::migrations()->has_pending_migrations());

            // No duplicate object and no lost object.
            self::assertSame([true, true], $this->guardObjectFlags($db));
            self::assertSame(['active_hold', 'patient_id', 'slot_id'], $this->indexColumns($db, 'u_hold_active'));
            self::assertSame(
                1,
                (int) $db->fetchValue(
                    'SELECT COUNT(*) FROM ' . $db->table('cpms_schema_migrations') . ' WHERE version = %s',
                    [self::HOLD_GUARD_VERSION]
                )
            );
            // SHOW INDEX carries one row per indexed column, so three rows and
            // three distinct column names prove a single three-column index.
            self::assertCount(3, $this->indexRows($db, 'u_hold_active'));
            self::assertCount(3, array_unique($this->indexColumns($db, 'u_hold_active')));

            // Data is untouched and the next run is a no-op.
            self::assertSame($patientBefore, $this->patientRow($db, $this->patientId));
            $holdAfter = $this->holdRow($db, $this->holdId);
            self::assertNotNull($holdAfter, 'the seeded hold survives the re-apply');
            self::assertSame((string) $holdBefore['token'], (string) $holdAfter['token']);
            self::assertSame($this->patientId, (int) $holdAfter['patient_id'], 'the re-apply keeps the hold patient association');
            self::assertSame([], App::migrations()->migrate());
            self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
        });
    }

    /**
     * (c) A capability removed from a CPMS role comes back on the next register().
     *
     * Reached guard: src/Auth/RolesAndCapabilities.php:229-230
     *   (add_cap when the role template lists the capability and the role does
     *   not have it yet), inside the ALL_CAPS loop at :228.
     *
     * Fails without: that add branch the removed capability would stay missing
     * and the manager role would keep losing cpms_config after an upgrade;
     * the foreign-role assertion fails if register() writes outside the five
     * CPMS roles (its own scope is :185-245).
     */
    public function testCCapabilityRemovedByUpgradeIsRestoredWithoutTouchingForeignRoles(): void
    {
        $manager = get_role(RolesAndCapabilities::ROLE_MANAGER);
        self::assertNotNull($manager, 'fixture: the manager role exists');
        self::assertTrue($manager->has_cap(RolesAndCapabilities::CONFIG), 'fixture: the manager role starts with cpms_config');

        $this->foreignRoleKey = 'upgrade_foreign_' . bin2hex(random_bytes(3));
        add_role($this->foreignRoleKey, 'Upgrade Foreign Role', [
            'read' => true,
            'edit_posts' => true,
        ]);
        $foreignBefore = get_role($this->foreignRoleKey);
        self::assertNotNull($foreignBefore);
        $foreignCapsBefore = $foreignBefore->capabilities;
        ksort($foreignCapsBefore);

        // The upgrade removes one cpms_* capability from the manager role.
        $manager->remove_cap(RolesAndCapabilities::CONFIG);
        self::assertFalse($manager->has_cap(RolesAndCapabilities::CONFIG), 'fixture: the capability is gone before register()');

        RolesAndCapabilities::register();

        $managerAfter = get_role(RolesAndCapabilities::ROLE_MANAGER);
        self::assertNotNull($managerAfter);
        self::assertTrue($managerAfter->has_cap(RolesAndCapabilities::CONFIG), 'the template capability must be restored');
        foreach (RolesAndCapabilities::MANAGER_CAPS as $cap) {
            self::assertTrue($managerAfter->has_cap($cap), 'manager template capability restored: ' . $cap);
        }
        self::assertTrue($managerAfter->has_cap('read'), 'the wp-admin baseline capability stays');

        // The restored capability is durable, not only in the in-memory role object.
        $persistedManager = $this->persistedRoleCaps(RolesAndCapabilities::ROLE_MANAGER);
        self::assertArrayHasKey(RolesAndCapabilities::CONFIG, $persistedManager, 'the restore reaches the stored role option');
        foreach (RolesAndCapabilities::MANAGER_CAPS as $cap) {
            self::assertArrayHasKey($cap, $persistedManager, 'stored manager capability: ' . $cap);
        }

        $foreignAfter = get_role($this->foreignRoleKey);
        self::assertNotNull($foreignAfter, 'the foreign role still exists');
        $foreignCapsAfter = $foreignAfter->capabilities;
        ksort($foreignCapsAfter);
        self::assertSame($foreignCapsBefore, $foreignCapsAfter, 'a role outside the CPMS set keeps its capabilities');
        self::assertSame(
            $foreignCapsBefore,
            $this->persistedRoleCaps($this->foreignRoleKey),
            'the stored entry of a role outside the CPMS set is unchanged'
        );
    }

    /**
     * Capability map of one role as stored in the WordPress role option.
     *
     * @return array<string, bool>
     */
    private function persistedRoleCaps(string $roleName): array
    {
        global $wpdb;
        $roles = get_option($wpdb->get_blog_prefix() . 'user_roles');
        self::assertIsArray($roles, 'fixture: the stored role registry is readable');
        self::assertArrayHasKey($roleName, $roles);
        $caps = (array) $roles[$roleName]['capabilities'];
        ksort($caps);

        return $caps;
    }

    /**
     * Same one-step rollback loop UpgradeSafetyTest::rollbackToVersion uses.
     */
    private function rollbackToVersion(string $target): void
    {
        while (App::migrations()->currentVersion() !== $target) {
            $rolled = App::migrations()->rollbackOne();
            self::assertNotNull($rolled, 'rollbackOne stopped before reaching ' . $target);
        }
    }

    /**
     * @return array{0: bool, 1: bool} active_hold column, u_hold_active index
     */
    private function guardObjectFlags(CpmsDb $db): array
    {
        $holds = $db->table('cpms_slot_holds');

        return [
            $db->fetchRow('SHOW COLUMNS FROM ' . $holds . ' LIKE %s', ['active_hold']) !== null,
            $db->fetchRow('SHOW INDEX FROM ' . $holds . ' WHERE Key_name = %s', ['u_hold_active']) !== null,
        ];
    }

    /**
     * Indexed column names in index order.
     *
     * SHOW accepts a WHERE clause only, so the ordering is applied here.
     *
     * @return list<string>
     */
    private function indexColumns(CpmsDb $db, string $indexName): array
    {
        $rows = $this->indexRows($db, $indexName);
        $columns = [];
        foreach ($rows as $row) {
            $columns[] = (string) $row['Column_name'];
        }

        return $columns;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function indexRows(CpmsDb $db, string $indexName): array
    {
        $rows = $db->fetchAll(
            'SHOW INDEX FROM ' . $db->table('cpms_slot_holds') . ' WHERE Key_name = %s',
            [$indexName]
        );
        usort(
            $rows,
            static fn (array $left, array $right): int => (int) $left['Seq_in_index'] <=> (int) $right['Seq_in_index']
        );

        return $rows;
    }

    private function tableCount(CpmsDb $db, string $table): int
    {
        return (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
            [$db->table($table)]
        );
    }

    /**
     * Non_unique flag per indexed column, in index order.
     *
     * @return list<int>
     */
    private function indexUniqueness(CpmsDb $db, string $indexName): array
    {
        $rows = $this->indexRows($db, $indexName);
        $flags = [];
        foreach ($rows as $row) {
            $flags[] = (int) $row['Non_unique'];
        }

        return $flags;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function patientRow(CpmsDb $db, int $patientId): ?array
    {
        return $db->fetchRow(
            'SELECT id, clinic_id, mrn, first_name, last_name, mobile, status FROM ' . $db->table('cpms_patients') . ' WHERE id = %d',
            [$patientId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function clinicRow(CpmsDb $db, int $clinicId): ?array
    {
        return $db->fetchRow(
            'SELECT id, organization_id, name, slug, timezone, address, phone, status FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
            [$clinicId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * The whole cpms_slot_holds row by id, so a column the fixture set writes
     * is compared as a whole: patient_id (0022) and active_hold (0033) included.
     *
     * @return array<string, mixed>|null
     */
    private function holdAllColumns(CpmsDb $db, int $holdId): ?array
    {
        return $db->fetchRow(
            'SELECT * FROM ' . $db->table('cpms_slot_holds') . ' WHERE id = %d',
            [$holdId]
        );
    }

    private function holdRow(CpmsDb $db, int $holdId): ?array
    {
        return $db->fetchRow(
            'SELECT id, clinic_id, slot_id, patient_id, token, status, active_hold FROM ' . $db->table('cpms_slot_holds') . ' WHERE id = %d',
            [$holdId]
        );
    }

    private function deleteSeededRows(): void
    {
        $db = App::db();

        if ($this->holdId > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_slot_holds') . ' WHERE id = %d', [$this->holdId]);
        }
        if ($this->slotId > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_schedule_slots') . ' WHERE id = %d', [$this->slotId]);
        }
        if ($this->patientId > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_patient_user_links') . ' WHERE patient_id = %d', [$this->patientId]);
            $db->query('DELETE FROM ' . $db->table('cpms_patients') . ' WHERE id = %d', [$this->patientId]);
        }
        if ($this->clinicianId > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_clinicians') . ' WHERE id = %d', [$this->clinicianId]);
        }
        if ($this->clinicId > 0) {
            $db->query(
                'DELETE ml FROM ' . $db->table('cpms_membership_locations') . ' ml INNER JOIN ' . $db->table('cpms_clinic_memberships') . ' m ON m.id = ml.membership_id WHERE m.clinic_id = %d',
                [$this->clinicId]
            );
            $db->query(
                'DELETE mc FROM ' . $db->table('cpms_membership_capabilities') . ' mc INNER JOIN ' . $db->table('cpms_clinic_memberships') . ' m ON m.id = mc.membership_id WHERE m.clinic_id = %d',
                [$this->clinicId]
            );
            $db->query('DELETE FROM ' . $db->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d', [$this->clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$this->clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE clinic_id = %d', [$this->clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_locations') . ' WHERE clinic_id = %d', [$this->clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$this->clinicId]);
        }
        if ($this->organizationId > 0) {
            $db->query(
                'DELETE FROM ' . $db->table('cpms_patient_identity_links') . ' WHERE organization_id = %d',
                [$this->organizationId]
            );
            $db->query('DELETE FROM ' . $db->table('cpms_patient_identities') . ' WHERE organization_id = %d', [$this->organizationId]);
            $db->query('DELETE FROM ' . $db->table('cpms_organizations') . ' WHERE id = %d', [$this->organizationId]);
        }

        $this->holdId = 0;
        $this->slotId = 0;
        $this->patientId = 0;
        $this->clinicianId = 0;
        $this->clinicId = 0;
        $this->organizationId = 0;
    }
}
