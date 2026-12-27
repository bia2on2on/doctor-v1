<?php

declare(strict_types=1);

namespace ClinicCore\Application\Backup;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Backup\BackupManifest;
use ClinicCore\Domain\Backup\SqlStatementSplitter;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Backup\RestorePatientLoginKeyValidator;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Storage\LocalFileStorage;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;
use ClinicCore\Infrastructure\Storage\StorageConfigurationException;
use ClinicCore\Settings\InstallationSettings;

/**
 * سرویس بکاپ/بازیابی (F10 — spec §22–§25) + M-2 multi-clinic active storage.
 *
 * CREATE : db.sql (cpms_* فقط) + mirror storage از **تمام** ریشه‌های فعال بالینی
 *          (هر Clinic ریشهٔ فعال خودش) + مانیفست (sha256 هر فایل + تعداد ردیف‌ها)
 *          در ProtectedBackupStore.
 * VERIFY : تمامیت کامل روی دیسک (همه‌ی هش‌ها + مانیفست).
 * PRUNE  : Retention (پیش‌فرض ۱۴ نسخه — تنظیم‌پذیر؛ Keep newest N).
 * RESTORE: Preflight → Safety Backup → اعمال SQL + بازگردانی storage به ریشهٔ
 *          فعالِ هر Clinic (بر اساس clinic_id در مسیر نسبی)، با حفظ هویت tenant.
 *
 * OD-7 — پیش‌فرض خارج DocumentRoot؛ داخل webroot = Fail-Closed.
 * OD-9 — تفکیک مبدأ/مقصد بکاپ.
 * M-2 GREEN — backup.run سطح نصب، بدون Clinic-bound Settings.
 * Multi-Clinic File Roots — بکاپ نصب‌گسترده باید **همهٔ** فایل‌های فعالِ همهٔ
 * Clinicها را شامل شود، نه فقط ریشهٔ پیش‌فرض یا Clinic جاری. منبعِ معتبر:
 * جدول cpms_clinics + cpms_settings (files.storage_path per-Clinic). بدون
 * استفاده از Clinic جاری/اول/1/clinic_id=0/payload.
 */
final class BackupService
{
    // Slice 2C: منبع حقیقتِ یگانهٔ وضعیتِ sidecar در `LocalBackupVerifier` است —
    // این‌ها فقط alias هستند تا هیچ درفتِ معنایی بین دو مسیر ممکن نشود.
    // (وضعیتِ 'ok' عمداً alias نشده: تنها مصرف‌کننده‌اش خودِ delegate بود.)
    private const MANIFEST_HASH_MISSING  = LocalBackupVerifier::HASH_MISSING;
    private const MANIFEST_HASH_MISMATCH = LocalBackupVerifier::HASH_MISMATCH;

    public const ENGINE_VERSION = '1.0.0';

    public function __construct(
        private readonly CpmsDb $db,
        private readonly ProtectedBackupStore $store,
        private readonly BackupSqlDumper $dumper,
        private readonly InstallationSettings $installationSettings,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        private readonly string $filesBasePath, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve existing named-argument compatibility.
        private readonly ?RestoreFileFence $restore_file_fence = null,
        private readonly ?string $restore_staging_directory = null,
        private readonly ?\Closure $restore_files_callback = null
    ) {
    }

    public function store(): ProtectedBackupStore
    {
        return $this->store;
    }

    /**
     * @return list<string> Normalized active roots from every Clinic's installed backup model.
     * @throws BackupException If the authoritative Clinic/settings inventory cannot be resolved.
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Narrow read-only access to the existing installation-wide storage enumeration.
    public function activeClinicalStorageRoots(): array {
        return array_keys( $this->enumerateActiveClinicalStorageRoots( true ) );
    }

    // ================= CREATE / LIST / VERIFY / DELETE / PRUNE =================

    /**
     * بکاپ جدید — فقط در مخزن فعال. اگر ریشهٔ فعال داخل DocumentRoot باشد
     * این فراخوانی Fail-Closed خطا می‌دهد؛ هیچ fallback بی‌صدایی نیست (OD-9).
     *
     * @return array<string, mixed>
     */
    public function createBackup(string $note = '', int $now = 0): array
    {
        return $this->createBackupTo($this->store, $note, $now);
    }

    /**
     * @return array<string, mixed>
     */
    private function createBackupTo(ProtectedBackupStore $destination, string $note = '', int $now = 0): array
    {
        $now = $now > 0 ? $now : time();
        $backupId = 'cpms-backup-' . gmdate('Ymd-His', $now) . '-' . substr(bin2hex(random_bytes(4)), 0, 8);

        $dir = $destination->createDir($backupId);
        $sqlFile = $dir . '/db.sql';
        $storageDir = $dir . '/storage';

        // ۱) DB dump (cpms_*)
        $tableStats = $this->dumper->dumpToFile($sqlFile);
        $sqlSha = $this->hashFile($sqlFile);

        // ۲) Mirror فایل‌های پزشکی از **تمام** ریشه‌های فعال (multi-clinic)
        $files = $this->mirrorActiveStorages($storageDir);

        // ۲.۵) Snapshot غیرامنیتی کاربران وردپرس ارجاع‌شده در جدول‌های CPMS.
        $wp_users_meta = ( new WpUserSnapshotExporter( $this->db ) )->export_manifest_section();

        // ۳) مانیفست
        $manifest = [
            'schema_version' => BackupManifest::SCHEMA_VERSION,
            'engine' => BackupManifest::ENGINE,
            'engine_version' => self::ENGINE_VERSION,
            'backup_id' => $backupId,
            'created_at' => gmdate('c', $now),
            'note' => mb_substr($note, 0, 200),
            'db' => ['file' => 'db.sql', 'sha256' => $sqlSha, 'tables' => $tableStats],
            'storage' => [
                'root' => 'storage',
                'files' => $files['list'],
                'count' => $files['count'],
                'bytes' => $files['bytes'],
            ],
            'wp_users'       => $wp_users_meta,
            'meta' => [
                'wp_version' => function_exists('get_bloginfo') ? (string) get_bloginfo('version') : '',
                'php_version' => PHP_VERSION,
                'cpms_version' => defined('CPMS_VERSION') ? CPMS_VERSION : 'dev',
            ],
        ];
        $manifest['db']['migration_version'] = $this->schema_head();
        $errors = BackupManifest::validate($manifest);
        if ($errors !== []) {
            throw BackupException::of('CLINIC_BACKUP_MANIFEST', 'manifest invalid: ' . implode('; ', $errors));
        }
        $manifestJson = (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        file_put_contents($dir . '/manifest.json', $manifestJson);
        file_put_contents($dir . '/manifest.json.sha256', hash('sha256', $manifestJson));

        $this->installationSettings->setBackupLastRunAt($now);
        $this->op->info('BACKUP_CREATED', [
            'backup_id' => $backupId,
            'tables' => count($tableStats),
            'rows' => array_sum(array_map(static fn (array $t): int => (int) $t['rows'], $tableStats)),
            'storage_files' => $files['count'],
            'storage_bytes' => $files['bytes'],
        ]);
        $this->audit->log('BACKUP_CREATED', null, 'backup', null, null, null, null, [
            'backup_id' => $backupId,
            'tables' => count($tableStats),
            'storage_files' => $files['count'],
        ]);

        $this->pruneStore($destination);

        return $this->backupMetaIn($destination, $backupId) ?? ['backup_id' => $backupId];
    }

    /**
     * Schema head: MAX(version) over the migration ledger — the value
     * require_restore_schema() compares against below. MigrationRunner::
     * currentVersion() reads the same ledger with ORDER BY version DESC
     * LIMIT 1 (MigrationRunner.php), which yields the same value.
     */
    private function schema_head(): string {
        $ledger = $this->db->table( 'schema_migrations' );
        $rows   = $this->db->fetch_all_strict( 'SELECT MAX(version) AS version FROM %i', [ $ledger ] );
        $head   = $rows[0]['version'] ?? null;

        return is_string( $head ) ? $head : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBackups(): array
    {
        return $this->listMetasIn($this->store);
    }

    private function manifestHashState(string $dir): string
    {
        return LocalBackupVerifier::manifestHashState( $dir );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function backupMeta(string $backupId): ?array
    {
        return $this->backupMetaIn($this->store, $backupId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function backupMetaIn(ProtectedBackupStore $store, string $backupId): ?array
    {
        if (!$store->exists($backupId)) {
            return null;
        }
        $dir = $store->dirOf($backupId);
        $raw = $this->readManifestIn($store, $backupId);
        if ($raw === null) {
            return null;
        }
        $shaState = $this->manifestHashState($dir);
        $idMatches = (string) ($raw['backup_id'] ?? '') === $backupId;
        if (!BackupManifest::isValid($raw) || !$idMatches || $shaState === self::MANIFEST_HASH_MISMATCH) {
            $integrity = 'corrupt';
        } elseif ($shaState === self::MANIFEST_HASH_MISSING) {
            $integrity = 'legacy_unverified';
        } else {
            $integrity = 'ok_quick';
        }

        return [
            'backup_id' => $backupId,
            'created_at' => (string) ($raw['created_at'] ?? ''),
            'note' => (string) ($raw['note'] ?? ''),
            'tables' => count((array) ($raw['db']['tables'] ?? [])),
            'rows' => array_sum(array_map(static fn (array $t): int => (int) $t['rows'], (array) ($raw['db']['tables'] ?? []))),
            'storage_files' => (int) ($raw['storage']['count'] ?? 0),
            'storage_bytes' => (int) ($raw['storage']['bytes'] ?? 0),
            'integrity' => $integrity,
            'engine_version' => (string) ($raw['engine_version'] ?? ''),
            'manifest_valid' => BackupManifest::isValid($raw),
        ];
    }

    /**
     * @return array{ok: bool, errors: list<string>, warnings: list<string>}
     */
    public function verifyBackup(string $backupId): array
    {
        return $this->verifyIn($this->resolveSourceStore($backupId), $backupId);
    }

    /**
     * Slice 2C: همان راستی‌آزماییِ تثبیت‌شده، از منبع یگانه (`LocalBackupVerifier`)؛
     * شکلِ نتیجهٔ عمومیِ این متد (ok/errors/warnings) ثابت است؛ diagnostics به
     * categoryهای allowlist‌شده محدودند تا هیچ مسیر/جزئیات exception یا driver افشا نشود.
     *
     * @return array{ok: bool, errors: list<string>, warnings: list<string>}
     */
    private function verifyIn(ProtectedBackupStore $source, string $backupId): array
    {
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- نامِ پارامترِ این متدِ موجود است.
        $result = LocalBackupVerifier::verify( $source->dirOf( $backupId ), $backupId );
        unset( $result['manifest'] );

        return $result;
    }

    public function deleteBackup(string $backupId): void
    {
        $this->store->delete($backupId);
        $this->audit->log('BACKUP_DELETED', null, 'backup', null, null, null, null, ['backup_id' => $backupId]);
        $this->op->info('BACKUP_DELETED', ['backup_id' => $backupId]);
    }

    /**
     * @return list<string>
     */
    public function prune(int $keep = 0): array
    {
        return $this->pruneStore($this->store, $keep);
    }

    /**
     * @return list<string>
     */
    private function pruneStore(ProtectedBackupStore $store, int $keep = 0): array
    {
        $keep = $keep > 0 ? $keep : max(1, $this->installationSettings->getBackupKeepCount());
        $metas = $this->listMetasIn($store);
        $removed = [];
        foreach (array_slice($metas, $keep) as $old) {
            $id = (string) $old['backup_id'];
            try {
                $store->delete($id);
                $this->audit->log('BACKUP_DELETED', null, 'backup', null, null, null, null, ['backup_id' => $id]);
                $this->op->info('BACKUP_DELETED', ['backup_id' => $id]);
                $removed[] = $id;
            } catch (BackupException $e) {
                $this->op->warning('BACKUP_PRUNE_FAILED', ['backup_id' => $id, 'error' => $e->getErrorCode()]);
            }
        }
        if ($removed !== []) {
            $this->op->info('BACKUP_PRUNE', ['removed' => $removed]);
        }

        return $removed;
    }

    // ================= RESTORE =================

    /**
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established public restore-preflight API.
    public function restorePreflight(
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve existing named-argument compatibility.
        string $backupId,
        ?ProtectedBackupStore $source_override = null
    ): array {
        // Remote reconstruction supplies its unique, private staging store here;
        // existing callers continue to resolve active/legacy sources unchanged.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve the established public parameter name.
        $source = $source_override ?? $this->resolveSourceStore( $backupId );
        $dir = $source->dirOf($backupId);
        $raw = $this->readManifestIn($source, $backupId);
        if ($raw === null) {
            throw BackupException::of('CLINIC_BACKUP_MANIFEST', 'backup manifest missing: ' . $backupId);
        }

        $verify = $this->verifyIn($source, $backupId);
        $rows = array_sum(array_map(static fn (array $t): int => (int) $t['rows'], (array) ($raw['db']['tables'] ?? [])));
        $dbOk = $this->dbOk();

        // Shared restore gates: preflight reports the verdicts that restoreApply
        // enforces by throwing; both call the same functions (no second copy).
        $target_prepared = true;
        try {
            $this->require_empty_restore_target();
        } catch ( \Throwable ) {
            $target_prepared = false;
        }
        $schema_ok = true;
        try {
            $this->require_restore_schema( $raw['db']['migration_version'] ?? null );
        } catch ( \Throwable ) {
            $schema_ok = false;
        }

        return [
            'backup_id' => $backupId,
            'created_at' => (string) $raw['created_at'],
            'integrity_ok' => $verify['ok'],
            'integrity_errors' => $verify['errors'],
            'integrity_warnings' => $verify['warnings'],
            'legacy_unverified' => $this->manifestHashState($dir) === self::MANIFEST_HASH_MISSING,
            'source' => $source->isReadonly() ? 'legacy' : 'active',
            'source_root' => $source->basePath(),
            'tables' => count((array) ($raw['db']['tables'] ?? [])),
            'rows' => $rows,
            'storage_files' => (int) ($raw['storage']['count'] ?? 0),
            'db_reachable' => $dbOk,
            'disk_free_bytes' => function_exists('disk_free_space') ? @disk_free_space($source->basePath()) : null,
            'engine_version' => (string) ($raw['engine_version'] ?? ''),
            'restore_safe' => $verify['ok'] && $dbOk,
            'target_prepared'    => $target_prepared,
            'schema_ok'          => $schema_ok,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve existing named parameters and local identifiers.
    public function restoreApply( string $backupId, bool $confirmed, bool $includeFiles = true, ?int $recoveryAdminId = null ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve existing public API name.
        if (!$confirmed) {
            throw BackupException::of('CLINIC_BACKUP_CONFIRM_REQUIRED', 'restore requires explicit confirmation');
        }
        $pre = $this->restorePreflight( $backupId );
        if (!$pre['restore_safe']) {
            throw BackupException::of('CLINIC_BACKUP_PREFLIGHT_FAILED', 'restore preflight failed');
        }

        $source      = $this->resolveSourceStore( $backupId );
        $sourceLabel = $source->isReadonly() ? 'legacy' : 'active';
        $dir         = $source->dirOf( $backupId );
        $raw         = $this->readManifestIn( $source, $backupId );
        $sql = (string) @file_get_contents($dir . '/db.sql');
        if ($sql === '') {
            throw BackupException::of('CLINIC_BACKUP_IO', 'db.sql empty/missing');
        }
        if ( ! is_array( $raw ) ) {
            throw BackupException::of( 'CLINIC_BACKUP_MANIFEST', 'backup manifest missing' );
        }

        $this->require_empty_restore_target();
        $this->require_restore_schema( $raw['db']['migration_version'] ?? null );
        $attempt_id = bin2hex( random_bytes( 16 ) );
        $directory  = $this->restore_staging_directory ?? PrivateStorageLocation::path( 'cpms-restore-staging' );
        $fence      = $this->restore_file_fence ?? new RestoreFileFence();

        return $this->with_restore_fence(
            $fence,
            $directory,
            function () use ( $backupId, $dir, $raw, $sourceLabel, $includeFiles, $attempt_id, $fence, $directory, $recoveryAdminId ): array {
                $this->require_restore_host( $fence, $directory );
                $lifecycle                   = new RestoreBarrierLifecycle(
                    new RestoreBarrierStore( $directory ),
                    new RestoreIdentityCleanup( $this->db ),
                    $fence,
                    $directory
                );
                $begun                       = false;
                $journal_confirmation_failed = false;
                try {
                    $lifecycle->begin( $attempt_id, $backupId );
                    $begun        = true;
                    $orchestrator = new RestoreApplyOrchestrator(
                        $this->db,
                        $this,
                        $this->audit,
                        $this->op,
                        function (): void {
                            $this->require_empty_restore_target();
                        },
                        function ( mixed $version ): void {
                            $this->require_restore_schema( $version );
                        },
                        function ( string $storage, array $files ): void {
                            if ( null !== $this->restore_files_callback ) {
                                ( $this->restore_files_callback )( $storage, $files );
                                return;
                            }
                            $this->restoreFiles( $storage, $files );
                        }
                    );
                    $result       = $orchestrator->apply(
                        $backupId,
                        $dir,
                        $raw,
                        $sourceLabel,
                        $includeFiles,
                        $recoveryAdminId ?? get_current_user_id()
                    );
                    $verification = $this->restorePreflight( $backupId );
                    if ( ! $verification['restore_safe'] || ! $verification['integrity_ok'] ) {
                        throw BackupException::of( 'RESTORE_POST_APPLY_VERIFICATION_FAILED', 'Restore artifact verification failed after apply.' );
                    }
                    $lifecycle->complete_verified( $attempt_id, true );
                    return $result;
                } catch ( \Throwable $error ) {
                    if ( $begun || ( new RestoreBarrierStore() )->is_set() ) {
                        try {
                            $lifecycle->record_failure( $attempt_id, 'RESTORE_APPLY_FAILED' );
                        } catch ( \Throwable ) {
                            // Keep the durable marker when journal confirmation fails.
                            $journal_confirmation_failed = true;
                        }
                        throw BackupException::of(
                            'RESTORE_FAILED_NEEDS_TEARDOWN',
                            'Restore failed and the barrier remains set. Run `bin/cpms restore teardown` to revoke restored access and clear the marker.',
                            [
                                'cause' => $error instanceof BackupException ? $error->getErrorCode() : 'RESTORE_APPLY_FAILED',
                                'journal_confirmation_failed' => $journal_confirmation_failed,
                            ]
                        );
                    }
                    throw $error;
                }
            }
        );
    }

    // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

    /** Revoke imported identity state before allowing the operator to clear a stranded barrier. */
    public function restore_teardown(): void {
        $directory = $this->restore_staging_directory ?? PrivateStorageLocation::path( 'cpms-restore-staging' );
        $fence     = $this->restore_file_fence ?? new RestoreFileFence();
        $this->with_restore_fence(
            $fence,
            $directory,
            function () use ( $directory, $fence ): void {
                ( new RestoreBarrierLifecycle(
                    new RestoreBarrierStore( $directory ),
                    new RestoreIdentityCleanup( $this->db ),
                    $fence,
                    $directory
                ) )->recover_current();
            }
        );
    }

    /** Run a restore operation while the provisioned local lock is held. */
    private function with_restore_fence( RestoreFileFence $fence, string $directory, callable $worker ): mixed {
        if ( null === $this->restore_staging_directory ) {
            $this->prepare_restore_staging( $directory );
        }
        return $fence->run( $directory, $worker );
    }

    /** Create only the private restore staging lock; unsafe existing paths are left untouched. */
    private function prepare_restore_staging( string $directory ): void {
        if ( ! is_dir( dirname( $directory ) ) ) {
            throw BackupException::of( 'RESTORE_FILE_LOCK_UNSUPPORTED', 'Reliable local restore locking was not proven.' );
        }
        if ( ! is_dir( $directory ) && ! @mkdir( $directory, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- An unavailable private staging directory refuses restore.
            throw BackupException::of( 'RESTORE_FILE_LOCK_UNSUPPORTED', 'Reliable local restore locking was not proven.' );
        }
        if ( realpath( $directory ) !== $directory ) {
            throw BackupException::of( 'RESTORE_FILE_LOCK_UNSUPPORTED', 'Reliable local restore locking was not proven.' );
        }
        $lock = $directory . '/.cpms-restore-staging.lock';
        if ( ! file_exists( $lock ) ) {
            $handle = @fopen( $lock, 'x+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Provision a permanent exclusive local lock, or refuse.
            if ( false !== $handle ) {
                fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Release the provisioning handle.
                if ( ! chmod( $lock, 0600 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set restrictive permissions on the private restore lock.
                    throw BackupException::of( 'RESTORE_FILE_LOCK_UNSUPPORTED', 'Reliable local restore locking was not proven.' );
                }
            }
        }
    }

    /**
     * Refuse targets outside the prepared-restore allowlist; the migration
     * ledger is schema metadata. Preflight and apply both call this function:
     * an install after activation plus the first page load passes, rows outside
     * the allowlist are refused with RESTORE_TARGET_NOT_EMPTY. Restore must
     * happen before license registration and system use; audit rows and
     * license state still count as non-empty.
     */
    private function require_empty_restore_target(): void {
        $ledger = $this->db->table( 'schema_migrations' );
        $tables = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $this->db->esc_like( $this->db->table( '' ) ) . '%' ]
        );
        foreach ( $tables as $row ) {
            $table = (string) $row['table_name'];
            if ( $ledger === $table ) {
                continue;
            }
            if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'Unsupported target table name.' );
            }
            if ( $this->has_disallowed_row( $table ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_EMPTY', 'Restore requires a prepared empty target.' );
            }
        }
    }

    /**
     * True when $table holds a row outside the prepared-restore allowlist.
     * Unlisted tables hold zero rows. Allowed rows: install-time seeds
     * (clinics/organizations id 1 + default slug, locations main slug,
     * license_install id 1, audit_seq id 1), the MIGRATION_START,
     * MIGRATION_DONE, CPMS_ACTIVATED, PHASE2_TZ_DIVERGENCE and LOGIN_FAILED
     * operational-log messages, the jobs.last_tick_at setting, recurring job
     * rows (plus the per-Clinic recall.reminder root scheduled for the default
     * Clinic on a fresh install) regardless of status or attempt count, and
     * rate-limit window rows.
     * Column string comparisons use CAST(... AS BINARY) so case and trailing
     * spaces are byte-exact; NULL checks are unchanged.
     */
    private function has_disallowed_row( string $table ): bool {
        if ( $table === $this->db->table( 'cpms_clinics' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE NOT (id = 1 AND CAST(slug AS BINARY) = %s) LIMIT 1', [ $table, 'default' ] );
        }
        if ( $table === $this->db->table( 'cpms_organizations' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE NOT (id = 1 AND CAST(slug AS BINARY) = %s) LIMIT 1', [ $table, 'default' ] );
        }
        if ( $table === $this->db->table( 'cpms_locations' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE (slug IS NULL OR CAST(slug AS BINARY) <> %s) LIMIT 1', [ $table, 'main' ] );
        }
        if ( $table === $this->db->table( 'cpms_license_install' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE id <> 1 LIMIT 1', [ $table ] );
        }
        if ( $table === $this->db->table( 'cpms_audit_seq' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE id <> 1 LIMIT 1', [ $table ] );
        }
        if ( $table === $this->db->table( 'cpms_operational_logs' ) ) {
            $messages = [ 'MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED' ];
            $in_m     = implode( ', ', array_fill( 0, count( $messages ), '%s' ) );

            return [] !== $this->db->fetch_all_strict(
                "SELECT 1 FROM %i WHERE message IS NULL OR CAST(message AS BINARY) NOT IN ($in_m) LIMIT 1",
                array_merge( [ $table ], $messages )
            );
        }
        if ( $table === $this->db->table( 'cpms_settings' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE `key` IS NULL OR CAST(`key` AS BINARY) <> %s LIMIT 1', [ $table, 'jobs.last_tick_at' ] );
        }
        if ( $table === $this->db->table( 'cpms_jobs' ) ) {
            $types   = array_keys( App::RECURRING_JOBS );
            $types[] = \ClinicCore\Application\Jobs\RecallReminderHandler::JOB;
            $in      = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

            return [] !== $this->db->fetch_all_strict(
                "SELECT 1 FROM %i WHERE type IS NULL OR CAST(type AS BINARY) NOT IN ($in) LIMIT 1",
                array_merge( [ $table ], $types )
            );
        }
        if ( $table === $this->db->table( 'cpms_rate_limits' ) ) {
            return false;
        }

        return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i LIMIT 1', [ $table ] );
    }

    /** Require DB migration metadata, not the backup format version. */
    private function require_restore_schema( mixed $source_version ): void {
        if ( ! is_string( $source_version ) || '' === $source_version ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'Backup DB migration version is unavailable.' );
        }
        $ledger = $this->db->table( 'schema_migrations' );
        if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $ledger ) ) {
            throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'Unsupported migration ledger name.' );
        }
        $rows = $this->db->fetch_all_strict( 'SELECT MAX(version) AS version FROM %i', [ $ledger ] );
        if ( $source_version !== ( $rows[0]['version'] ?? null ) ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'Backup and target DB migration versions differ.' );
        }
    }

    /**
     * Physical table names of a dump that a restore drops before it applies the SQL.
     * Dump names come from SHOW TABLES, so they carry the WordPress prefix (wp_cpms_*); a name
     * without the prefix stem is not a CPMS table and is kept.
     *
     * @param array<int, mixed> $tables dump table entries, each with a `name`.
     * @return list<string>
     */
    private function tables_to_drop( array $tables, string $stem ): array {
        $names = array();
        foreach ( array_values( $tables ) as $t ) {
            $name = (string) ( is_array( $t ) ? ( $t['name'] ?? '' ) : '' );
            if ( str_starts_with( $name, $stem ) ) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** Require the active worker's independently verified local lock. */
    private function require_restore_host( ?RestoreFileFence $fence = null, ?string $directory = null ): void {
        $directory = $directory ?? $this->restore_staging_directory ?? PrivateStorageLocation::path( 'cpms-restore-staging' );
        ( $fence ?? $this->restore_file_fence ?? new RestoreFileFence() )->assert_held( $directory );
    }

    // ================= OD-9: source/destination resolution =================

    private function resolveSourceStore(string $backupId): ProtectedBackupStore
    {
        if ($this->store->exists($backupId)) {
            return $this->store;
        }
        foreach ([ProtectedBackupStore::defaultBasePath(), ProtectedBackupStore::legacyBasePath()] as $base) {
            if ($this->sameBasePath($base, $this->store->basePath())) {
                continue;
            }
            $candidate = ProtectedBackupStore::legacySource($base);
            if ($candidate->exists($backupId)) {
                return $candidate;
            }
        }

        return $this->store;
    }

    /** @return array{ProtectedBackupStore, array<string, mixed>} */
    private function create_restore_safety_backup( string $backup_id ): array {
        $destination = $this->safetyDestinationStore();

        return [ $destination, $this->createBackupTo( $destination, 'pre-restore-safety-' . $backup_id ) ];
    }

    private function safetyDestinationStore(): ProtectedBackupStore
    {
        if (!$this->store->isReadonly()) {
            return $this->store;
        }

        return ProtectedBackupStore::active(ProtectedBackupStore::defaultBasePath());
    }

    private function sameBasePath(string $a, string $b): bool
    {
        $norm = static function (string $p): string {
            return rtrim(str_replace('\\', '/', $p), '/');
        };

        return $norm($a) === $norm($b);
    }

    // ================= Multi-Clinic active storage enumeration =================

    /**
     * منبع معتبر ریشه‌های فعال بالینی: جدول cpms_clinics + cpms_settings (files.storage_path).
     * بدون استفاده از Clinic جاری/اول/1/clinic_id=0/payload و بدون مالک مصنوعی 0.
     *
     * CASE A — خطای کوئری/DB: FAIL CLOSED با کد پایدار CLINIC_BACKUP_ENUMERATION_FAILED
     * CASE B — کوئری موفق و صفر Clinic: مجموعهٔ بالینی خالی معتبر است (database-only backup)
     *
     * @return array<string, list<int>> map normalizedBasePath => list clinicIds using it
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing private enumerator name while adding strict recovery mode.
    private function enumerateActiveClinicalStorageRoots( bool $fail_closed_on_settings_lookup_failure = false ): array
    {
        $rootsMap = []; // normalized => clinicIds

        try {
            $clinicRows = $this->db->fetchAll('SELECT id FROM ' . $this->db->table('cpms_clinics'));
        } catch (\Throwable $e) {
            // CASE A: enumeration query failure — fail closed, never fallback to default/injected
            throw BackupException::of('CLINIC_BACKUP_ENUMERATION_FAILED', 'clinic enumeration failed: ' . $e->getMessage());
        }

        $clinicIds = [];
        foreach ($clinicRows as $r) {
            $clinicIds[] = (int) ($r['id'] ?? $r['clinic_id'] ?? 0);
        }
        $clinicIds = array_filter($clinicIds, static fn (int $id): bool => $id > 0);

        if ($clinicIds === []) {
            // CASE B: genuinely zero Clinics — valid database-only backup, empty clinical set
            // No synthetic owner 0, no injected/default filesBasePath as fake Clinic
            return [];
        }

        foreach ($clinicIds as $cid) {
            $path = '';
            $row  = null;
            try {
                $row = $this->db->fetchRow(
                    'SELECT value_json FROM ' . $this->db->table('cpms_settings') . ' WHERE clinic_id = %d AND `key` = %s',
                    [$cid, 'files.storage_path']
                );
            } catch (\Throwable) {
                if ( $fail_closed_on_settings_lookup_failure ) {
                    throw BackupException::of(
                        'CLINIC_BACKUP_ENUMERATION_FAILED',
                        'clinic storage settings enumeration failed'
                    );
                }
            }

            if ( $row !== null ) {
                $decoded = json_decode( (string) ( $row['value_json'] ?? '' ), true );
                if ( is_string( $decoded ) ) {
                    $path = trim( $decoded );
                } elseif ( $fail_closed_on_settings_lookup_failure ) {
                    throw BackupException::of(
                        'CLINIC_BACKUP_ENUMERATION_FAILED',
                        'clinic storage root setting is invalid'
                    );
                }
            }

            if ($path === '') {
                // No row or an explicitly empty path follows the existing
                // LocalFileStorage model's documented default-root behavior.
                $path = LocalFileStorage::defaultBasePath();
            }

            // Validate — fail closed if inside webroot
            $normalized = $this->validateAndNormalizeStoragePath($path);

            if ( $normalized === '' ) {
                if ( $fail_closed_on_settings_lookup_failure ) {
                    throw BackupException::of(
                        'CLINIC_BACKUP_ENUMERATION_FAILED',
                        'clinic storage root could not be resolved'
                    );
                }
                continue;
            }

            if (!isset($rootsMap[$normalized])) {
                $rootsMap[$normalized] = [];
            }
            $rootsMap[$normalized][] = $cid;
        }

        return $rootsMap;
    }

    /**
     * نگاشت Clinic => Base فعال (برای restore).
     *
     * @return array<int, string> clinicId => normalizedBasePath
     */
    private function getClinicToBaseMap(): array
    {
        $map = [];
        try {
            $clinicRows = $this->db->fetchAll('SELECT id FROM ' . $this->db->table('cpms_clinics'));
        } catch (\Throwable $e) {
            throw BackupException::of('CLINIC_BACKUP_ENUMERATION_FAILED', 'clinic enumeration failed (restore): ' . $e->getMessage());
        }

        foreach ($clinicRows as $r) {
            $cid = (int) ($r['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $path = '';
            try {
                $row = $this->db->fetchRow(
                    'SELECT value_json FROM ' . $this->db->table('cpms_settings') . ' WHERE clinic_id = %d AND `key` = %s',
                    [$cid, 'files.storage_path']
                );
                if ($row !== null) {
                    $decoded = json_decode((string) ($row['value_json'] ?? ''), true);
                    if (is_string($decoded)) {
                        $path = trim($decoded);
                    }
                }
            } catch (\Throwable) {
                $path = '';
            }

            if ($path === '') {
                $path = LocalFileStorage::defaultBasePath();
            }

            try {
                $normalized = $this->validateAndNormalizeStoragePath($path);
            } catch (\Throwable) {
                // در restore اگر یک Clinic مسیر ناامن دارد، آن Clinic را نادیده نگیر — Fail-Closed
                throw BackupException::of('CLINIC_STORAGE_INSIDE_WEBROOT', 'clinic ' . $cid . ' storage inside webroot: ' . $path);
            }

            if ($normalized !== '') {
                $map[$cid] = $normalized;
            }
        }

        return $map;
    }

    /**
     * اعتبارسنجی و نرمال‌سازی مسیر ذخیره‌سازی بالینی — Fail-Closed اگر داخل webroot.
     *
     * @throws BackupException
     */
    private function validateAndNormalizeStoragePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '') {
            return '';
        }
        $normalized = rtrim(str_replace('\\', '/', $trimmed), '/');

        if (PrivateStorageLocation::isInsideWebRoot($normalized)) {
            throw BackupException::of('CLINIC_STORAGE_INSIDE_WEBROOT', 'storage path inside webroot: ' . $normalized);
        }

        try {
            PrivateStorageLocation::assertOutsideWebRoot($normalized, 'ذخیره‌سازی فایل بالینی');
        } catch (StorageConfigurationException $e) {
            throw BackupException::of('CLINIC_STORAGE_INSIDE_WEBROOT', $e->getMessage());
        }

        return $normalized;
    }

    // ================= helpers =================

    private function dbOk(): bool
    {
        try {
            return (int) $this->db->fetchValue('SELECT 1') === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifestIn(ProtectedBackupStore $store, string $backupId): ?array
    {
        $dir = $store->dirOf($backupId);
        $json = @file_get_contents($dir . '/manifest.json');
        if ($json === false) {
            return null;
        }
        $raw = json_decode($json, true);

        return is_array($raw) ? $raw : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listMetasIn(ProtectedBackupStore $store): array
    {
        $out = [];
        foreach ($store->listIds() as $id) {
            $meta = $this->backupMetaIn($store, $id);
            if ($meta !== null) {
                $out[] = $meta;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $out;
    }

    /**
     * کپی بازگشتی از **تمام** ریشه‌های فعال (multi-clinic) به پوشه‌ی بکاپ.
     * - ریشه‌های تکراری (همان مسیر فیزیکی) فقط یک‌بار جمع می‌شوند
     * - مسیر نسبی شامل clinic_id است → هویت tenant حفظ می‌شود
     * - اگر یک rel از دو ریشهٔ فیزیکی متفاوت با محتوای متفاوت بیاید → Fail-Closed
     * - اگر یک ریشه داخل webroot باشد → Fail-Closed (validateAndNormalize)
     *
     * @return array{list: list<array{path: string, size: int, sha256: string}>, count: int, bytes: int}
     */
    private function mirrorActiveStorages(string $dstDir): array
    {
        $rootsMap = $this->enumerateActiveClinicalStorageRoots();
        $uniqueBases = array_keys($rootsMap);

        if ($uniqueBases === []) {
            // CASE B: zero Clinics — valid database-only backup, empty clinical set
            // No synthetic owner 0, no fallback to injected base as fake Clinic
            return ['list' => [], 'count' => 0, 'bytes' => 0];
        }

        $seen = []; // rel => [sha256, size, base]
        $list = [];
        $count = 0;
        $bytes = 0;

        foreach ($uniqueBases as $srcBase) {
            if (!is_dir($srcBase)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($srcBase, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                $rel = ltrim(substr($f->getPathname(), strlen($srcBase)), '/');
                if (!$this->relSafePath($rel)) {
                    $this->op->warning('BACKUP_SKIPPED_PATH', ['path' => $rel, 'base' => $srcBase]);
                    continue;
                }

                // Only valid clinical files: first segment must be numeric Clinic ID
                // Files directly in base (e.g. sentinel-closure.txt) are test infra / invalid
                // and must NOT be included as clinical files — skip with warning
                $seg = explode('/', $rel, 2)[0] ?? '';
                if (!is_numeric($seg) || (int) $seg <= 0) {
                    $this->op->warning('BACKUP_SKIPPED_NON_CLINIC_FILE', ['path' => $rel, 'base' => $srcBase]);
                    continue;
                }

                // Collision detection: same rel from different physical roots with different content
                if (isset($seen[$rel])) {
                    $existing = $seen[$rel];
                    $currentSize = (int) $f->getSize();
                    $currentSha = hash_file('sha256', $f->getPathname()) ?: '';
                    if ($existing['sha256'] === $currentSha && $existing['size'] === $currentSize) {
                        // همان فایل تکراری (ریشهٔ مشترک یا محتوای یکسان) — نادیده بگیر
                        continue;
                    }
                    // محتوای متفاوت برای یک rel یکسان از دو ریشهٔ متفاوت → Fail-Closed
                    throw BackupException::of(
                        'CLINIC_BACKUP_CONFLICT',
                        'conflicting file from different storage roots: ' . $rel . ' base1=' . $existing['base'] . ' base2=' . $srcBase
                    );
                }

                $dst = $dstDir . '/' . $rel;
                if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0750, true) && !is_dir(dirname($dst))) {
                    throw BackupException::of('CLINIC_BACKUP_IO', 'storage mkdir failed');
                }
                if (!copy($f->getPathname(), $dst)) {
                    throw BackupException::of('CLINIC_BACKUP_IO', 'storage copy failed: ' . $rel);
                }
                $size = (int) filesize($dst);
                $sha = hash_file('sha256', $dst) ?: '';
                $list[] = ['path' => $rel, 'size' => $size, 'sha256' => $sha];
                $seen[$rel] = ['sha256' => $sha, 'size' => $size, 'base' => $srcBase];
                $count++;
                $bytes += $size;
            }
        }

        return ['list' => $list, 'count' => $count, 'bytes' => $bytes];
    }

    /**
     * کپی بازگشتی storage تک‌ریشه (برای fallback و تست‌های قدیمی).
     *
     * @return array{list: list<array{path: string, size: int, sha256: string}>, count: int, bytes: int}
     */
    private function mirrorStorage(string $srcBase, string $dstDir): array
    {
        $list = [];
        $count = 0;
        $bytes = 0;
        if (!is_dir($srcBase)) {
            return ['list' => [], 'count' => 0, 'bytes' => 0];
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcBase, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if (!$f->isFile()) {
                continue;
            }
            $rel = ltrim(substr($f->getPathname(), strlen($srcBase)), '/');
            if (!$this->relSafePath($rel)) {
                $this->op->warning('BACKUP_SKIPPED_PATH', ['path' => $rel]);
                continue;
            }
            // Same rule as multi-clinic: only clinic-owned files with durable encoding
            $seg = explode('/', $rel, 2)[0] ?? '';
            if (!is_numeric($seg) || (int) $seg <= 0) {
                $this->op->warning('BACKUP_SKIPPED_NON_CLINIC_FILE', ['path' => $rel]);
                continue;
            }
            $dst = $dstDir . '/' . $rel;
            if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0750, true) && !is_dir(dirname($dst))) {
                throw BackupException::of('CLINIC_BACKUP_IO', 'storage mkdir failed');
            }
            if (!copy($f->getPathname(), $dst)) {
                throw BackupException::of('CLINIC_BACKUP_IO', 'storage copy failed: ' . $rel);
            }
            $size = (int) filesize($dst);
            $sha = hash_file('sha256', $dst) ?: '';
            $list[] = ['path' => $rel, 'size' => $size, 'sha256' => $sha];
            $count++;
            $bytes += $size;
        }

        return ['list' => $list, 'count' => $count, 'bytes' => $bytes];
    }

    /**
     * بازگردانی فایل‌ها به ریشهٔ فعالِ هر Clinic بر اساس clinic_id در مسیر نسبی.
     * - هویت tenant حفظ می‌شود (clinic_id در rel)
     * - هیچ Clinic فایل Clinic دیگر را overwrite نمی‌کند (زیرپوشهٔ متفاوت)
     * - فایل بدون clinic_id یا با clinic_id نامعتبر/ناشناخته → FAIL CLOSED
     *   (هرگز firstActiveBase / Clinic 1 / row-order fallback)
     * - مقصد ناامن → Fail-Closed
     *
     * @param list<array{path: string, size: int, sha256: string}> $files
     */
    private function restoreFiles(string $srcDir, array $files): void
    {
        $clinicMap = $this->getClinicToBaseMap();

        foreach ($files as $f) {
            $rel = (string) $f['path'];
            if (!$this->relSafePath($rel)) {
                throw BackupException::of('CLINIC_BACKUP_INVALID_PATH', 'unsafe storage path in manifest: ' . $rel);
            }
            $src = $srcDir . '/' . $rel;
            if (!is_file($src)) {
                throw BackupException::of('CLINIC_BACKUP_IO', 'restore source missing: ' . $rel);
            }

            $parts = explode('/', $rel, 2);
            $clinicId = isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : 0;

            // Rule: first segment must be valid Clinic ID durably encoded
            // No fallback to firstActiveBase / Clinic 1 / row-order / current Clinic / payload
            if ($clinicId <= 0) {
                throw BackupException::of('CLINIC_BACKUP_AMBIGUOUS_OWNER', 'ambiguous owner, first segment not valid Clinic ID: ' . $rel);
            }
            if (!isset($clinicMap[$clinicId])) {
                // Clinic ID not found in durable cpms_clinics — ambiguous legacy, fail closed
                throw BackupException::of('CLINIC_BACKUP_AMBIGUOUS_OWNER', 'unknown Clinic ID in artifact: ' . $rel . ' clinic=' . $clinicId);
            }

            $destBase = $clinicMap[$clinicId];

            // Validate destBase (fail closed if inside webroot)
            $destBase = $this->validateAndNormalizeStoragePath($destBase);

            $dst = $destBase . '/' . $rel;
            if (!is_dir(dirname($dst)) && !mkdir(dirname($dst), 0750, true) && !is_dir(dirname($dst))) {
                throw BackupException::of('CLINIC_BACKUP_IO', 'restore mkdir failed');
            }
            if (!copy($src, $dst)) {
                throw BackupException::of('CLINIC_BACKUP_IO', 'restore copy failed: ' . $rel);
            }
        }
    }

    private function relSafePath(string $rel): bool
    {
        return $rel !== ''
            && !str_starts_with($rel, '.')
            && !str_contains($rel, '..')
            && strpos($rel, '/') !== 0
            && !str_contains($rel, '\\')
            && strpos($rel, "\0") === false;
    }

    private function hashFile(string $path): string
    {
        return hash_file('sha256', $path) ?: '';
    }
}
