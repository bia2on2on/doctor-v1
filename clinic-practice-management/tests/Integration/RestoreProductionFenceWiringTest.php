<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;
use WP_UnitTestCase;

/**
 * PRODUCTION-FENCE-WIRING: restoreApply() must run the host check against the
 * same RestoreFileFence instance the worker already locked.
 *
 * This class deliberately builds the service the way App::backupService()
 * builds it in production: no fence injected, no staging directory injected.
 * Other restore tests hand the service a pre-built fence, so a service that
 * allocates a second fence inside require_restore_host() still looks healthy
 * there. Here the fence is the one the service makes for itself.
 *
 * Reached guard: BackupService::require_restore_host() at the top of the
 * fenced worker, before RestoreBarrierLifecycle::begin().
 * Fails without: passing the locked fence into require_restore_host().
 *
 * DDL note: this class issues no DDL of its own; the migration runner in
 * setUp() creates the plugin schema the same way the integration suite does.
 */
final class RestoreProductionFenceWiringTest extends WP_UnitTestCase
{
    private string $tmpBase;
    private string $filesBase;
    private BackupService $service;

    /**
     * State of the shared private staging directory before this test touched it.
     *
     * @var array{staging:string, staging_existed:bool, staging_mode:int|null, lock_existed:bool, lock_mode:int|null}|null
     */
    private ?array $stagingSnapshot = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->tmpBase   = sys_get_temp_dir() . '/cpms-prod-fence-' . bin2hex(random_bytes(5));
        $this->filesBase = $this->tmpBase . '/clinic-files';
        @mkdir($this->tmpBase, 0750, true);
        @mkdir($this->filesBase, 0750, true);

        // Production construction: App::backupService() passes seven arguments
        // and no RestoreFileFence, so the service owns its fence.
        $this->service = new BackupService(
            App::db(),
            ProtectedBackupStore::active($this->tmpBase . '/backups'),
            new BackupSqlDumper(App::db()),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->filesBase
        );

        $this->prepareRestoreHost();
        $this->preparePreparedEmptyTarget();
    }

    protected function tearDown(): void
    {
        \ClinicCore\Settings\Settings::flushCache();
        if (function_exists('delete_option')) {
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_ENABLED);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_KEEP_COUNT);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_STORAGE_PATH);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_LAST_RUN_AT);
            delete_option('cpms_restore_barrier');
        }
        $this->restoreSharedStagingDirectory();
        $this->rm($this->tmpBase);
        parent::tearDown();
    }

    /**
     * Production line: BackupService::restoreApply() -> with_restore_fence()
     * -> the worker's require_restore_host().
     *
     * A prepared-empty target plus a verified artifact must reach the real
     * fenced orchestrator and report the prepared-empty safety-backup verdict
     * instead of refusing on lock evidence.
     *
     * Reached guard: require_restore_host() on the fenced worker path.
     * Fails without: the locked fence being the instance the guard asserts on.
     */
    public function test_prepared_empty_restore_runs_under_the_production_fence(): void
    {
        $backupId = $this->createArtifactOnCleanTarget();

        $pre = $this->service->restorePreflight($backupId);
        $this->assertTrue($pre['restore_safe'], 'artifact must verify, actual=' . var_export($pre['restore_safe'], true) . ' errors=' . var_export($pre['integrity_errors'], true));
        $this->assertTrue($pre['target_prepared'], 'prepared-empty target, actual=' . var_export($pre['target_prepared'], true));
        $this->assertTrue($pre['schema_ok'], 'schema matches the artifact, actual=' . var_export($pre['schema_ok'], true));

        $applied = null;
        $refusal = null;
        try {
            $applied = $this->service->restoreApply($backupId, true);
        } catch (BackupException $error) {
            $refusal = $error->getErrorCode() . ' :: ' . $error->getMessage()
                . ' at ' . $error->getFile() . ':' . $error->getLine();
        } catch (\Throwable $error) {
            $refusal = get_class($error) . ' :: ' . $error->getMessage()
                . ' at ' . $error->getFile() . ':' . $error->getLine();
        }

        $this->assertNull(
            $refusal,
            'restore on a prepared empty target must reach the orchestrator under the production fence, refusal=' . var_export($refusal, true)
        );
        $this->assertSame(
            'skipped_prepared_empty',
            $applied['safety_backup'] ?? null,
            'the fenced orchestrator reports the prepared-empty verdict, actual=' . var_export($applied['safety_backup'] ?? null, true)
        );
        $this->assertGreaterThan(0, (int) ($applied['tables'] ?? 0), 'the artifact carries tables, actual=' . var_export($applied['tables'] ?? null, true));

        // The durable barrier is cleared by the verified completion.
        $marker = get_option('cpms_restore_barrier', null);
        $this->assertSame(null, $marker, 'a completed restore leaves no barrier marker, actual=' . var_export($marker, true));
    }

    /**
     * Fresh-install shape for this test's transaction: install-time seeds and
     * the allowlisted first-load rows stay; rows a new installer does not have
     * yet are removed. Mirrors the pattern RestorePreparedEmptyTest uses; the
     * WP test transaction rolls everything back at teardown.
     */
    private function preparePreparedEmptyTarget(): void
    {
        global $wpdb;
        $db = App::db();
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $db->esc_like( $db->table( '' ) ) . '%' ]
        );
        foreach ($tables as $row) {
            $table = (string) $row['table_name'];
            if ($table === $db->table('schema_migrations')) {
                continue;
            }
            if ($table === $db->table('cpms_clinics')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE NOT (id = 1 AND slug = \'default\')');
                continue;
            }
            if ($table === $db->table('cpms_organizations')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE NOT (id = 1 AND slug = \'default\')');
                continue;
            }
            if ($table === $db->table('cpms_locations')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE slug IS NULL OR slug <> \'main\'');
                continue;
            }
            if ($table === $db->table('cpms_license_install')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE id <> 1');
                continue;
            }
            if ($table === $db->table('cpms_audit_seq')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE id <> 1');
                continue;
            }
            if ($table === $db->table('cpms_operational_logs')) {
                $messages = ['MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED'];
                $in_m = implode(', ', array_fill(0, count($messages), '%s'));
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $table . '` WHERE message IS NULL OR message NOT IN (' . $in_m . ')',
                    $messages
                ));
                continue;
            }
            if ($table === $db->table('cpms_settings')) {
                $wpdb->query($wpdb->prepare('DELETE FROM `' . $table . '` WHERE `key` IS NULL OR `key` <> %s', ['jobs.last_tick_at']));
                continue;
            }
            if ($table === $db->table('cpms_rate_limits')) {
                continue;
            }
            if ($table === $db->table('cpms_jobs')) {
                $types = array_keys(App::RECURRING_JOBS);
                $in = implode(', ', array_fill(0, count($types), '%s'));
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $table . '` WHERE type IS NULL OR type NOT IN (' . $in . ')',
                    $types
                ));
                continue;
            }
            $wpdb->query('DELETE FROM `' . $table . '`');
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        \ClinicCore\Settings\Settings::flushCache();
    }

    /**
     * Give the production fence path a lockable staging directory: the fence
     * refuses a staging path that does not stat as 0700 with a 0600 lock file.
     * Production reaches this state through prepare_restore_staging(); the
     * private root is the only part this test has to point at a temp tree.
     *
     * The directory lives in the shared private root, so what existed and its
     * mode are recorded first; tearDown undoes only what this test created or
     * changed.
     */
    private function prepareRestoreHost(): void
    {
        $staging = PrivateStorageLocation::path('cpms-restore-staging');
        $lock = $staging . '/.cpms-restore-staging.lock';
        $this->stagingSnapshot = [
            'staging' => $staging,
            'staging_existed' => is_dir($staging),
            'staging_mode' => is_dir($staging) ? (fileperms($staging) & 0777) : null,
            'lock_existed' => file_exists($lock),
            'lock_mode' => file_exists($lock) ? (fileperms($lock) & 0777) : null,
        ];
        if (!is_dir($staging)) {
            @mkdir($staging, 0700, true);
        }
        @chmod($staging, 0700);
        if (!file_exists($lock)) {
            $handle = @fopen($lock, 'x+b');
            if (false !== $handle) {
                fclose($handle);
            }
        }
        @chmod($lock, 0600);
    }

    /**
     * Undo only what prepareRestoreHost() created or changed: a directory and a
     * lock file that did not exist are removed, and a mode that was changed is
     * put back. Anything that belonged to the shared root beforehand stays.
     */
    private function restoreSharedStagingDirectory(): void
    {
        $snapshot = $this->stagingSnapshot;
        $this->stagingSnapshot = null;
        if ($snapshot === null) {
            return;
        }
        $lock = $snapshot['staging'] . '/.cpms-restore-staging.lock';
        if (!$snapshot['lock_existed'] && file_exists($lock)) {
            @unlink($lock);
        } elseif ($snapshot['lock_existed'] && $snapshot['lock_mode'] !== null && file_exists($lock)) {
            @chmod($lock, $snapshot['lock_mode']);
        }
        if (!$snapshot['staging_existed'] && is_dir($snapshot['staging'])) {
            @rmdir($snapshot['staging']);
        } elseif ($snapshot['staging_existed'] && $snapshot['staging_mode'] !== null && is_dir($snapshot['staging'])) {
            @chmod($snapshot['staging'], $snapshot['staging_mode']);
        }
    }

    /**
     * Real artifact on disk from a real createBackup() call, then remove only
     * the rows this helper wrote so preflight/apply face a prepared-empty
     * target. Same shape RestorePreparedEmptyTest uses, including the
     * per-test empty file root for the seed clinic.
     */
    private function createArtifactOnCleanTarget(): string
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $maxAudit = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_audit_logs'));
        $maxOp = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_operational_logs'));
        $orgSlug = 'prodfence-org-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_organizations') . ' (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)',
            ['ProdFence Org', $orgSlug, 'active', $now, $now]
        ));
        $orgId = (int) $wpdb->insert_id;
        $clinicSlug = 'prodfence-clinic-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [$orgId, 'ProdFence Clinic', $clinicSlug, 'Asia/Tehran', $now, $now]
        ));
        $clinicId = (int) $wpdb->insert_id;
        App::settingsFactory()->forClinic($clinicId)->set('files.storage_path', $this->filesBase);
        $seedFilesBase = $this->tmpBase . '/clinic-files-seed';
        @mkdir($seedFilesBase, 0750, true);
        App::settingsFactory()->forClinic(1)->set('files.storage_path', $seedFilesBase);
        \ClinicCore\Settings\Settings::flushCache();
        $fileDir = $this->filesBase . '/' . $clinicId . '/a3';
        @mkdir($fileDir, 0750, true);
        file_put_contents($fileDir . '/' . str_repeat('c', 32) . '.pdf', 'prodfence-artifact');

        $meta = $this->service->createBackup('prodfence');
        $backupId = (string) $meta['backup_id'];
        $this->assertNotEmpty($backupId, 'artifact created for the production-fence cell');

        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE id > %d', [$maxAudit]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_operational_logs') . ' WHERE id > %d', [$maxOp]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$clinicId]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d AND `key` = %s', [1, 'files.storage_path']));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinicId]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_organizations') . ' WHERE id = %d', [$orgId]));
        \ClinicCore\Settings\Settings::flushCache();

        return $backupId;
    }

    private function rm(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }
}
