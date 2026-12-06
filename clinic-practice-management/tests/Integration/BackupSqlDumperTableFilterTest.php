<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * BACKUP-TABLE-FILTER — dump فقط جدول‌های دقیقاً `<prefix>cpms_*`.
 *
 * الگوی سبزِ نزدیک: `tests/Integration/CpmsDbTableCountTest.php` — یک جدول دقیق و
 * یک look-alike واقعی می‌سازد، هر دو را در `finally` **داخلِ** `withRealTables`
 * حذف می‌کند، و هیچ DDL‌ای بیرون از آن پنجره ندارد.
 *
 * دلیل: `WP_UnitTestCase_Base::start_transaction()` دو فیلتر روی `query` ثبت می‌کند
 * که هر `CREATE TABLE` را به `CREATE TEMPORARY TABLE` و هر `DROP TABLE` را به
 * `DROP TEMPORARY TABLE` تبدیل می‌کنند، و `SHOW TABLES LIKE` جدول موقت را نمی‌بیند.
 * پس ساخت، preflight، خودِ dump و حذف — همه داخل `withRealTables()` هستند.
 *
 * look-alike: `<prefix>cpms` + یک نویسهٔ غیر از `_` + پسوند. با pattern خامِ قبلی
 * (`<prefix>cpms_%`) مطابقت می‌کرد چون `_` در LIKE یک wildcard تک‌نویسه است؛ با
 * stemِ escape‌شده مطابقت نمی‌کند.
 */
final class BackupSqlDumperTableFilterTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $lookalike = '';
    private string $probe = '';
    private string $dump_file = '';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $unique          = bin2hex(random_bytes(6));
        $this->lookalike = App::db()->dbPrefix() . 'cpmsX' . $unique;
        $this->probe     = App::db()->dbPrefix() . 'cpms_probe_' . $unique;
        $this->dump_file = sys_get_temp_dir() . '/cpms-table-filter-' . $unique . '.sql';
    }

    protected function tearDown(): void
    {
        // بدون DDL: حذفِ هر دو جدول در `finally`ِ داخلِ پنجرهٔ withRealTables است.
        if ($this->dump_file !== '' && is_file($this->dump_file)) {
            unlink($this->dump_file);
        }
        parent::tearDown();
    }

    public function testDumpKeepsExactCpmsTablesAndRejectsTheLikeLookalike(): void
    {
        global $wpdb;

        $lookalike = $this->lookalike;
        $probe     = $this->probe;
        $dump_file = $this->dump_file;
        $stem      = $wpdb->prefix . 'cpms_';

        $this->withRealTables(
            static function () use ( $wpdb, $lookalike, $probe, $dump_file, $stem ): void {
                try {
                    self::assertNotFalse(
                        $wpdb->query( 'CREATE TABLE `' . $lookalike . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB' ),
                        'look-alike table creation: ' . (string) $wpdb->last_error
                    );
                    self::assertNotFalse(
                        $wpdb->query( 'CREATE TABLE `' . $probe . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB' ),
                        'probe table creation: ' . (string) $wpdb->last_error
                    );

                    // پیش‌شرط: pattern خامِ قبلی هر دو را می‌گرفت — پس fixture واقعاً
                    // تبعیض‌پذیر است و تست نمی‌تواند بی‌دلیل سبز شود.
                    $raw = $wpdb->get_results(
                        $wpdb->prepare( 'SHOW TABLES LIKE %s', [ $wpdb->prefix . 'cpms_%' ] ),
                        ARRAY_N
                    );
                    $raw_names = array_map( static fn ( $r ): string => (string) $r[0], (array) $raw );
                    self::assertContains( $lookalike, $raw_names, 'the raw LIKE pattern must match the look-alike' );
                    self::assertContains( $probe, $raw_names, 'the raw LIKE pattern must match the probe' );

                    ( new BackupSqlDumper( App::db() ) )->dumpToFile( $dump_file );
                } finally {
                    $wpdb->query( 'DROP TABLE IF EXISTS `' . $lookalike . '`' );
                    $wpdb->query( 'DROP TABLE IF EXISTS `' . $probe . '`' );

                    // اثباتِ حذف، داخلِ همان پنجره و با همان DDL semantics:
                    // `SHOW TABLES LIKE` جدول موقت را لیست نمی‌کند، پس اگر حذف واقعی
                    // نشده بود، نام اینجا دیده می‌شد.
                    $remaining = $wpdb->get_results(
                        $wpdb->prepare( 'SHOW TABLES LIKE %s', [ $wpdb->prefix . 'cpms%' ] ),
                        ARRAY_N
                    );
                    $remaining_names = array_map( static fn ( $r ): string => (string) $r[0], (array) $remaining );
                    self::assertNotContains( $lookalike, $remaining_names, 'the look-alike must be dropped inside the window' );
                    self::assertNotContains( $probe, $remaining_names, 'the probe must be dropped inside the window' );
                }
            }
        );

        self::assertFileExists( $dump_file );
        $dump = (string) file_get_contents( $dump_file );

        // look-alike در dump نیست — نه به‌عنوان نامِ جدول، نه هیچ جای دیگر.
        self::assertStringNotContainsString(
            $lookalike,
            $dump,
            'a name matching only the unescaped LIKE pattern must not enter the dump'
        );
        // probe با stem دقیق هست (اثبات اینکه فیلتر همه‌چیز را نمی‌اندازد).
        self::assertStringContainsString(
            '-- ---- table: ' . $probe . ' ----',
            $dump,
            'a table whose name begins with the exact stem must be dumped'
        );
        // و یک جدول واقعیِ CPMS هم هست — نگهبانِ «dump خالی نشده».
        self::assertStringContainsString(
            '-- ---- table: ' . $stem . 'patients ----',
            $dump,
            'the real CPMS table must still be dumped'
        );
    }

    /**
     * HG-4: the column list the dumper writes into INSERT must leave out the
     * generated column of migration 0033. Removing the GENERATED skip in
     * BackupSqlDumper::columns() puts `active_hold` back into this list and
     * fails the assertion. The end-to-end dump/load proof lives in
     * HoldDuplicateGuardTest::testFlow8DumpAndLoadCarryHoldRowsWithoutTheGeneratedColumn().
     */
    public function testColumnListLeavesOutTheGeneratedHoldColumn(): void
    {
        $db    = App::db();
        $holds = $db->table('cpms_slot_holds');

        // Fixture existence: the engine must really report a generated column here.
        $row = $db->fetchRow('SHOW COLUMNS FROM %i LIKE %s', [$holds, 'active_hold']);
        self::assertIsArray($row, 'fixture: migration 0033 must have added active_hold to ' . $holds);
        self::assertStringContainsString('GENERATED', strtoupper((string) ($row['Extra'] ?? '')), 'column Extra: ' . (string) ($row['Extra'] ?? ''));

        $columns = new \ReflectionMethod(BackupSqlDumper::class, 'columns');
        $columns->setAccessible(true);
        $listed = (array) $columns->invoke(new BackupSqlDumper($db), $holds);

        self::assertNotContains('active_hold', $listed, 'dumped columns: ' . implode(',', $listed));
        self::assertContains('patient_id', $listed, 'the subject column stays dumpable');
        self::assertContains('status', $listed, 'the status column stays dumpable');
    }
}
