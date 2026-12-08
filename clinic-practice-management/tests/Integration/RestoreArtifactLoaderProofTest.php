<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Application\Backup\RestoreUserIdMap;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * RESTORE-STEP4-1 W9: loader-level proof from a real BackupService artifact.
 *
 * The backup is created by BackupService::createBackup(). The restore is the loader path only:
 * RestoreUserIdMap::build() on the verified WP user snapshot, RestoreTableLoader::preflight() and
 * load() on the artifact's db.sql. The supported-host BackupService path is covered by RestoreApplyOrchestratorTest.
 *
 * Covered: a skipped administrator's nullable reference becomes NULL (cpms_clinics); a skipped
 * administrator's job is dropped and a patient's job is kept; an operational-log wp_user_id naming
 * the skipped administrator becomes JSON null while its free text stays; the administrator and the
 * patient keep their WP accounts; the artifact's rows load into an emptied CPMS target.
 * The test empties the CPMS tables before it builds its backup, so the dump holds only its own rows.
 * Separate coverage: BackupService apply/fence/barrier success and partial failure are exercised by
 * RestoreApplyOrchestratorTest; constrained identity cleanup is exercised by RestoreIdentityCleanupTest.
 * Remaining gaps: rate-limit rows; audit before/after blobs and cpms_audit_logs.actor_wp_user_id (OI-7);
 * patient login/session edge cases; invoices and payments in this loader proof.
 */
final class RestoreArtifactLoaderProofTest extends WP_UnitTestCase {

    private string $tmp_base   = '';
    private string $files_base = '';
    private BackupService $backups;
    private int $clinic_id = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();

        $this->tmp_base   = sys_get_temp_dir() . '/cpms-w9-proof-' . bin2hex( random_bytes( 5 ) );
        $this->files_base = $this->tmp_base . '/clinic-files';
        @mkdir( $this->files_base, 0750, true );

        $this->create_clinic();
        $db = App::db();

        $this->backups = new BackupService(
            $db,
            ProtectedBackupStore::active( $this->tmp_base . '/backups' ),
            new BackupSqlDumper( $db ),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->files_base
        );
    }

    /**
     * Creates one organization and one clinic with fresh slugs, and sets the clinic's files path.
     * Called from setUp() and again by the test after the CPMS tables are emptied, so the dump holds only this test's rows.
     */
    private function create_clinic(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue(
            $db->insert(
                'cpms_organizations',
                [ 'name' => 'W9 Org', 'slug' => 'w9-org-' . bin2hex( random_bytes( 3 ) ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ]
            )
        );
        $org = $db->wpdb_last_insert_id();
        self::assertTrue(
            $db->insert(
                'cpms_clinics',
                [ 'organization_id' => $org, 'name' => 'W9 Clinic', 'slug' => 'w9-clinic-' . bin2hex( random_bytes( 3 ) ), 'timezone' => 'UTC', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ]
            )
        );
        $this->clinic_id = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->clinic_id, 'fixture precondition: clinic must exist' );

        App::settingsFactory()->forClinic( $this->clinic_id )->set( 'files.storage_path', $this->files_base );
        Settings::flushCache();
    }

    protected function tearDown(): void {
        $this->remove_tree( $this->tmp_base );
        if ( function_exists( 'delete_option' ) ) {
            delete_option( InstallationSettings::OPTION_BACKUP_ENABLED );
            delete_option( InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS );
            delete_option( InstallationSettings::OPTION_BACKUP_KEEP_COUNT );
            delete_option( InstallationSettings::OPTION_BACKUP_STORAGE_PATH );
            delete_option( InstallationSettings::OPTION_BACKUP_LAST_RUN_AT );
        }
        Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    /**
     * W9: the artifact produced by BackupService loads through the loader with the snapshot map.
     * Reached guard: RestoreUserIdMap::build() on the verified snapshot, then preflight() and load() on db.sql.
     * Fails without: the skipped administrator's clinic reference, job and log field would reach the target
     * unchanged, or the artifact would not load.
     */
    public function test_w9_loader_restores_a_real_backup_artifact_without_restore_apply(): void {
        $db = App::db();
        // Rows committed by earlier test classes would enter the dump and name users this test does not create.
        $this->empty_cpms_target();
        $this->create_clinic();
        self::assertSame( 1, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $db->table('cpms_clinics') ] ), 'precondition: only this test clinic' );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $db->table('cpms_jobs') ] ), 'precondition: no leftover job' );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $db->table('cpms_operational_logs') ] ), 'precondition: no leftover log' );
        $admin    = (int) self::factory()->user->create( [ 'user_login' => 'w9_admin_' . bin2hex( random_bytes( 3 ) ), 'user_email' => 'w9a_' . bin2hex( random_bytes( 3 ) ) . '@example.test', 'role' => 'administrator' ] );
        $patient  = (int) self::factory()->user->create( [ 'user_login' => 'w9_pat_' . bin2hex( random_bytes( 3 ) ), 'user_email' => 'w9p_' . bin2hex( random_bytes( 3 ) ) . '@example.test', 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
        self::assertNotSame( 1, $admin, 'fixture: the administrator id is not the recovery admin id 1' );
        $admin_before   = $this->user_row( $admin );
        $patient_before = $this->user_row( $patient );

        // Seed: a nullable reference to the administrator, a job of each actor, and a log naming the administrator.
        $db->execute( 'UPDATE %i SET status_updated_by_wp_user_id = %d WHERE id = %d', [ $db->table('cpms_clinics'), $admin, $this->clinic_id ] );
        self::assertTrue( $db->insert( 'cpms_jobs', $this->job_row( [ 'actor_id' => $admin, 'type' => 'report.export' ] ) ) );
        self::assertTrue( $db->insert( 'cpms_jobs', $this->job_row( [ 'actor_id' => $patient, 'type' => 'report.export' ] ) ) );
        // A job payload is not a reference column: the notification makes the patient a referenced (exported) user.
        self::assertTrue(
            $db->insert(
                'cpms_notifications',
                [ 'clinic_id' => $this->clinic_id, 'recipient_wp_user_id' => $patient, 'channel' => 'internal', 'template' => 'w9.test', 'payload_json' => '{}', 'status' => 'queued', 'attempts' => 0, 'created_at' => '2026-12-01 00:00:00.000' ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_operational_logs',
                [ 'level' => 'info', 'message' => 'booking.rescheduled', 'context_json' => json_encode( [ 'wp_user_id' => $admin, 'note' => 'w9' ] ), 'created_at' => '2026-12-01 00:00:00.000' ]
            )
        );

        $meta       = $this->backups->createBackup( 'w9-proof' );
        $backup_dir = $this->tmp_base . '/backups/' . $meta['backup_id'];
        self::assertFileExists( $backup_dir . '/db.sql', 'fixture: the artifact holds db.sql' );
        $manifest = json_decode( (string) file_get_contents( $backup_dir . '/manifest.json' ), true );
        self::assertIsArray( $manifest );
        $snapshot = ( new WpUserSnapshotExporter( $db ) )->read_and_verify_snapshot( $backup_dir, $manifest );
        self::assertContains( $admin, array_column( $snapshot['users'], 'ID' ), 'fixture: the artifact snapshot lists the administrator' );

        $this->empty_cpms_target();
        $map     = ( new RestoreUserIdMap( $db ) )->build( $snapshot, 1 );
        self::assertSame( [ $admin ], $map->skipped_ids(), 'the administrator is skipped, not created' );
        $version = (string) $db->fetchValue( 'SELECT MAX(version) FROM %i', [ $db->table('schema_migrations') ] );
        $loader  = new RestoreTableLoader( $db );
        $reader  = new RestoreDumpReader( $backup_dir . '/db.sql' );
        $plan    = $loader->preflight( $reader, $version, $map );
        $loader->load( $plan, new RestoreDumpReader( $backup_dir . '/db.sql' ), $map );

        $clinic = $db->fetchRow( 'SELECT status_updated_by_wp_user_id AS ref FROM %i WHERE id = %d', [ $db->table('cpms_clinics'), $this->clinic_id ] );
        self::assertIsArray( $clinic, 'the clinic row is restored' );
        self::assertNull( $clinic['ref'], 'the skipped administrator reference is NULL' );

        $job_actors = [];
        foreach ( $db->fetch_all_strict( 'SELECT payload_json FROM %i', [ $db->table('cpms_jobs') ] ) as $row ) {
            $payload      = json_decode( (string) $row['payload_json'], true );
            $job_actors[] = (int) ( is_array( $payload ) ? ( $payload['actor_id'] ?? 0 ) : 0 );
        }
        self::assertNotContains( $admin, $job_actors, 'the administrator job is dropped' );
        self::assertContains( $patient, $job_actors, 'the patient job is kept' );
        self::assertGreaterThanOrEqual( 1, $map->json_rows_dropped(), 'the dropped job is counted' );

        $context = json_decode( (string) $db->fetchValue( 'SELECT context_json FROM %i WHERE message = %s', [ $db->table('cpms_operational_logs'), 'booking.rescheduled' ] ), true );
        self::assertIsArray( $context );
        self::assertNull( $context['wp_user_id'], 'the administrator field of the log is JSON null' );
        self::assertSame( 'w9', $context['note'], 'the free text of the log is unchanged' );

        self::assertSame( $admin_before, $this->user_row( $admin ), 'the skipped administrator account is not changed' );
        self::assertSame( $patient_before, $this->user_row( $patient ), 'the patient account is not changed' );
    }

    /** @return array<string, string|null>|null */
    private function user_row( int $id ): ?array {
        $db  = App::db();
        $row = $db->fetchRow( 'SELECT ID, user_login, user_email, user_pass FROM %i WHERE ID = %d', [ $db->wpdb()->users, $id ] );

        return is_array( $row ) ? $row : null;
    }

    /** @param array<string, mixed> $payload @return array<string, string|null> */
    private function job_row( array $payload ): array {
        return [
            'type'         => (string) $payload['type'],
            'payload_json' => json_encode( $payload ),
            'status'       => 'queued',
            'run_after'    => '2026-12-01 00:00:00.000',
            'created_at'   => '2026-12-01 00:00:00.000',
        ];
    }

    /** Empties the CPMS tables of the target (foreign key checks off during the delete), as an empty install. */
    private function empty_cpms_target(): void {
        $db   = App::db();
        $skip = array_map( static fn ( string $short ): string => $db->table( $short ), RestoreTableLoader::SKIP_TABLES );
        $rows = $db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $db->esc_like( $db->table('') ) . '%' ]
        );
        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 0' ) );
        foreach ( $rows as $row ) {
            $name = (string) $row['table_name'];
            if ( ! in_array( $name, $skip, true ) ) {
                self::assertTrue( $db->query( 'DELETE FROM %i', [ $name ] ) );
            }
        }
        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 1' ) );
    }

    private function remove_tree( string $path ): void {
        if ( '' === $path || ! is_dir( $path ) ) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $items as $item ) {
            $item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
        }
        rmdir( $path );
    }
}
