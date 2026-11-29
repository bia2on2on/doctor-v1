<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * BACKUP-TABLE-FILTER — dump فقط جدول‌های دقیقاً `<prefix>cpms_*`.
 *
 * الگوی سبزِ نزدیک: `tests/Integration/CpmsDbTableCountTest.php:17-56` — یک جدول
 * دقیق و یک look-alike واقعی می‌سازد و هر دو را در `finally` حذف می‌کند. DDL در
 * MySQL/TiDB commit ضمنی دارد، پس cleanup در `finally` است، نه در rollback.
 *
 * look-alike اینجا: `prefix + 'cpmsX' + <unique>` — با pattern خامِ قبلی
 * (`<prefix>cpms_%`) مطابقت می‌کرد چون `_` در LIKE یک wildcard تک‌نویسه است، ولی
 * با stemِ escape‌شده (`<prefix>cpms\_%`) و فیلتر `str_starts_with` مطابقت نمی‌کند.
 */
final class BackupSqlDumperTableFilterTest extends WP_UnitTestCase
{
    private string $lookalike = '';
    private string $probe = '';
    private string $dump_file = '';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $unique = bin2hex(random_bytes(6));
        // `<prefix>cpms` + نویسهٔ غیرِ `_` + پسوند: 9 نویسهٔ اول را با stem
        // مشترک دارد ولی هیچ‌گاه با `<prefix>cpms_` شروع نمی‌شود.
        $this->lookalike = App::db()->dbPrefix() . 'cpmsX' . $unique;
        $this->probe     = App::db()->dbPrefix() . 'cpms_probe_' . $unique;
        $this->dump_file = sys_get_temp_dir() . '/cpms-table-filter-' . $unique . '.sql';
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS `' . $this->lookalike . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . $this->probe . '`');
        if ($this->dump_file !== '' && is_file($this->dump_file)) {
            unlink($this->dump_file);
        }
        parent::tearDown();
    }

    public function testDumpKeepsExactCpmsTablesAndRejectsTheLikeLookalike(): void
    {
        global $wpdb;

        try {
            // هر دو جدول واقعی‌اند (نه TEMPORARY): `SHOW TABLES LIKE` جدول موقت را
            // نمی‌بیند، پس fixture باید واقعی باشد.
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $this->lookalike . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'look-alike table creation: ' . (string) $wpdb->last_error
            );
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $this->probe . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB'),
                'probe table creation: ' . (string) $wpdb->last_error
            );

            // پیش‌شرط: pattern خامِ قبلی هر دو را می‌گرفت — یعنی این fixture واقعاً
            // تبعیض‌پذیر است و تست نمی‌تواند بی‌دلیل سبز شود.
            $raw = $wpdb->get_results(
                $wpdb->prepare('SHOW TABLES LIKE %s', [$wpdb->prefix . 'cpms_%']),
                ARRAY_N
            );
            $raw_names = array_map(static fn ($r): string => (string) $r[0], (array) $raw);
            self::assertContains($this->lookalike, $raw_names, 'the raw LIKE pattern must have matched the look-alike');
            self::assertContains($this->probe, $raw_names, 'the raw LIKE pattern must have matched the probe');

            $dump_file = $this->dump_file;
            (new BackupSqlDumper(App::db()))->dumpToFile($dump_file);
            self::assertFileExists($dump_file);

            $dump = (string) file_get_contents($dump_file);

            // look-alike باید غایب باشد — هم در اعلان table، هم به‌عنوان نامِ جدول.
            self::assertStringNotContainsString(
                $this->lookalike,
                $dump,
                'a table matching only the unescaped LIKE pattern must not enter the dump'
            );
            // probe با stem درست باید حاضر باشد (اثبات اینکه فیلتر همه‌چیز را نمی‌اندازد).
            self::assertStringContainsString(
                '-- ---- table: ' . $this->probe . ' ----',
                $dump,
                'a table whose name starts with the exact cpms_ stem must be dumped'
            );
            // و جدول واقعیِ CPMS هم باید باشد — نگهبانِ «dump خالی نشده».
            self::assertStringContainsString(
                '-- ---- table: ' . $wpdb->prefix . 'cpms_patients ----',
                $dump,
                'the real CPMS table must still be dumped'
            );
        } finally {
            $wpdb->query('DROP TABLE IF EXISTS `' . $this->lookalike . '`');
            $wpdb->query('DROP TABLE IF EXISTS `' . $this->probe . '`');
        }

        $remaining = $wpdb->get_results(
            $wpdb->prepare('SHOW TABLES LIKE %s', [$wpdb->prefix . 'cpms%']),
            ARRAY_N
        );
        $remaining_names = array_map(static fn ($r): string => (string) $r[0], (array) $remaining);
        self::assertNotContains($this->lookalike, $remaining_names, 'the look-alike must be dropped even on failure');
        self::assertNotContains($this->probe, $remaining_names, 'the probe must be dropped even on failure');
    }
}
