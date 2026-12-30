<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\CustomRoleRepository;
use ClinicCore\Settings\Settings;
use ReflectionMethod;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Upgrade safety integration coverage (U1-U3):
 *  - U1: Phased migrations from middle K (2026_09_26_0023) and N-1 (2026_10_31_0031)
 *        through the current head preserve seeded rows and are idempotent on re-run.
 *  - U2: Calling App::activate() twice on a populated install preserves the six
 *        registered roles, custom role capabilities, admin-changed clinic settings,
 *        and seeded clinic/patient rows.
 *  - U3: Stored schema level in cpms_schema_migrations drives App::ensureMigrated()
 *        execution (older updates to latest; equal executes zero migrations).
 */
final class UpgradeSafetyTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const MIDDLE_VERSION = '2026_09_26_0023';
    // CPMS-20261224-086: OLD '2026_12_24_0035' -> NEW '2026_12_25_0038'
    // for the immediate predecessor of the newly added 0039 head.
    private const PENULTIMATE_VERSION = '2026_12_25_0038';
    // The previous combined head was 0038; CPMS-20261224-086:
    // OLD '2026_12_25_0038' -> NEW '2026_12_26_0039' after adding card_to_card.
    private const LATEST_VERSION = '2026_12_26_0040';

    private const EXPECTED_ROLES = [
        'administrator',
        RolesAndCapabilities::ROLE_PATIENT,
        RolesAndCapabilities::ROLE_SECRETARY,
        RolesAndCapabilities::ROLE_DOCTOR,
        RolesAndCapabilities::ROLE_ACCOUNTANT,
        RolesAndCapabilities::ROLE_MANAGER,
    ];

    private bool $didDdl = false;
    private ?string $customWpRoleKey = null;

    /** @var array<string, list<int>> */
    private array $cleanupIds = [
        'visit'        => [],
        'appointment'  => [],
        'slot'         => [],
        'patient'      => [],
        'clinician'    => [],
        'location'     => [],
        'role_def'     => [],
        'clinic'       => [],
        'organization' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->didDdl          = false;
        $this->customWpRoleKey = null;
        foreach (array_keys($this->cleanupIds) as $bucket) {
            $this->cleanupIds[$bucket] = [];
        }

        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        App::set_db_compatibility_probe_for_tests(null);
        App::reset_database_compatibility_state_for_tests();
        delete_transient('cpms_migrate_lock');
        delete_transient('cpms_activation_redirect_uid');
    }

    protected function tearDown(): void
    {
        try {
            App::set_db_compatibility_probe_for_tests(null);
            App::reset_database_compatibility_state_for_tests();
            Settings::flushCache();
            ScopeContext::clear();
            App::resetScope();
            delete_transient('cpms_migrate_lock');
            delete_transient('cpms_activation_redirect_uid');
            wp_set_current_user(0);

            if ($this->customWpRoleKey !== null) {
                remove_role($this->customWpRoleKey);
                $this->customWpRoleKey = null;
            }

            if ($this->didDdl) {
                $this->withRealTables(static fn (): array => App::migrations()->migrate());
            }

            $this->cleanupSeededRows();

            if ($this->didDdl) {
                App::db()->query('COMMIT');
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * U1: Phased migration from middle K (2026_09_26_0023) and N-1 (2026_10_31_0031).
     *
     * MigrationRunner::migrate() has no target-version limit parameter, so
     * App::migrations()->rollbackOne() steps the real schema back to K = 0023
     * (the midpoint before 0024-0032, which alter cpms_clinics and add 13 tables)
     * and then to N-1 = 0031 (before 0032_patient_logins), verifying seeded row
     * preservation and second-run idempotency across both transitions.
     */
    public function testU1PhasedMigrationPreservesSeededRowsAndIsIdempotent(): void
    {
        $db = App::db();
        $this->didDdl = true;

        $this->withRealTables(function () use ($db): void {
            $this->rollbackToVersion(self::MIDDLE_VERSION);
            self::assertSame(self::MIDDLE_VERSION, App::migrations()->currentVersion());

            $seeded  = $this->seedOperationalGraph($db, 'u1phase');
            $clinic  = $seeded['clinic_id'];
            $patient = $seeded['patient_id'];
            $appt    = $seeded['appointment_id'];
            $visit   = $seeded['visit_id'];

            // Positive control before phase 2: verify seeded rows and counts exist at K = 0023.
            $beforeClinic  = $this->fetchClinicCoreRow($db, $clinic);
            $beforePatient = $this->fetchPatientRow($db, $patient);
            $beforeAppt    = $this->fetchAppointmentRow($db, $appt);
            $beforeVisit   = $this->fetchVisitRow($db, $visit);
            self::assertNotNull($beforeClinic, 'seeded clinic must exist before phase 2');
            self::assertNotNull($beforePatient, 'seeded patient must exist before phase 2');
            self::assertNotNull($beforeAppt, 'seeded appointment must exist before phase 2');
            self::assertNotNull($beforeVisit, 'seeded visit must exist before phase 2');
            $beforeCounts = $this->countSeededGraphRows($db, $clinic);
            self::assertSame(
                ['clinics' => 1, 'patients' => 1, 'appointments' => 1, 'visits' => 1],
                $beforeCounts
            );

            // Phase 2 from K = 0023 -> latest (0024..0032).
            $appliedFromMiddle = App::migrations()->migrate();
            self::assertSame(
                [
                    '2026_10_10_0024',
                    '2026_10_11_0025',
                    '2026_10_11_0026',
                    '2026_10_13_0027',
                    '2026_10_18_0028',
                    '2026_10_18_0029',
                    '2026_10_27_0030',
                    '2026_10_31_0031',
                    '2026_11_20_0032',
                    '2026_11_20_0033',
                    '2026_11_20_0034',
                    '2026_12_24_0035',
                    // After 0035, the combined sequence continues with 0037 and 0038;
                    // CPMS-20261224-086 adds 0039 after 0038 without changing earlier order.
                    '2026_12_24_0037',
                    '2026_12_25_0038',
                    '2026_12_26_0039',
                    '2026_12_26_0040',
                ],
                $appliedFromMiddle
            );
            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertFalse(App::migrations()->has_pending_migrations());

            self::assertSame($beforeCounts, $this->countSeededGraphRows($db, $clinic));
            self::assertSame($beforeClinic, $this->fetchClinicCoreRow($db, $clinic));
            self::assertSame($beforePatient, $this->fetchPatientRow($db, $patient));
            self::assertSame($beforeAppt, $this->fetchAppointmentRow($db, $appt));
            self::assertSame($beforeVisit, $this->fetchVisitRow($db, $visit));

            // Second run after K -> latest must be an idempotent no-op.
            self::assertSame([], App::migrations()->migrate());
            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertSame($beforeCounts, $this->countSeededGraphRows($db, $clinic));
            self::assertSame($beforeClinic, $this->fetchClinicCoreRow($db, $clinic));
            self::assertSame($beforePatient, $this->fetchPatientRow($db, $patient));
            self::assertSame($beforeAppt, $this->fetchAppointmentRow($db, $appt));
            self::assertSame($beforeVisit, $this->fetchVisitRow($db, $visit));

            // Phase from N-1 -> head. CPMS-20261224-065 (combined tree): the head is
            // 0039 rolls back to 0038, the immediate predecessor. The existing upgrade checks continue from that version.
            self::assertSame(self::LATEST_VERSION, App::migrations()->rollbackOne());
            self::assertSame('2026_12_25_0038', App::migrations()->currentVersion());
            self::assertSame($beforeCounts, $this->countSeededGraphRows($db, $clinic));

            $appliedFromPenultimate = App::migrations()->migrate();
            self::assertSame([self::LATEST_VERSION], $appliedFromPenultimate);
            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertFalse(App::migrations()->has_pending_migrations());
            self::assertSame($beforeCounts, $this->countSeededGraphRows($db, $clinic));
            self::assertSame($beforeClinic, $this->fetchClinicCoreRow($db, $clinic));
            self::assertSame($beforePatient, $this->fetchPatientRow($db, $patient));
            self::assertSame($beforeAppt, $this->fetchAppointmentRow($db, $appt));
            self::assertSame($beforeVisit, $this->fetchVisitRow($db, $visit));

            // Second run after (N-1) -> latest must also be an idempotent no-op.
            self::assertSame([], App::migrations()->migrate());
            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertSame($beforeCounts, $this->countSeededGraphRows($db, $clinic));
        });
    }

    /**
     * U2: Calling App::activate() twice on a populated install.
     *
     * Executed as an identifiable WordPress administrator user created via
     * self::factory()->user->create(['role' => 'administrator']) and set via
     * wp_set_current_user().
     */
    public function testU2RepeatedActivationPreservesRolesCustomRoleSettingsAndRows(): void
    {
        $db      = App::db();
        $adminId = (int) self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($adminId);

        // First activation establishes baseline roles, schema, storage, and cron registration.
        $this->withRealTables(static function (): void {
            App::activate(false);
        });

        $rolesBefore = $this->snapshotWpRoleCapabilities(self::EXPECTED_ROLES);
        foreach (self::EXPECTED_ROLES as $roleName) {
            self::assertArrayHasKey($roleName, $rolesBefore, "role {$roleName} must exist before 2nd activation");
            self::assertNotEmpty($rolesBefore[$roleName], "role {$roleName} must have capabilities before 2nd activation");
        }

        // Populate clinic, manager membership, patient, custom WP role, CPMS custom role, and setting.
        $now    = $db->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $orgId  = $this->insertOrganization($db, 'U2 Org ' . $unique, 'u2-org-' . $unique, $now);
        $clinic = $this->insertClinic($db, $orgId, 'U2 Clinic ' . $unique, 'u2-clinic-' . $unique, $now);
        $this->insertLocation($db, $clinic, 'U2 Primary ' . $unique, 'u2-loc-' . $unique, $now);
        $patientId = $this->insertPatient($db, $clinic, 'U2MRN-' . strtoupper($unique), '0912' . (string) random_int(1000000, 9999999), $now);

        cpms_test_seed_membership($adminId, $clinic, RolesAndCapabilities::ROLE_MANAGER);

        // Custom WordPress role created before the second activation.
        $this->customWpRoleKey = 'cpms_u2_custom_' . $unique;
        $expectedWpCustomCaps  = [
            'read'                             => true,
            RolesAndCapabilities::PATIENT_READ => true,
        ];
        add_role($this->customWpRoleKey, 'U2 Custom Role', $expectedWpCustomCaps);

        // CPMS clinic-local custom role definition created before the second activation.
        $cpmsCustomRoleKey = 'triage_nurse_' . $unique;
        $createdRole       = App::custom_role_management_service()->create(
            $adminId,
            $clinic,
            $cpmsCustomRoleKey,
            'Triage Nurse',
            [RolesAndCapabilities::PATIENT_READ]
        );
        $this->cleanupIds['role_def'][] = (int) $createdRole['id'];

        // Admin-changed clinic setting (booking.min_lead_hours default is 2; set to 6).
        $settings = App::settingsFactory()->forClinic($clinic);
        self::assertSame(2, $settings->get('booking.min_lead_hours'));
        $settings->set('booking.min_lead_hours', 6, $adminId);
        Settings::flushCache();

        // Positive controls before the second activation.
        $wpCustomRoleBefore = get_role($this->customWpRoleKey);
        self::assertNotNull($wpCustomRoleBefore, 'custom WP role must exist before 2nd activation');
        $wpCustomCapsBefore = $wpCustomRoleBefore->capabilities;
        ksort($wpCustomCapsBefore);
        ksort($expectedWpCustomCaps);
        self::assertSame($expectedWpCustomCaps, $wpCustomCapsBefore);

        $customRepo           = new CustomRoleRepository($db);
        $cpmsCustomRoleBefore = $customRepo->definition_for($clinic, $cpmsCustomRoleKey);
        self::assertNotNull($cpmsCustomRoleBefore, 'CPMS custom role must exist before 2nd activation');
        self::assertSame([RolesAndCapabilities::PATIENT_READ], $cpmsCustomRoleBefore['capabilities']);

        self::assertSame(6, App::settingsFactory()->forClinic($clinic)->get('booking.min_lead_hours'));
        $clinicBefore  = $this->fetchClinicCoreRow($db, $clinic);
        $patientBefore = $this->fetchPatientRow($db, $patientId);
        self::assertNotNull($clinicBefore, 'seeded clinic must exist before 2nd activation');
        self::assertNotNull($patientBefore, 'seeded patient must exist before 2nd activation');

        // Second activation on the populated install (same administrator user).
        $this->withRealTables(static function (): void {
            App::activate(false);
        });

        // Assert the six roles keep identical capability sets.
        $rolesAfter = $this->snapshotWpRoleCapabilities(self::EXPECTED_ROLES);
        self::assertSame($rolesBefore, $rolesAfter, 'registered roles and capability sets must stay identical after 2nd activation');

        // Assert both custom roles keep their capabilities.
        $wpCustomRoleAfter = get_role($this->customWpRoleKey);
        self::assertNotNull($wpCustomRoleAfter);
        $wpCustomCapsAfter = $wpCustomRoleAfter->capabilities;
        ksort($wpCustomCapsAfter);
        self::assertSame($wpCustomCapsBefore, $wpCustomCapsAfter, 'custom WP role capabilities must be preserved');

        $cpmsCustomRoleAfter = $customRepo->definition_for($clinic, $cpmsCustomRoleKey);
        self::assertNotNull($cpmsCustomRoleAfter);
        self::assertSame($cpmsCustomRoleBefore['capabilities'], $cpmsCustomRoleAfter['capabilities']);

        // Assert admin-changed plugin setting keeps its value (not reset to default).
        Settings::flushCache();
        self::assertSame(6, App::settingsFactory()->forClinic($clinic)->get('booking.min_lead_hours'));

        // Assert seeded clinic and patient rows and counts are untouched.
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinic]));
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_patients') . ' WHERE id = %d', [$patientId]));
        self::assertSame($clinicBefore, $this->fetchClinicCoreRow($db, $clinic));
        self::assertSame($patientBefore, $this->fetchPatientRow($db, $patientId));
    }

    /**
     * U3: Stored schema level controls upgrade execution.
     *
     * Older stored level -> ensureMigrated() applies pending migration and
     * updates cpms_schema_migrations to latest.
     * Equal stored level -> ensureMigrated() / migrate() executes zero migrations
     * (has_pending_migrations() is false, migrate() returns [], ledger rows
     * remain identical).
     *
     * Newer stored level (downgrade) is observed in MigrationRunner::migrate()
     * and has_pending_migrations() not to fail closed when an unknown newer
     * version row is present; per task rules no assertion is made here.
     */
    public function testU3StoredSchemaLevelControlsUpgradeExecution(): void
    {
        $db           = App::db();
        $this->didDdl = true;

        $this->withRealTables(function () use ($db): void {
            // Case 1: stored level older than code. CPMS-20261224-065 (combined tree):
            // The current head is 0039; one rollback leaves schema 0038 for this older-code case.
            self::assertSame(self::LATEST_VERSION, App::migrations()->rollbackOne());
            self::assertSame('2026_12_25_0038', App::migrations()->currentVersion());
            self::assertTrue(App::migrations()->has_pending_migrations());
            $opWatermark = (int) $db->fetchValue(
                'SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_operational_logs')
            );

            delete_transient('cpms_migrate_lock');
            $this->invokeEnsureMigrated();

            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertFalse(App::migrations()->has_pending_migrations());
            $patientLoginsTable = $db->table('cpms_patient_logins');
            self::assertSame(
                $patientLoginsTable,
                $db->fetchValue('SHOW TABLES LIKE %s', [$patientLoginsTable])
            );
            $migrationLogsPhase1 = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM " . $db->table('cpms_operational_logs') . " WHERE id > %d AND message IN ('MIGRATION_START', 'MIGRATION_DONE')",
                [$opWatermark]
            );
            self::assertSame(2, $migrationLogsPhase1, 'applying one pending migration must log MIGRATION_START and MIGRATION_DONE');

            // Case 2: stored level equal to code -> no migration executed.
            self::assertFalse(App::migrations()->has_pending_migrations());
            $ledgerBefore = $db->fetchAll(
                'SELECT version, applied_at FROM ' . $db->table('cpms_schema_migrations') . ' ORDER BY version ASC'
            );
            $opWatermarkEqual = (int) $db->fetchValue(
                'SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_operational_logs')
            );

            delete_transient('cpms_migrate_lock');
            $this->invokeEnsureMigrated();
            $directRun = App::migrations()->migrate();

            $ledgerAfter = $db->fetchAll(
                'SELECT version, applied_at FROM ' . $db->table('cpms_schema_migrations') . ' ORDER BY version ASC'
            );
            $migrationLogsEqual = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM " . $db->table('cpms_operational_logs') . " WHERE id > %d AND message IN ('MIGRATION_START', 'MIGRATION_DONE')",
                [$opWatermarkEqual]
            );
            self::assertSame([], $directRun);
            self::assertSame(0, $migrationLogsEqual, 'equal stored schema level must execute zero migrations');
            self::assertFalse(App::migrations()->has_pending_migrations());
            self::assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
            self::assertSame($ledgerBefore, $ledgerAfter);
        });
    }

    private function rollbackToVersion(string $target): void
    {
        while (App::migrations()->currentVersion() !== $target) {
            $rolled = App::migrations()->rollbackOne();
            self::assertNotNull($rolled, 'rollbackOne stopped before reaching ' . $target);
        }
    }

    private function invokeEnsureMigrated(): void
    {
        $method = new ReflectionMethod(App::class, 'ensureMigrated');
        $method->setAccessible(true);
        $method->invoke(null);
    }

    /**
     * @param list<string> $roleNames
     * @return array<string, array<string, bool>>
     */
    private function snapshotWpRoleCapabilities(array $roleNames): array
    {
        $snapshot = [];
        foreach ($roleNames as $roleName) {
            $role = get_role($roleName);
            self::assertNotNull($role, "expected WordPress role {$roleName} to exist");
            $caps = $role->capabilities;
            ksort($caps);
            $snapshot[$roleName] = $caps;
        }

        return $snapshot;
    }

    /**
     * @return array{organization_id: int, clinic_id: int, location_id: int, clinician_id: int, patient_id: int, slot_id: int, appointment_id: int, visit_id: int}
     */
    private function seedOperationalGraph(\ClinicCore\Infrastructure\Db\CpmsDb $db, string $prefix): array
    {
        $now    = $db->nowUtcSql();
        $unique = bin2hex(random_bytes(4));

        $orgId       = $this->insertOrganization($db, 'Upgrade Org ' . $unique, $prefix . '-org-' . $unique, $now);
        $clinicId    = $this->insertClinic($db, $orgId, 'Upgrade Clinic ' . $unique, $prefix . '-clinic-' . $unique, $now);
        $locationId  = $this->insertLocation($db, $clinicId, 'Main Loc ' . $unique, $prefix . '-loc-' . $unique, $now);
        $clinicianId = $this->insertClinician($db, $clinicId, 'Dr Upgrade ' . $unique, $now);
        $patientId   = $this->insertPatient($db, $clinicId, 'UPG-' . strtoupper($unique), '0913' . (string) random_int(1000000, 9999999), $now);
        $slotId      = $this->insertSlot($db, $clinicId, $locationId, $clinicianId, $now);
        $apptId      = $this->insertAppointment($db, $clinicId, $locationId, $clinicianId, $patientId, $slotId, 'APPT-' . strtoupper($unique), $now);
        $visitId     = $this->insertVisit($db, $clinicId, $locationId, $clinicianId, $patientId, $apptId, $now);

        return [
            'organization_id' => $orgId,
            'clinic_id'       => $clinicId,
            'location_id'     => $locationId,
            'clinician_id'    => $clinicianId,
            'patient_id'      => $patientId,
            'slot_id'         => $slotId,
            'appointment_id'  => $apptId,
            'visit_id'        => $visitId,
        ];
    }

    private function insertOrganization(\ClinicCore\Infrastructure\Db\CpmsDb $db, string $name, string $slug, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_organizations',
                [
                    'name'       => $name,
                    'slug'       => $slug,
                    'status'     => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['organization'][] = $id;

        return $id;
    }

    private function insertClinic(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $orgId, string $name, string $slug, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_clinics',
                [
                    'name'            => $name,
                    'slug'            => $slug,
                    'timezone'        => 'Asia/Tehran',
                    'organization_id' => $orgId,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['clinic'][] = $id;

        return $id;
    }

    private function insertLocation(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId, string $name, string $slug, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_locations',
                [
                    'clinic_id'  => $clinicId,
                    'name'       => $name,
                    'slug'       => $slug,
                    'timezone'   => 'Asia/Tehran',
                    'is_primary' => 1,
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['location'][] = $id;

        return $id;
    }

    private function insertClinician(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId, string $fullName, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_clinicians',
                [
                    'clinic_id'  => $clinicId,
                    'full_name'  => $fullName,
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['clinician'][] = $id;

        return $id;
    }

    private function insertPatient(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId, string $mrn, string $mobile, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_patients',
                [
                    'clinic_id'  => $clinicId,
                    'mrn'        => $mrn,
                    'first_name' => 'Upgrade',
                    'last_name'  => 'Patient',
                    'mobile'     => $mobile,
                    'status'     => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['patient'][] = $id;

        return $id;
    }

    private function insertSlot(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId, int $locationId, int $clinicianId, string $now): int
    {
        self::assertTrue(
            $db->insert(
                'cpms_schedule_slots',
                [
                    'clinic_id'      => $clinicId,
                    'location_id'    => $locationId,
                    'clinician_id'   => $clinicianId,
                    'slot_date'      => '2026-12-01',
                    'slot_time'      => '09:00:00',
                    'duration_min'   => 30,
                    'capacity'       => 1,
                    'booked_count'   => 1,
                    'held_count'     => 0,
                    'is_open'        => 1,
                    'generated_from' => 'manual',
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['slot'][] = $id;

        return $id;
    }

    private function insertAppointment(
        \ClinicCore\Infrastructure\Db\CpmsDb $db,
        int $clinicId,
        int $locationId,
        int $clinicianId,
        int $patientId,
        int $slotId,
        string $refCode,
        string $now
    ): int {
        self::assertTrue(
            $db->insert(
                'cpms_appointments',
                [
                    'clinic_id'      => $clinicId,
                    'location_id'    => $locationId,
                    'reference_code' => $refCode,
                    'clinician_id'   => $clinicianId,
                    'patient_id'     => $patientId,
                    'slot_id'        => $slotId,
                    'slot_date'      => '2026-12-01',
                    'slot_time'      => '09:00:00',
                    'status'         => 'confirmed',
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['appointment'][] = $id;

        return $id;
    }

    private function insertVisit(
        \ClinicCore\Infrastructure\Db\CpmsDb $db,
        int $clinicId,
        int $locationId,
        int $clinicianId,
        int $patientId,
        int $apptId,
        string $now
    ): int {
        self::assertTrue(
            $db->insert(
                'cpms_visits',
                [
                    'clinic_id'      => $clinicId,
                    'location_id'    => $locationId,
                    'clinician_id'   => $clinicianId,
                    'patient_id'     => $patientId,
                    'appointment_id' => $apptId,
                    'source'         => 'scheduled',
                    'status'         => 'checked_in',
                    'visit_date'     => '2026-12-01',
                    'check_in_at'    => $now,
                    'active'         => 1,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]
            )
        );
        $id = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id);
        $this->cleanupIds['visit'][] = $id;

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchClinicCoreRow(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId): ?array
    {
        return $db->fetchRow(
            'SELECT id, name, slug, timezone, organization_id FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
            [$clinicId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPatientRow(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $patientId): ?array
    {
        return $db->fetchRow(
            'SELECT id, clinic_id, mrn, first_name, last_name, mobile, status FROM ' . $db->table('cpms_patients') . ' WHERE id = %d',
            [$patientId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchAppointmentRow(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $apptId): ?array
    {
        return $db->fetchRow(
            'SELECT id, clinic_id, location_id, reference_code, clinician_id, patient_id, slot_id, status FROM ' . $db->table('cpms_appointments') . ' WHERE id = %d',
            [$apptId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchVisitRow(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $visitId): ?array
    {
        return $db->fetchRow(
            'SELECT id, clinic_id, location_id, clinician_id, patient_id, appointment_id, source, status, active FROM ' . $db->table('cpms_visits') . ' WHERE id = %d',
            [$visitId]
        );
    }

    /**
     * @return array{clinics: int, patients: int, appointments: int, visits: int}
     */
    private function countSeededGraphRows(\ClinicCore\Infrastructure\Db\CpmsDb $db, int $clinicId): array
    {
        return [
            'clinics'      => (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinicId]),
            'patients'     => (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_patients') . ' WHERE clinic_id = %d', [$clinicId]),
            'appointments' => (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_appointments') . ' WHERE clinic_id = %d', [$clinicId]),
            'visits'       => (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_visits') . ' WHERE clinic_id = %d', [$clinicId]),
        ];
    }

    private function cleanupSeededRows(): void
    {
        $db = App::db();

        foreach ($this->cleanupIds['visit'] as $visitId) {
            $db->query('DELETE FROM ' . $db->table('cpms_visit_status_history') . ' WHERE visit_id = %d', [$visitId]);
            $db->query('DELETE FROM ' . $db->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        }
        foreach ($this->cleanupIds['appointment'] as $apptId) {
            $db->query('DELETE FROM ' . $db->table('cpms_appointments') . ' WHERE id = %d', [$apptId]);
        }
        foreach ($this->cleanupIds['slot'] as $slotId) {
            $db->query('DELETE FROM ' . $db->table('cpms_schedule_slots') . ' WHERE id = %d', [$slotId]);
        }
        foreach ($this->cleanupIds['patient'] as $patientId) {
            $db->query('DELETE FROM ' . $db->table('cpms_patients') . ' WHERE id = %d', [$patientId]);
        }
        foreach ($this->cleanupIds['clinician'] as $clinicianId) {
            $db->query('DELETE FROM ' . $db->table('cpms_clinicians') . ' WHERE id = %d', [$clinicianId]);
        }
        foreach ($this->cleanupIds['role_def'] as $roleDefId) {
            $db->query('DELETE FROM ' . $db->table('cpms_custom_role_capabilities') . ' WHERE role_def_id = %d', [$roleDefId]);
            $db->query('DELETE FROM ' . $db->table('cpms_custom_role_defs') . ' WHERE id = %d', [$roleDefId]);
        }
        foreach ($this->cleanupIds['clinic'] as $clinicId) {
            $db->query(
                'DELETE ml FROM ' . $db->table('cpms_membership_locations') . ' ml INNER JOIN ' . $db->table('cpms_clinic_memberships') . ' m ON m.id = ml.membership_id WHERE m.clinic_id = %d',
                [$clinicId]
            );
            $db->query('DELETE FROM ' . $db->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d', [$clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE clinic_id = %d', [$clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_locations') . ' WHERE clinic_id = %d', [$clinicId]);
            $db->query('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinicId]);
        }
        foreach ($this->cleanupIds['organization'] as $orgId) {
            $db->query('DELETE FROM ' . $db->table('cpms_organizations') . ' WHERE id = %d', [$orgId]);
        }
    }
}
