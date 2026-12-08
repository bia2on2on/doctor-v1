<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Backup;

use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;

/** The prepared-target restore sequence, invoked behind the host gate. */
final class RestoreApplyOrchestrator {
    /**
     * @param \Closure(): void $require_empty
     * @param \Closure(mixed): void $require_schema
     * @param \Closure(string, array): void $restore_files
     */
    public function __construct(
        private readonly CpmsDb $db,
        private readonly BackupService $backups,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        private readonly \Closure $require_empty,
        private readonly \Closure $require_schema,
        private readonly \Closure $restore_files
    ) {
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public function apply( string $backup_id, string $dir, array $manifest, string $source, bool $include_files, int $recovery_admin_id ): array {
        $pre = $this->backups->restorePreflight( $backup_id );
        if ( ! $pre['restore_safe'] ) {
            throw BackupException::of( 'CLINIC_BACKUP_PREFLIGHT_FAILED', 'restore preflight failed' );
        }
        $verified = LocalBackupVerifier::verify( $dir, $backup_id );
        if ( ! $verified['ok'] || ! is_array( $verified['manifest'] ) || $verified['manifest'] !== $manifest ) {
            throw BackupException::of( 'CLINIC_BACKUP_PREFLIGHT_FAILED', 'restore preflight failed' );
        }
        ( $this->require_empty )();
        $version = $manifest['db']['migration_version'] ?? null;
        ( $this->require_schema )( $version );
        if ( ! is_string( $version ) || '' === $version ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'Backup DB migration version is unavailable.' );
        }

        $snapshot = ( new WpUserSnapshotExporter( $this->db ) )->read_and_verify_snapshot( $dir, $manifest );
        $map      = ( new RestoreUserIdMap( $this->db ) )->build( $snapshot, $recovery_admin_id );
        $loader   = new RestoreTableLoader( $this->db );
        $reader   = new RestoreDumpReader( $dir . '/db.sql' );
        $plan     = $loader->preflight( $reader, $version, $map );
        $loaded   = $loader->load( $plan, new RestoreDumpReader( $dir . '/db.sql' ), $map );

        if ( $include_files && is_dir( $dir . '/storage' ) ) {
            ( $this->restore_files )( $dir . '/storage', (array) ( $manifest['storage']['files'] ?? [] ) );
        }

        $safety = 'skipped_prepared_empty';
        $this->audit->log(
            'RESTORE_APPLIED',
            null,
            'backup',
            null,
            null,
            null,
            null,
            [
                'backup_id'         => $backup_id,
                'safety_backup'     => $safety,
                'source'            => $source,
                'source_prefix'     => $plan['source_prefix'],
                'target_prefix'     => $plan['target_prefix'],
                'legacy_unverified' => (bool) $pre['legacy_unverified'],
                'tables'            => $loaded['tables'],
                'rows'              => $loaded['rows'],
                'files'             => $include_files ? (int) ( $manifest['storage']['count'] ?? 0 ) : 0,
            ]
        );
        $this->op->info(
            'RESTORE_APPLIED',
            [
                'backup_id'     => $backup_id,
                'safety_backup' => $safety,
                'source'        => $source,
            ]
        );
        $pre['safety_backup'] = $safety;

        return $pre;
    }
}
