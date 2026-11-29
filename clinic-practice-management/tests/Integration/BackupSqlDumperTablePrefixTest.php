<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use WP_UnitTestCase;

/**
 * Verifies BackupSqlDumper's database-table name filter against LIKE metacharacters.
 */
final class BackupSqlDumperTablePrefixTest extends WP_UnitTestCase
{
    public function testDumpIncludesRealCpmsTablesAndExcludesLookalikeNames(): void
    {
        global $wpdb;
        App::migrations()->migrate();

        $lookalike = $wpdb->prefix . 'cpmsX_release_guard_' . bin2hex(random_bytes(5));
        $dumpFile = sys_get_temp_dir() . '/cpms-table-filter-' . bin2hex(random_bytes(6)) . '.sql';
        try {
            self::assertNotFalse($wpdb->query(
                'CREATE TABLE `' . $lookalike . '` (`id` bigint unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`)) ENGINE=InnoDB'
            ));

            $stats = (new BackupSqlDumper(App::db()))->dumpToFile($dumpFile);
            $dumpedTables = array_column($stats, 'name');

            self::assertContains($wpdb->prefix . 'cpms_organizations', $dumpedTables);
            self::assertContains($wpdb->prefix . 'cpms_clinics', $dumpedTables);
            self::assertNotContains($lookalike, $dumpedTables);
            self::assertFileExists($dumpFile);
            $dump = file_get_contents($dumpFile);
            self::assertIsString($dump);
            self::assertStringContainsString('-- ---- table: ' . $wpdb->prefix . 'cpms_organizations ----', $dump);
            self::assertStringNotContainsString($lookalike, $dump);
        } finally {
            $wpdb->query('DROP TABLE IF EXISTS `' . $lookalike . '`');
            if (is_file($dumpFile)) {
                unlink($dumpFile);
            }
        }
    }
}
