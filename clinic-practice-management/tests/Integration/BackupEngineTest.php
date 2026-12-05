<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use WP_UnitTestCase;

/**
 * F10 — موتور بکاپ روی مسیر واقعی (MySQL + دیسک) — spec §22–§25.
 *
 * در CI اجرا می‌شود (MySQL واقعی). پوشش:
 *  - createBackup: dump تمام cpms_* + storage mirror + مانیفست + guards
 *  - verifyBackup: تمامیت (و تشخیص دستکاری)
 *  - listBackups / prune (Retention)
 *  - restorePreflight: restore_safe (بدون تغییر چیزی)
 *  - safety backup قبل از restore
 *
 * NOTE: restoreApply (DROP/ایمپورت) عمداً اینجا اجرا نمی‌شود — DDL داخل
 * تراکنش تست، ایزوله‌سازی WP را می‌شکند؛ اعمال مخرب = عملیات CLI/Admin با
 * تأیید + Safety Backup (مستند در docs/backup). Preflight + verify در CI
 * اثبات می‌شود؛ اعمال نهایی = فرایند DR (BLOCKED_BY_ENVIRONMENT در این sandbox).
 */
final class BackupEngineTest extends WP_UnitTestCase
{
    use \ClinicCore\Tests\Support\SignedExpirationFixture;

    private string $tmpBase;
    private string $filesBase;
    private BackupService $backups;

    private int $orgId = 0;
    private int $clinicId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->tmpBase = sys_get_temp_dir() . '/cpms-backup-test-' . bin2hex(random_bytes(5));
        $this->filesBase = $this->tmpBase . '/clinic-files';
        @mkdir($this->tmpBase, 0750, true);
        @mkdir($this->filesBase, 0750, true);

        // Create a valid Clinic with storage_path = filesBase (no synthetic owner 0)
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $orgSlug = 'backup-engine-org-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)',
            'Backup Engine Org',
            $orgSlug,
            'active',
            $now,
            $now
        ));
        $this->orgId = (int) $wpdb->insert_id;
        $clinicSlug = 'backup-engine-clinic-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            $this->orgId,
            'Backup Engine Clinic',
            $clinicSlug,
            'Asia/Tehran',
            $now,
            $now
        ));
        $this->clinicId = (int) $wpdb->insert_id;

        $factory = App::settingsFactory();
        $factory->forClinic($this->clinicId)->set('files.storage_path', $this->filesBase);
        \ClinicCore\Settings\Settings::flushCache();

        $fileDir = $this->filesBase . '/' . $this->clinicId . '/a3';
        @mkdir($fileDir, 0750, true);
        file_put_contents($fileDir . '/' . str_repeat('b', 32) . '.pdf', 'test-file-content-123');

        $this->backups = new BackupService(
            App::db(),
            ProtectedBackupStore::active($this->tmpBase . '/backups'),
            new BackupSqlDumper(App::db()),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->filesBase
        );
    }

    protected function tearDown(): void
    {
        remove_all_filters('cpms_license_public_key');
        global $wpdb;
        if ($this->clinicId > 0 || $this->orgId > 0) {
            $db = App::db();
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
            if ($this->clinicId > 0) {
                $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', $this->clinicId));
                $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', $this->clinicId));
            }
            if ($this->orgId > 0) {
                $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_organizations') . ' WHERE id = %d', $this->orgId));
            }
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        }
        $this->rm($this->tmpBase);
        if (function_exists('delete_option')) {
            delete_option(InstallationSettings::OPTION_BACKUP_ENABLED);
            delete_option(InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS);
            delete_option(InstallationSettings::OPTION_BACKUP_KEEP_COUNT);
            delete_option(InstallationSettings::OPTION_BACKUP_STORAGE_PATH);
            delete_option(InstallationSettings::OPTION_BACKUP_LAST_RUN_AT);
        }
        \ClinicCore\Settings\Settings::flushCache();
        parent::tearDown();
    }

    public function testExpiredLicensePreservesBackupVerificationAndRestorePreflight(): void
    {
        $this->installSignedExpiration(time() - 220 * 86400);
        $this->testCreateBackupProducesVerifiableArtifact();
        $meta = $this->backups->createBackup('expired-continuity');
        $this->assertTrue($this->backups->verifyBackup($meta['backup_id'])['ok']);
        $preflight = $this->backups->restorePreflight($meta['backup_id']);
        $this->assertTrue($preflight['restore_safe']);
        $this->assertTrue($preflight['integrity_ok']);
    }

    public function testCreateBackupProducesVerifiableArtifact(): void
    {
        $meta = $this->backups->createBackup('integration-test');
        $this->assertNotEmpty($meta['backup_id']);
        $this->assertSame('ok_quick', $meta['integrity']);

        $dir = $this->tmpBase . '/backups/' . $meta['backup_id'];
        $this->assertFileExists($dir . '/manifest.json');
        $this->assertFileExists($dir . '/db.sql');
        $this->assertFileExists($dir . '/manifest.json.sha256');
        $this->assertGreaterThan(0, $meta['tables']);
        $this->assertSame(1, $meta['storage_files']);

        // dump شامل جدول‌های cpms است ولی نه wp_options
        $sql = (string) file_get_contents($dir . '/db.sql');
        $this->assertStringContainsString('cpms_patients', $sql);

        // فایل ذخیره‌سازی هم‌هش با مانیفست — path must include valid clinicId, no owner 0
        $expectedRel = $this->clinicId . '/a3/' . str_repeat('b', 32) . '.pdf';
        $this->assertFileExists($dir . '/storage/' . $expectedRel);
        $this->assertSame('ok', $this->backups->verifyBackup($meta['backup_id'])['ok'] ? 'ok' : 'fail');

        // .htaccess گارد
        $this->assertFileExists($this->tmpBase . '/backups/.htaccess');
    }

    public function testTamperDetection(): void
    {
        $meta = $this->backups->createBackup('tamper');
        $dir = $this->tmpBase . '/backups/' . $meta['backup_id'];

        // دستکاری کپیِ فایلِ ذخیره‌سازی داخل آرتیفکت بکاپ (نه منبع اصلی)
        $rel = $this->clinicId . '/a3/' . str_repeat('b', 32) . '.pdf';
        file_put_contents($dir . '/storage/' . $rel, 'TAMPERED');
        $verify = $this->backups->verifyBackup($meta['backup_id']);
        $this->assertFalse($verify['ok']);
        $this->assertNotEmpty($verify['errors']);

        // دستکاری مانیفست
        file_put_contents($dir . '/manifest.json', '{"tampered":true}');
        $this->assertSame('corrupt', $this->backups->backupMeta($meta['backup_id'])['integrity']);
    }

    public function testPruneKeepsNewestByCreatedAt(): void
    {
        $older = $this->backups->createBackup('older', time() - 3600);
        $newer = $this->backups->createBackup('newer', time());
        $this->assertCount(2, $this->backups->listBackups());

        $removed = $this->backups->prune(1);
        $this->assertSame([$older['backup_id']], $removed);
        $ids = array_column($this->backups->listBackups(), 'backup_id');
        $this->assertSame([$newer['backup_id']], $ids);
    }

    public function testRestorePreflightReportsSafeWithoutChanges(): void
    {
        $meta = $this->backups->createBackup('preflight');
        $pre = $this->backups->restorePreflight($meta['backup_id']);
        $this->assertTrue($pre['restore_safe']);
        $this->assertTrue($pre['integrity_ok']);
        $this->assertTrue($pre['db_reachable']);
        $this->assertGreaterThan(0, $pre['tables']);

        // safety backup برای restore
        $safety = $this->backups->createBackup('pre-restore-safety-' . $meta['backup_id']);
        $this->assertTrue($this->backups->verifyBackup($safety['backup_id'])['ok']);
    }

    public function testRestoreRequiresExplicitConfirmation(): void
    {
        $meta = $this->backups->createBackup('confirm');
        try {
            $this->backups->restoreApply($meta['backup_id'], false);
            $this->fail('restore بدون تأیید باید رد شود');
        } catch (\ClinicCore\Infrastructure\Backup\BackupException $e) {
            $this->assertSame('CLINIC_BACKUP_CONFIRM_REQUIRED', $e->getErrorCode());
        }
    }

    /**
     * RESTORE-P1 cell (BackupEngineTest 1/3): production lines
     * BackupService::createBackupTo() db section + BackupService::schema_head()
     * + restorePreflight schema_ok. backup then preflight on the same DB passes
     * the schema step, and the recorded head equals the live ledger head.
     * Without schema_head() in the db section this cell fails (no key recorded).
     */
    public function testBackupThenPreflightSameDbPassesSchemaStep(): void
    {
        $meta = $this->backups->createBackup('schema-step');
        $backupId = (string) $meta['backup_id'];
        $raw = $this->readManifestRaw($backupId);
        $recorded = $raw['db']['migration_version'] ?? null;
        $live = App::db()->fetchValue('SELECT MAX(version) FROM ' . App::db()->table('schema_migrations'));
        $this->assertSame(
            $live,
            $recorded,
            sprintf('manifest records the live ledger head; live=%s recorded=%s', var_export($live, true), var_export($recorded, true))
        );
        $pre = $this->backups->restorePreflight($backupId);
        $this->assertTrue($pre['restore_safe'], 'restore_safe actual: ' . var_export($pre['restore_safe'], true));
        $this->assertTrue(
            $pre['schema_ok'],
            sprintf('schema step passes on same DB; schema_ok=%s integrity_ok=%s', var_export($pre['schema_ok'], true), var_export($pre['integrity_ok'], true))
        );
    }

    /**
     * RESTORE-P1 cell (BackupEngineTest 2/3): production line
     * BackupService::require_restore_schema() unavailable-version refusal.
     * A manifest without db.migration_version (pre-snapshot format) is refused at
     * the schema step while integrity stays green.
     * Without the refusal line this cell fails (schema_ok stays true).
     */
    public function testOldManifestWithoutMigrationVersionIsRefusedAtSchemaStep(): void
    {
        $meta = $this->backups->createBackup('old-manifest');
        $backupId = (string) $meta['backup_id'];
        $pre0 = $this->backups->restorePreflight($backupId);
        $this->assertTrue(
            $pre0['schema_ok'],
            'positive control: fresh manifest passes schema step; schema_ok=' . var_export($pre0['schema_ok'], true)
        );

        $raw = $this->readManifestRaw($backupId);
        unset($raw['db']['migration_version']);
        unset($raw['wp_users']);
        $this->writeManifestRaw($backupId, $raw);

        $pre = $this->backups->restorePreflight($backupId);
        $this->assertTrue($pre['integrity_ok'], 'integrity stays green after re-sign; integrity_ok=' . var_export($pre['integrity_ok'], true));
        $this->assertFalse(
            $pre['schema_ok'],
            sprintf('manifest without key refused at schema step; schema_ok=%s restore_safe=%s', var_export($pre['schema_ok'], true), var_export($pre['restore_safe'], true))
        );
    }

    /**
     * RESTORE-P1 cell (BackupEngineTest 3/3): production line
     * BackupService::require_restore_schema() head comparison (BackupService.php
     * MAX(version) mismatch branch). A well-formed head differing from the live
     * ledger head is refused while integrity stays green.
     * Without the comparison line this cell fails (schema_ok stays true).
     */
    public function testHeadMismatchManifestIsRefusedAtSchemaStep(): void
    {
        $meta = $this->backups->createBackup('head-mismatch');
        $backupId = (string) $meta['backup_id'];
        $pre0 = $this->backups->restorePreflight($backupId);
        $this->assertTrue(
            $pre0['schema_ok'],
            'positive control: fresh manifest passes schema step; schema_ok=' . var_export($pre0['schema_ok'], true)
        );

        $raw = $this->readManifestRaw($backupId);
        $raw['db']['migration_version'] = '2099_12_31_9999';
        $this->writeManifestRaw($backupId, $raw);

        $live = App::db()->fetchValue('SELECT MAX(version) FROM ' . App::db()->table('schema_migrations'));
        $pre = $this->backups->restorePreflight($backupId);
        $this->assertTrue($pre['integrity_ok'], 'integrity stays green after re-sign; integrity_ok=' . var_export($pre['integrity_ok'], true));
        $this->assertFalse(
            $pre['schema_ok'],
            sprintf('mismatched head refused; recorded=2099_12_31_9999 live=%s schema_ok=%s restore_safe=%s', var_export($live, true), var_export($pre['schema_ok'], true), var_export($pre['restore_safe'], true))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifestRaw(string $backupId): array
    {
        $dir = $this->tmpBase . '/backups/' . $backupId;
        $raw = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
        $this->assertIsArray($raw, 'manifest.json decodes for backup ' . $backupId);

        return $raw;
    }

    private function writeManifestRaw(string $backupId, array $raw): void
    {
        $dir = $this->tmpBase . '/backups/' . $backupId;
        $json = (string) json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        file_put_contents($dir . '/manifest.json', $json);
        file_put_contents($dir . '/manifest.json.sha256', hash('sha256', $json));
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
