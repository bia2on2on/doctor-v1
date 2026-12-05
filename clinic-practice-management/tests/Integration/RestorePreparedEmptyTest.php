<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use WP_UnitTestCase;

/**
 * RESTORE-P1 (step 1 of 4): the prepared-empty allowlist of
 * BackupService::require_empty_restore_target() — a fresh install-time baseline
 * passes, rows outside the baseline are refused with RESTORE_TARGET_NOT_EMPTY,
 * and preflight reports the same verdicts that restoreApply enforces.
 *
 * Restore stays closed in this slice: RESTORE_FILE_LOCK_UNSUPPORTED and
 * RESTORE_LEGACY_LINK_GATE_REQUIRED are untouched and still refuse.
 * DDL is not used here (DML only; the WP test transaction rolls back).
 */
final class RestorePreparedEmptyTest extends WP_UnitTestCase
{
    private string $tmpBase;
    private string $filesBase;
    private BackupService $service;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->tmpBase = sys_get_temp_dir() . '/cpms-prepared-empty-' . bin2hex(random_bytes(5));
        $this->filesBase = $this->tmpBase . '/clinic-files';
        @mkdir($this->tmpBase, 0750, true);
        @mkdir($this->filesBase, 0750, true);

        $this->service = new BackupService(
            App::db(),
            ProtectedBackupStore::active($this->tmpBase . '/backups'),
            new BackupSqlDumper(App::db()),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->filesBase
        );

        $this->prepareFreshTarget();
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
        }
        $this->rm($this->tmpBase);
        parent::tearDown();
    }

    /**
     * Cell 1/7 — production line: BackupService::require_empty_restore_target()
     * + has_disallowed_row() allowlist. Fresh install-time seeds pass.
     * Counterfactual: without the allowlist clauses (pre-slice zero-row rule),
     * the seed rows refuse and this cell fails.
     */
    public function test_fresh_install_time_seeds_pass_empty_target_check(): void
    {
        $this->assertInstallSeedsPresent('fresh baseline');
        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'fresh install-time seeds must pass the empty-target check, actual=' . var_export($code, true));
    }

    /**
     * Cell 2/7 — production line: has_disallowed_row() cpms_clinics clause
     * (id = 1 AND slug = 'default'). An extra row in the allowlisted clinics
     * table is refused.
     * Counterfactual: without the cpms_clinics clause, the extra row passes
     * and this cell fails.
     */
    public function test_extra_row_in_allowlisted_clinics_table_refuses(): void
    {
        $this->assertInstallSeedsPresent('baseline before extra clinic');
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline passes before the extra row, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [1, 'Extra Clinic', 'extra-clinic', 'Asia/Tehran', $now, $now]
        ));
        $extraId = (int) $wpdb->insert_id;
        $extra = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d AND slug = %s', [$extraId, 'extra-clinic']);
        $this->assertSame(1, $extra, 'fixture precondition: extra clinic row exists, actual=' . $extra . ' id=' . $extraId);
        $this->assertGreaterThan(1, $extraId, 'extra row id differs from the seed id, actual=' . $extraId);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'extra allowlisted-table row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 3/7 — production line: has_disallowed_row() cpms_clinics clause
     * (id = 1 AND slug = 'default'). A modified seed row is refused.
     * Counterfactual: without the slug predicate, the modified seed passes
     * and this cell fails.
     */
    public function test_modified_default_clinic_seed_refuses_empty_target(): void
    {
        $seed = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $seed, 'fixture precondition: default clinic seed exists, actual=' . $seed);
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: unmodified seed passes, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_clinics') . ' SET slug = %s WHERE id = 1', ['changed-seed']));
        $modified = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['changed-seed']);
        $this->assertSame(1, $modified, 'fixture precondition: seed row modified, actual=' . $modified);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'modified seed row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 4/7 — production line: has_disallowed_row() cpms_jobs clause
     * (recurring root type + attempts = 0, list from App::RECURRING_JOBS).
     * A jobs row with attempts > 0 is refused.
     * Counterfactual: without the attempts predicate, the retried job passes
     * and this cell fails.
     */
    public function test_jobs_attempts_above_zero_refuses_empty_target(): void
    {
        $this->assertInstallSeedsPresent('baseline before job retry');
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $hasJob = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_jobs') . ' WHERE type = %s', ['holds.expire']);
        if ($hasJob === 0) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . $db->table('cpms_jobs') . ' (type, priority, attempts, run_after, created_at) VALUES (%s, %d, 0, %s, %s)',
                ['holds.expire', 10, $now, $now]
            ));
        }
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: attempts=0 jobs pass, actual=' . var_export($before, true));

        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $db->table('cpms_jobs') . ' SET attempts = 1 WHERE type = %s',
            ['holds.expire']
        ));
        $retried = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_jobs') . ' WHERE type = %s AND attempts = 1', ['holds.expire']);
        $this->assertGreaterThan(0, $retried, 'fixture precondition: retried jobs row exists, actual=' . $retried);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'jobs row with attempts>0 must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 5/7 — production line: has_disallowed_row() default branch
     * (unlisted cpms_ table = zero rows). A row in cpms_settings is refused.
     * Counterfactual: without the default branch, the settings row passes
     * and this cell fails.
     */
    public function test_row_in_unlisted_settings_table_refuses_empty_target(): void
    {
        $baseline = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_settings'));
        $this->assertSame(0, $baseline, 'fixture precondition: unlisted settings table holds zero rows, actual=' . $baseline);
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: zero-row unlisted table passes, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at) VALUES (1, %s, %s, %s)',
            ['restorep1.extra', '"x"', $db->nowUtcSql()]
        ));
        $extra = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_settings') . ' WHERE `key` = %s', ['restorep1.extra']);
        $this->assertSame(1, $extra, 'fixture precondition: settings row exists, actual=' . $extra);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'row in unlisted table must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 6/7 — production line: require_empty_restore_target() ledger skip
     * (schema_migrations compared before has_disallowed_row()). Ledger rows
     * coexist with a passing check.
     * Counterfactual: without the ledger skip, ledger rows refuse and this
     * cell fails.
     */
    public function test_migration_ledger_rows_are_exempt_from_empty_target(): void
    {
        $ledger = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('schema_migrations'));
        $this->assertGreaterThan(0, $ledger, 'fixture precondition: migration ledger holds rows, actual=' . $ledger);
        $this->assertInstallSeedsPresent('baseline beside ledger rows');

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'ledger rows are schema metadata, check must pass, actual=' . var_export($code, true) . ' ledger_rows=' . $ledger);
    }

    /**
     * Cell 7/7 — production lines: restorePreflight target_prepared/schema_ok
     * (same functions as restoreApply) + restoreApply's require_empty_restore_target,
     * require_restore_schema and require_restore_host ordering.
     * Positive: fresh baseline -> preflight true/true and apply reaches the
     * still-closed file-lock refusal. Negative: an extra row -> preflight false
     * and apply refuses with RESTORE_TARGET_NOT_EMPTY (same verdict).
     * Counterfactual: without the shared calls in preflight, the verdicts
     * diverge and this cell fails.
     */
    public function test_preflight_and_apply_share_prepared_target_verdict(): void
    {
        $backupId = $this->createArtifactOnCleanTarget();

        $pre = $this->service->restorePreflight($backupId);
        $this->assertTrue($pre['restore_safe'], 'artifact integrity, actual=' . var_export($pre['restore_safe'], true));
        $this->assertTrue(
            $pre['target_prepared'],
            sprintf('fresh baseline: preflight target_prepared, actual=%s schema_ok=%s', var_export($pre['target_prepared'], true), var_export($pre['schema_ok'], true))
        );
        $this->assertTrue($pre['schema_ok'], 'fresh baseline: preflight schema_ok, actual=' . var_export($pre['schema_ok'], true));

        $freshCode = '';
        try {
            $this->service->restoreApply($backupId, true);
            $this->fail('apply on fresh baseline must reach the file-lock refusal, no further gate fired');
        } catch (BackupException $e) {
            $freshCode = $e->getErrorCode();
        }
        $this->assertSame(
            'RESTORE_FILE_LOCK_UNSUPPORTED',
            $freshCode,
            'fresh baseline passes empty+schema steps and stops at the closed file-lock gate, actual=' . $freshCode
        );

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [1, 'Dirty Clinic', 'dirty-clinic', 'Asia/Tehran', $now, $now]
        ));
        $dirtyId = (int) $wpdb->insert_id;
        $dirty = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d AND slug = %s', [$dirtyId, 'dirty-clinic']);
        $this->assertSame(1, $dirty, 'fixture precondition: extra clinic row exists, actual=' . $dirty . ' id=' . $dirtyId);
        $this->assertGreaterThan(1, $dirtyId, 'dirty row id differs from the seed id, actual=' . $dirtyId);

        $pre2 = $this->service->restorePreflight($backupId);
        $this->assertFalse(
            $pre2['target_prepared'],
            sprintf('dirty target: preflight target_prepared must be false, actual=%s restore_safe=%s', var_export($pre2['target_prepared'], true), var_export($pre2['restore_safe'], true))
        );

        $dirtyCode = '';
        try {
            $this->service->restoreApply($backupId, true);
            $this->fail('apply on dirty target must refuse at the empty-target check');
        } catch (BackupException $e) {
            $dirtyCode = $e->getErrorCode();
        }
        $this->assertSame(
            'RESTORE_TARGET_NOT_EMPTY',
            $dirtyCode,
            sprintf('dirty target: apply refuses with the same verdict preflight reported, actual=%s preflight_target_prepared=%s', $dirtyCode, var_export($pre2['target_prepared'], true))
        );
    }

    /** Fixture-existence proof for each allowlisted seed row plus a zero-row read of one unlisted table. */
    private function assertInstallSeedsPresent(string $where): void
    {
        $db = App::db();
        $clinics = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $clinics, $where . ': default clinic seed, actual=' . $clinics);
        $orgs = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_organizations') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $orgs, $where . ': default organization seed, actual=' . $orgs);
        $locations = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_locations') . ' WHERE slug = %s', ['main']);
        $this->assertSame(1, $locations, $where . ': main location seed, actual=' . $locations);
        $license = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_license_install') . ' WHERE id = 1');
        $this->assertSame(1, $license, $where . ': license install seed, actual=' . $license);
        $audit = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_audit_seq') . ' WHERE id = 1');
        $this->assertSame(1, $audit, $where . ': audit guard seed, actual=' . $audit);
    }

    /**
     * Fresh-install shape inside this test's transaction: install-time seeds
     * stay (migrations created them), rows a new installer does not have yet
     * (bootstrap license document, audit and op history, settings, dirty
     * jobs) are deleted; the WP test transaction rolls the deletion back at
     * teardown.
     */
    private function prepareFreshTarget(): void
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
                $wpdb->query('DELETE FROM `' . $table . '` WHERE message IS NULL OR message <> \'CPMS_ACTIVATED\'');
                continue;
            }
            if ($table === $db->table('cpms_jobs')) {
                $types = array_keys(App::RECURRING_JOBS);
                $in = implode(', ', array_fill(0, count($types), '%s'));
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $table . '` WHERE attempts <> 0 OR type NOT IN (' . $in . ')',
                    $types
                ));
                continue;
            }
            $wpdb->query('DELETE FROM `' . $table . '`');
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        \ClinicCore\Settings\Settings::flushCache();
    }

    /** Invoke the production empty-target check; null = pass, string = BackupException error code. */
    private function invokeEmptyCheck(): ?string
    {
        $method = new \ReflectionMethod(BackupService::class, 'require_empty_restore_target');
        $method->setAccessible(true);
        try {
            $method->invoke($this->service);

            return null;
        } catch (BackupException $e) {
            return $e->getErrorCode();
        }
    }

    /**
     * Build a real backup artifact on disk, then remove only the rows this
     * helper created (temp org/clinic/settings plus the audit and op-log rows
     * the backup wrote), leaving the install-time baseline untouched so
     * preflight/apply run against a clean prepared target.
     */
    private function createArtifactOnCleanTarget(): string
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $maxAudit = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_audit_logs'));
        $maxOp = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_operational_logs'));
        $orgSlug = 'restorep1-org-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_organizations') . ' (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)',
            ['RestoreP1 Org', $orgSlug, 'active', $now, $now]
        ));
        $orgId = (int) $wpdb->insert_id;
        $clinicSlug = 'restorep1-clinic-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [$orgId, 'RestoreP1 Clinic', $clinicSlug, 'Asia/Tehran', $now, $now]
        ));
        $clinicId = (int) $wpdb->insert_id;
        App::settingsFactory()->forClinic($clinicId)->set('files.storage_path', $this->filesBase);
        \ClinicCore\Settings\Settings::flushCache();
        $fileDir = $this->filesBase . '/' . $clinicId . '/a3';
        @mkdir($fileDir, 0750, true);
        file_put_contents($fileDir . '/' . str_repeat('c', 32) . '.pdf', 'restore-p1-artifact');

        $meta = $this->service->createBackup('restore-p1-cell7');
        $backupId = (string) $meta['backup_id'];
        $this->assertNotEmpty($backupId, 'artifact created for cell 7');

        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE id > %d', [$maxAudit]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_operational_logs') . ' WHERE id > %d', [$maxOp]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$clinicId]));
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
