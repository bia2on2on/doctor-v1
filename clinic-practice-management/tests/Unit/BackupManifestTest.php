<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Domain\Backup\BackupManifest;
use ClinicCore\Domain\Backup\BackupVerificationErrorCodes;
use PHPUnit\Framework\TestCase;

/**
 * F10 — مانیفست بکاپ (spec §22–§24): اعتبارسنجی ساختار + تمامیت فایل‌ها.
 */
final class BackupManifestTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function validManifest(): array
    {
        return [
            'schema_version' => 1,
            'engine' => 'cpms-backup',
            'engine_version' => '1.0.0',
            'backup_id' => str_repeat('ab', 16),
            'created_at' => '2026-09-06T10:00:00+00:00',
            'note' => '',
            'db' => [
                'file' => 'db.sql',
                'sha256' => str_repeat('0', 64),
                'migration_version' => '2026_09_05_0001',
                'tables' => [
                    ['name' => 'cpms_patients', 'rows' => 10],
                ],
            ],
            'storage' => [
                'root' => 'storage',
                'files' => [
                    ['path' => '1/a3/' . str_repeat('a', 32) . '.pdf', 'size' => 100, 'sha256' => str_repeat('1', 64)],
                ],
                'count' => 1,
                'bytes' => 100,
            ],
            'wp_users' => [
                'schema_version' => 1,
                'sha256' => str_repeat('b', 64),
                'count' => 0,
                'missing_count' => 0,
                'snapshot' => ['users' => [], 'missing_user_ids' => []],
            ],
            'meta' => ['wp_version' => '6.7', 'php_version' => '8.2', 'cpms_version' => '1.0.0'],
        ];
    }

    public function testValidManifestPasses(): void
    {
        $this->assertTrue(BackupManifest::isValid($this->validManifest()));
        $this->assertSame([], BackupManifest::validate($this->validManifest()));
    }

    public function testRejectsUnsupportedSchema(): void
    {
        $m = $this->validManifest();
        $m['schema_version'] = 2;
        $this->assertFalse(BackupManifest::isValid($m));
    }

    public function testRejectsWrongEngine(): void
    {
        $m = $this->validManifest();
        $m['engine'] = 'other-backup';
        $this->assertFalse(BackupManifest::isValid($m));
    }

    public function testRejectsBadBackupId(): void
    {
        $m = $this->validManifest();
        $m['backup_id'] = '../../etc/passwd';
        $this->assertFalse(BackupManifest::isValid($m));
    }

    public function testRejectsBadDbSha(): void
    {
        $m = $this->validManifest();
        $m['db']['sha256'] = 'xyz';
        $this->assertFalse(BackupManifest::isValid($m));
    }

    public function testRejectsStorageCountMismatch(): void
    {
        $m = $this->validManifest();
        $m['storage']['count'] = 5; // دروغ — لیست فقط ۱ فایل دارد
        $this->assertFalse(BackupManifest::isValid($m));
    }

    public function testVerifyFilesOk(): void
    {
        $m = $this->validManifest();
        $result = BackupManifest::verifyFiles($m, function (string $rel): ?array {
            if ($rel === 'db.sql') {
                return ['size' => 50, 'sha256' => str_repeat('0', 64)];
            }
            if ($rel === 'storage/1/a3/' . str_repeat('a', 32) . '.pdf') {
                return ['size' => 100, 'sha256' => str_repeat('1', 64)];
            }

            return null;
        });
        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['errors']);
    }

    public function testVerifyFilesDetectsMissingFileWithoutReturningAnyPath(): void
    {
        $m = $this->validManifest();
        $result = BackupManifest::verifyFiles($m, static fn (string $rel): ?array => null);
        $this->assertFalse($result['ok']);
        $this->assertSame(
            [
                BackupVerificationErrorCodes::DATABASE_FILE_MISSING,
                BackupVerificationErrorCodes::STORAGE_FILE_MISSING,
            ],
            $result['errors']
        );
        $diagnostics = implode('; ', $result['errors']);
        $this->assertStringNotContainsString('db.sql', $diagnostics);
        $this->assertStringNotContainsString('storage/', $diagnostics);
        $this->assertLessThanOrEqual(6, count($result['errors']), 'Verification diagnostics must stay bounded.');
    }

    public function testVerifyFilesDetectsTamperedHashWithoutReturningAnyPath(): void
    {
        $m = $this->validManifest();
        $result = BackupManifest::verifyFiles($m, function (string $rel): ?array {
            if ($rel === 'db.sql') {
                return ['size' => 50, 'sha256' => str_repeat('f', 64)]; // دستکاری
            }

            return null;
        });
        $this->assertFalse($result['ok']);
        $this->assertSame(
            [
                BackupVerificationErrorCodes::DATABASE_FILE_INTEGRITY_MISMATCH,
                BackupVerificationErrorCodes::STORAGE_FILE_MISSING,
            ],
            $result['errors']
        );
        $diagnostics = implode('; ', $result['errors']);
        $this->assertStringNotContainsString('db.sql', $diagnostics);
        $this->assertStringNotContainsString('storage/', $diagnostics);
    }

    public function testSafeErrorCategoriesAreAllowlistedAndBounded(): void
    {
        $diagnostics = BackupVerificationErrorCodes::safe_error_categories([
            BackupVerificationErrorCodes::DATABASE_FILE_MISSING,
            '/srv/private/backups/backup-123/db.sql',
            BackupVerificationErrorCodes::STORAGE_FILE_MISSING,
            BackupVerificationErrorCodes::DATABASE_FILE_INTEGRITY_MISMATCH,
            BackupVerificationErrorCodes::MANIFEST_TAMPERED,
            BackupVerificationErrorCodes::MANIFEST_INVALID,
            BackupVerificationErrorCodes::MANIFEST_BACKUP_ID_MISMATCH,
            BackupVerificationErrorCodes::VERIFICATION_FAILED,
        ]);

        $this->assertCount(6, $diagnostics);
        $this->assertContains(BackupVerificationErrorCodes::DATABASE_FILE_MISSING, $diagnostics);
        $this->assertNotContains('/srv/private/backups/backup-123/db.sql', $diagnostics);
        $this->assertLessThanOrEqual(6, count($diagnostics));
    }

    /** RESTORE-P1 cell 1: production line BackupManifest::validate() db section — key present (head shape) passes. */
    public function testDbMigrationVersionPresentPassesValidation(): void
    {
        $m = $this->validManifest();
        $this->assertArrayHasKey('migration_version', $m['db'], 'fixture carries db.migration_version, got keys: ' . implode(',', array_keys($m['db'])));
        $this->assertSame('2026_09_05_0001', $m['db']['migration_version']);
        $this->assertSame([], BackupManifest::validate($m), 'errors: ' . implode('; ', BackupManifest::validate($m)));
        $this->assertTrue(BackupManifest::isValid($m));
    }

    /**
     * RESTORE-P1 cell 2: production lines BackupService::createBackupTo() db section +
     * BackupService::schema_head() — validate() accepts an alternate well-formed head
     * (value not pinned to a literal) and the writer source holds no hardcoded
     * migration-version literal while deriving via schema_head().
     */
    public function testDbMigrationVersionValueIsDerivedNotPinnedToALiteral(): void
    {
        $m = $this->validManifest();
        $m['db']['migration_version'] = '2030_12_31_9999';
        $errors = BackupManifest::validate($m);
        $this->assertSame([], $errors, 'alternate head value accepted, errors: ' . implode('; ', $errors));

        $src = (string) file_get_contents(__DIR__ . '/../../src/Application/Backup/BackupService.php');
        $this->assertNotSame('', $src, 'BackupService.php readable from unit test');
        $this->assertSame(
            0,
            preg_match('/\b\d{4}_\d{2}_\d{2}_\d{4}\b/', $src),
            'BackupService.php must hold no hardcoded migration-version literal, matches=' . (string) preg_match_all('/\b\d{4}_\d{2}_\d{2}_\d{4}\b/', $src)
        );
        $this->assertStringContainsString('private function schema_head', $src, 'writer derives the head through schema_head()');
        $this->assertStringContainsString("\$manifest['db']['migration_version'] = \$this->schema_head()", $src, 'manifest db section reads the derived head');
    }

    /** RESTORE-P1 cell 3: production line BackupManifest::validate() db section — manifest without the key is refused. */
    public function testManifestWithoutDbMigrationVersionIsRefused(): void
    {
        $m = $this->validManifest();
        unset($m['db']['migration_version']);
        $this->assertFalse(BackupManifest::isValid($m), 'manifest without db.migration_version must be refused');
        $this->assertContains(
            'invalid db.migration_version',
            BackupManifest::validate($m),
            'errors: ' . implode('; ', BackupManifest::validate($m))
        );
    }
}
