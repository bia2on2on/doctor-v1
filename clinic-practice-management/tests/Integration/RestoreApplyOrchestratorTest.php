<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Backup\RestoreApplyOrchestrator;
use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Application\Backup\RestoreBarrierStore;
use ClinicCore\Application\Backup\RestoreFileFence;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

final class RestoreApplyOrchestratorTest extends WP_UnitTestCase {
    private string $base;
    private string $file;
    private string $id;
    private string $dir;
    private string $login;
    private int $old_user;
    private int $old_admin;
    private int $clinic;
    private string $staging;
    private RestoreFileFence $fence;
    private BackupService $service;
    private bool $barrier_seen = false;
    private bool $fail_file_restore = false;
    /** @var array<string, mixed> */
    private array $manifest;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        $this->base = sys_get_temp_dir() . '/cpms-orchestrator-' . bin2hex( random_bytes( 5 ) );
        mkdir( $this->base . '/files', 0750, true );
        $this->staging = $this->base . '/staging';
        mkdir( $this->staging, 0700, true );
        touch( $this->staging . '/.cpms-restore-staging.lock' );
        chmod( $this->staging . '/.cpms-restore-staging.lock', 0600 );
        $this->fence = new RestoreFileFence( static fn (): array => [ '1 0 0:0 / / rw - ext4 /dev/test rw' ] );
        $db = App::db();
        $this->service = new BackupService( $db, ProtectedBackupStore::active( $this->base . '/backups' ), new BackupSqlDumper( $db ), App::installationSettings(), App::audit(), App::op(), $this->base . '/files', $this->fence, $this->staging, function ( string $storage, array $files ): void {
            $this->barrier_seen = RestoreBarrierGate::blocked();
            if ( $this->fail_file_restore ) {
                throw BackupException::of( 'CLINIC_BACKUP_IO', 'synthetic restore file failure' );
            }
            $restore = $this->private_closure( 'restoreFiles' );
            $restore( $storage, $files );
        } );
        $this->empty_target();
        $now = $db->nowUtcSql();
        self::assertTrue( $db->insert( 'cpms_organizations', [ 'id' => 8, 'name' => 'Source', 'slug' => 'source-org', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'id' => 8, 'organization_id' => 8, 'name' => 'Source', 'slug' => 'source-clinic', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        $this->clinic = 8;
        App::settingsFactory()->forClinic( $this->clinic )->set( 'files.storage_path', $this->base . '/files' );
        Settings::flushCache();
        $this->login = 'ora_' . bin2hex( random_bytes( 4 ) );
        $this->old_user = (int) self::factory()->user->create( [ 'user_login' => $this->login, 'user_email' => $this->login . '@example.test', 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
        self::assertTrue( $db->insert( 'cpms_notifications', [ 'clinic_id' => $this->clinic, 'recipient_wp_user_id' => $this->old_user, 'channel' => 'internal', 'template' => 'restore.test', 'payload_json' => '{}', 'status' => 'queued', 'attempts' => 0, 'created_at' => $now ] ) );
        $this->old_admin = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        self::assertTrue( $db->query( 'UPDATE %i SET status_updated_by_wp_user_id = %d WHERE id = %d', [ $db->table( 'cpms_clinics' ), $this->old_admin, $this->clinic ] ) );
        $this->file = $this->base . '/files/' . $this->clinic . '/a3/' . str_repeat( 'c', 32 ) . '.pdf';
        mkdir( dirname( $this->file ), 0750, true );
        file_put_contents( $this->file, 'source file' );
        $meta = $this->service->createBackup( 'orchestrator-test' );
        $this->id = (string) $meta['backup_id'];
        $this->dir = $this->base . '/backups/' . $this->id;
        $manifest = json_decode( (string) file_get_contents( $this->dir . '/manifest.json' ), true );
        self::assertIsArray( $manifest );
        $this->manifest = $manifest;
        self::assertGreaterThan( 0, $this->manifest['storage']['count'] );
        unlink( $this->file );
        $this->empty_target();
        $wpdb = $db->wpdb();
        $wpdb->delete( $wpdb->usermeta, [ 'user_id' => $this->old_user ] );
        $wpdb->delete( $wpdb->users, [ 'ID' => $this->old_user ] );
        clean_user_cache( $this->old_user );
        self::assertTrue( $db->insert( 'cpms_organizations', [ 'id' => 1, 'name' => 'Seed', 'slug' => 'default', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'id' => 1, 'organization_id' => 1, 'name' => 'Seed', 'slug' => 'default', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        Settings::flushCache();
    }

    protected function tearDown(): void {
        if ( get_userdata( $this->old_admin ) ) {
            wp_delete_user( $this->old_admin );
        }
        $this->remove_tree( $this->base );
        foreach ( [ InstallationSettings::OPTION_BACKUP_ENABLED, InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS, InstallationSettings::OPTION_BACKUP_KEEP_COUNT, InstallationSettings::OPTION_BACKUP_STORAGE_PATH, InstallationSettings::OPTION_BACKUP_LAST_RUN_AT ] as $option ) {
            delete_option( $option );
        }
        Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    /**
     * Reached guard: real artifact verification, user mapping and loader seed replacement.
     * Fails without: the restored notification lacks a newly created recipient or the seed survives.
     * Reached guard: file callback observes the loaded clinic before copying the file.
     * Fails without: copying before the database load leaves the callback without the source clinic.
     * Reached guard: prepared restore returns the skipped safety marker and records no backup creation.
     * Fails without: a safety backup adds BACKUP_CREATED rows or an additional artifact.
     */
    public function test_real_artifact_loads_before_files_without_safety_backup(): void {
        $db = App::db();
        $observed = false;
        $restore = $this->private_closure( 'restoreFiles' );
        $orchestrator = $this->orchestrator( function ( string $dir, array $files ) use ( &$observed, $db, $restore ): void {
            $observed = 1 === (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = %d AND slug = %s', [ $db->table( 'cpms_clinics' ), 8, 'source-clinic' ] );
            $restore( $dir, $files );
        } );
        $result = $orchestrator->apply( $this->id, $this->dir, $this->manifest, 'active', true, 0 );
        $new = (int) $db->fetchValue( 'SELECT ID FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $this->login ] );
        self::assertGreaterThan( 0, $new );
        self::assertNotSame( $this->old_user, $new );
        self::assertSame( $new, (int) $db->fetchValue( 'SELECT recipient_wp_user_id FROM %i WHERE template = %s', [ $db->table( 'cpms_notifications' ), 'restore.test' ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = 1', [ $db->table( 'cpms_clinics' ) ] ) );
        self::assertTrue( $observed );
        self::assertSame( 'source file', file_get_contents( $this->file ) );
        self::assertSame( 'skipped_prepared_empty', $result['safety_backup'] );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE message = %s', [ $db->table( 'cpms_operational_logs' ), 'BACKUP_CREATED' ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE action = %s', [ $db->table( 'cpms_audit_logs' ), 'BACKUP_CREATED' ] ) );
        self::assertCount( 1, glob( $this->base . '/backups/cpms-backup-*' ) );
    }

    /**
     * Reached guard: BackupService acquires the test-local fence, persists the barrier, and runs the real orchestrator before verified clearance.
     * Fails without: actor id zero would leave the target seed and file unrestored, or the skipped administrator reference would be misapplied.
     */
    public function test_service_apply_restores_cli_snapshot_with_admin_skipped_under_barrier(): void {
        wp_set_current_user( 0 );
        $snapshot_admins = array_filter( $this->manifest['wp_users']['snapshot']['users'] ?? [], fn ( array $user ): bool => $this->old_admin === (int) ( $user['ID'] ?? 0 ) && in_array( 'administrator', (array) ( $user['roles'] ?? [] ), true ) );
        self::assertNotEmpty( $snapshot_admins, 'the backup artifact contains the referenced administrator' );
        self::assertTrue( (bool) wp_delete_user( $this->old_admin ), 'the fresh target does not contain the snapshot administrator' );
        clean_user_cache( $this->old_admin );
        self::assertSame( 0, get_current_user_id(), 'the CLI recovery administrator id is zero' );

        $result = $this->service->restoreApply( $this->id, true );
        $db = App::db();
        $new = (int) $db->fetchValue( 'SELECT ID FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $this->login ] );
        self::assertGreaterThan( 0, $new, 'the referenced patient account is created' );
        self::assertFalse( get_userdata( $this->old_admin ), 'the administrator in the backup stays skipped' );
        self::assertNull( $db->fetchValue( 'SELECT status_updated_by_wp_user_id FROM %i WHERE id = %d', [ $db->table( 'cpms_clinics' ), $this->clinic ] ), 'the nullable administrator reference is cleared, not reassigned' );
        self::assertSame( $new, (int) $db->fetchValue( 'SELECT recipient_wp_user_id FROM %i WHERE template = %s', [ $db->table( 'cpms_notifications' ), 'restore.test' ] ) );
        self::assertSame( 'source file', file_get_contents( $this->file ) );
        self::assertSame( 'skipped_prepared_empty', $result['safety_backup'] );
        self::assertTrue( $this->barrier_seen, 'the real file callback observes the barrier before file writes' );
        self::assertFalse( ( new RestoreBarrierStore() )->is_set(), 'verified completion clears the marker' );
    }

    /**
     * Reached guard: the prepared target check sees an extra clinic before loading.
     * Fails without: the extra clinic would be deleted by seed replacement.
     */
    public function test_populated_target_refuses_before_writes(): void {
        $db = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'id' => 2, 'organization_id' => 1, 'name' => 'Other', 'slug' => 'other', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        $writes = [];
        $spy = static function ( string $sql ) use ( &$writes ): string {
            if ( preg_match( '/^\\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER)\\b/i', $sql ) ) {
                $writes[] = $sql;
            }
            return $sql;
        };
        add_filter( 'query', $spy );
        try {
            $this->orchestrator()->apply( $this->id, $this->dir, $this->manifest, 'active', true, 0 );
            self::fail( 'Expected target refusal.' );
        } catch ( BackupException $error ) {
            self::assertSame( 'RESTORE_TARGET_NOT_EMPTY', $error->getErrorCode() );
        } finally {
            remove_filter( 'query', $spy );
        }
        self::assertSame( [], $writes );
        self::assertFileDoesNotExist( $this->file );
        self::assertSame( 1, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = 2', [ $db->table( 'cpms_clinics' ) ] ) );
    }

    /**
     * Reached guard: the loader transaction encounters a refused notification insert.
     * Fails without: the created user and deleted seed would remain, or the file would be copied.
     */
    public function test_loader_failure_rolls_back_and_does_not_copy_files(): void {
        $db = App::db();
        $hits = 0;
        $table = $db->table( 'cpms_notifications' );
        $fail = static function ( string $sql ) use ( &$hits, $table ): string {
            if ( str_starts_with( $sql, 'INSERT INTO `' . $table . '`' ) ) {
                ++$hits;
                return 'INSERT INTO `missing_restore_test_table` (`bad`) VALUES (1)';
            }
            return $sql;
        };
        add_filter( 'query', $fail );
        try {
            $this->orchestrator()->apply( $this->id, $this->dir, $this->manifest, 'active', true, 0 );
            self::fail( 'Expected load refusal.' );
        } catch ( BackupException $error ) {
            self::assertSame( 'RESTORE_LOAD_FAILED', $error->getErrorCode() );
        } finally {
            remove_filter( 'query', $fail );
        }
        self::assertSame( 1, $hits );
        self::assertSame( 1, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = 1 AND slug = %s', [ $db->table( 'cpms_clinics' ), 'default' ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $this->login ] ) );
        self::assertFileDoesNotExist( $this->file );
    }

    /**
     * Reached guard: the real service refuses when the existing fence rejects mount evidence.
     * Fails without: restore would load the source rows without supported local locking.
     */
    public function test_service_refuses_an_unsupported_lock_host(): void {
        $unsupported = new RestoreFileFence( static fn () => false );
        $service = new BackupService( App::db(), $this->service->store(), new BackupSqlDumper( App::db() ), App::installationSettings(), App::audit(), App::op(), $this->base . '/files', $unsupported, $this->staging );
        try {
            $service->restoreApply( $this->id, true );
            self::fail( 'Expected local-lock refusal.' );
        } catch ( BackupException $error ) {
            self::assertSame( 'RESTORE_FILE_LOCK_UNSUPPORTED', $error->getErrorCode() );
        }
        self::assertFileDoesNotExist( $this->file );
        self::assertSame( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM %i WHERE user_login = %s', [ App::db()->wpdb()->users, $this->login ] ) );
        self::assertFalse( ( new RestoreBarrierStore() )->is_set(), 'unsupported host refuses before the barrier begins' );
    }

    /**
     * Reached guard: the real orchestrator fails after DB load, records RESTORE_FAILED_NEEDS_TEARDOWN and leaves gate active.
     * Fails without: the marker would clear after partial writes or a retry would load over the populated target.
     */
    public function test_post_load_failure_keeps_barrier_and_retry_refuses_nonempty_target(): void {
        $this->fail_file_restore = true;
        try {
            $this->service->restoreApply( $this->id, true );
            self::fail( 'Expected injected post-load file failure.' );
        } catch ( BackupException $error ) {
            self::assertSame( 'RESTORE_FAILED_NEEDS_TEARDOWN', $error->getErrorCode() );
        }
        self::assertTrue( $this->barrier_seen, 'file failure occurs while the barrier is set' );
        $marker = get_option( RestoreBarrierStore::OPTION );
        self::assertSame( 'RESTORE_FAILED_NEEDS_TEARDOWN', $marker['state'] );
        self::assertSame( 1, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = %d AND slug = %s', [ App::db()->table( 'cpms_clinics' ), $this->clinic, 'source-clinic' ] ), 'the failure follows committed table load' );
        self::assertInstanceOf( \WP_Error::class, RestoreBarrierGate::guard_rest( null ) );
        try {
            $this->service->restoreApply( $this->id, true );
            self::fail( 'Retry against the partially loaded target must refuse.' );
        } catch ( BackupException $error ) {
            self::assertSame( 'RESTORE_TARGET_NOT_EMPTY', $error->getErrorCode() );
        }
        $this->service->restore_teardown();
        self::assertFalse( ( new RestoreBarrierStore() )->is_set(), 'fenced teardown revokes imported state before clearance' );
    }

    /**
     * Reached guard: parsed identifiers map to the prepared target.
     * Fails without: the different-prefix artifact is refused before the file copy.
     */
    public function test_prefix_mapping_restores_artifact(): void {
        $sql = (string) file_get_contents( $this->dir . '/db.sql' );
        $old = App::db()->table( '' );
        self::assertStringContainsString( '`' . $old, $sql );
        $sql = str_replace( '-- ---- table: ' . $old, '-- ---- table: other_' . $old, $sql );
        $sql = str_replace( '`' . $old, '`other_' . $old, $sql );
        file_put_contents( $this->dir . '/db.sql', $sql );
        $this->manifest['db']['sha256'] = hash( 'sha256', $sql );
        $json = (string) json_encode( $this->manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        file_put_contents( $this->dir . '/manifest.json', $json );
        file_put_contents( $this->dir . '/manifest.json.sha256', hash( 'sha256', $json ) );
        $result = $this->orchestrator()->apply( $this->id, $this->dir, $this->manifest, 'active', true, 0 );
        self::assertSame( 'skipped_prepared_empty', $result['safety_backup'] );
        self::assertFileExists( $this->file );
        self::assertSame( 'source file', file_get_contents( $this->file ) );
        self::assertSame( 1, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = %d AND slug = %s', [ App::db()->table( 'cpms_clinics' ), 8, 'source-clinic' ] ) );
    }

    private function orchestrator( ?\Closure $files = null ): RestoreApplyOrchestrator {
        return new RestoreApplyOrchestrator( App::db(), $this->service, App::audit(), App::op(), $this->private_closure( 'require_empty_restore_target' ), $this->private_closure( 'require_restore_schema' ), $files ?? $this->private_closure( 'restoreFiles' ) );
    }

    private function private_closure( string $name ): \Closure {
        return ( new \ReflectionMethod( BackupService::class, $name ) )->getClosure( $this->service );
    }

    private function empty_target(): void {
        $db = App::db();
        $skip = array_map( static fn ( string $short ): string => $db->table( $short ), RestoreTableLoader::SKIP_TABLES );
        $tables = $db->fetch_all_strict( 'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s', [ $db->esc_like( $db->table( '' ) ) . '%' ] );
        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 0' ) );
        foreach ( $tables as $row ) {
            $name = (string) $row['table_name'];
            if ( ! in_array( $name, $skip, true ) ) {
                self::assertTrue( $db->query( 'DELETE FROM %i', [ $name ] ) );
            }
        }
        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 1' ) );
    }

    private function remove_tree( string $path ): void {
        if ( ! is_dir( $path ) ) {
            return;
        }
        $items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $items as $item ) {
            if ( $item->isDir() ) {
                rmdir( $item->getPathname() );
            } else {
                unlink( $item->getPathname() );
            }
        }
        rmdir( $path );
    }
}
