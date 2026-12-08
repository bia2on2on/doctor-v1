<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Backup\RestoreApplyOrchestrator;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

abstract class RestorePrefixMappingFixture extends WP_UnitTestCase {
    use RealTableMigrations;
    protected string $base;
    protected string $file;
    protected string $id;
    protected string $dir;
    protected string $login;
    protected int $old_user;
    protected int $clinic;
    protected BackupService $service;
    /** @var array<string, mixed> */
    protected array $manifest;

    protected function setUp(): void {
        parent::setUp();
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        Settings::flushCache();
        App::resetScope();
        $this->base = sys_get_temp_dir() . '/cpms-orchestrator-' . bin2hex( random_bytes( 5 ) );
        mkdir( $this->base . '/files', 0750, true );
        $db = App::db();
        $this->service = new BackupService( $db, ProtectedBackupStore::active( $this->base . '/backups' ), new BackupSqlDumper( $db ), App::installationSettings(), App::audit(), App::op(), $this->base . '/files' );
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
        $this->remove_tree( $this->base );
        foreach ( [ InstallationSettings::OPTION_BACKUP_ENABLED, InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS, InstallationSettings::OPTION_BACKUP_KEEP_COUNT, InstallationSettings::OPTION_BACKUP_STORAGE_PATH, InstallationSettings::OPTION_BACKUP_LAST_RUN_AT ] as $option ) {
            delete_option( $option );
        }
        Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    protected function rewrite_dump( callable $change ): void {
        $sql = (string) file_get_contents( $this->dir . '/db.sql' );
        $sql = $change( $sql );
        file_put_contents( $this->dir . '/db.sql', $sql );
        $this->manifest['db']['sha256'] = hash( 'sha256', $sql );
        $json = (string) json_encode( $this->manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        file_put_contents( $this->dir . '/manifest.json', $json );
        file_put_contents( $this->dir . '/manifest.json.sha256', hash( 'sha256', $json ) );
    }

    protected function change_source_prefix(): string {
        $old = App::db()->dbPrefix();
        $new = 'source_' . $old;
        $this->rewrite_dump( static function ( string $sql ) use ( $old, $new ): string {
            $sql = str_replace( '-- ---- table: ' . $old . 'cpms_', '-- ---- table: ' . $new . 'cpms_', $sql );
            return str_replace( '`' . $old . 'cpms_', '`' . $new . 'cpms_', $sql );
        } );
        return $new;
    }

    protected function run_restore(): array {
        return $this->orchestrator()->apply( $this->id, $this->dir, $this->manifest, 'active', true, 0 );
    }

    protected function real_tables( callable $fn ) {
        return $this->withRealTables( $fn );
    }

    protected function orchestrator( ?\Closure $files = null ): RestoreApplyOrchestrator {
        return new RestoreApplyOrchestrator( App::db(), $this->service, App::audit(), App::op(), $this->private_closure( 'require_empty_restore_target' ), $this->private_closure( 'require_restore_schema' ), $files ?? $this->private_closure( 'restoreFiles' ) );
    }

    protected function private_closure( string $name ): \Closure {
        return ( new \ReflectionMethod( BackupService::class, $name ) )->getClosure( $this->service );
    }

    protected function empty_target(): void {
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

    protected function remove_tree( string $path ): void {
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
