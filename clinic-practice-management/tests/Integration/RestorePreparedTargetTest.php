<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestorePreparedTarget;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_UnitTestCase;

/**
 * RESTORE-STEP2 — allowlist «هدفِ آماده» به‌صورت کلاس مستقل (RestorePreparedTarget).
 *
 * هر قاعدهٔ allowlist یک cell دارد: ردیف مجاز می‌گذرد و هر شکلِ رد‌شونده رد می‌شود.
 * این کلاس همان معنای BackupService::has_disallowed_row() (PR #60) را دارد؛ BackupService
 * در این آزمون صدا زده نمی‌شود و تغییر نمی‌کند. DDL اجرا نمی‌شود (فقط DML؛ تراکنشِ
 * چارچوب آزمون در teardown برمی‌گردد)، پس withRealTables() لازم نیست.
 *
 * Reached guard / Fails without هر cell در docblock همان cell آمده است.
 */
final class RestorePreparedTargetTest extends WP_UnitTestCase {

    private CpmsDb $db;
    private RestorePreparedTarget $target;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        $this->db     = App::db();
        $this->target = new RestorePreparedTarget( $this->db );
        $this->normalize_to_fresh_install();
    }

    /**
     * Cell clinics — ردیف seed (id=1، slug بایتیِ default) می‌گذرد؛ clinic اضافه و
     * slug تغییرکرده و متغیرِ کوچک/بزرگِ آن رد می‌شوند (CAST AS BINARY).
     * Reached guard: has_disallowed_row(clinics) روی seed false و روی هر شکلِ دیگر true.
     * Fails without: بندِ clinics (شاخهٔ پیش‌فرض خودِ seed را هم رد می‌کند).
     */
    public function test_clinics_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_clinics' );

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the id=1 default seed passes' );

        $extra = $this->insert_row( 'cpms_clinics', [
            'organization_id' => 1,
            'name'            => 'PTT Extra Clinic',
            'slug'            => 'ptt-extra-clinic',
            'timezone'        => 'UTC',
            'status'          => 'active',
            'created_at'      => '2026-01-01 00:00:00.000',
            'updated_at'      => '2026-01-01 00:00:00.000',
        ] );
        self::assertNotNull( $this->row_exists( $table, $extra ), 'fixture: the extra clinic row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'an extra clinic row refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_clinics', [ 'id' => $extra ] ), 'fixture cleanup: the extra clinic row is removed' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE id = 1', [ $table, 'changed-seed' ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a modified seed slug refuses' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE id = 1', [ $table, 'Default' ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a case-variant seed slug refuses (CAST AS BINARY)' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE id = 1', [ $table, 'default' ] );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the restored seed passes again' );
    }

    /**
     * Cell organizations — همان قاعده برای organizations.
     * Reached guard: has_disallowed_row(organizations) روی seed false و روی هر شکلِ دیگر true.
     * Fails without: بندِ organizations.
     */
    public function test_organizations_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_organizations' );

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the id=1 default seed passes' );

        $extra = $this->insert_row( 'cpms_organizations', [
            'name'       => 'PTT Extra Org',
            'slug'       => 'ptt-extra-org',
            'status'     => 'active',
            'created_at' => '2026-01-01 00:00:00.000',
            'updated_at' => '2026-01-01 00:00:00.000',
        ] );
        self::assertNotNull( $this->row_exists( $table, $extra ), 'fixture: the extra organization row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'an extra organization row refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_organizations', [ 'id' => $extra ] ), 'fixture cleanup: the extra organization row is removed' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE id = 1', [ $table, 'changed-seed' ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a modified seed slug refuses' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE id = 1', [ $table, 'default' ] );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the restored seed passes again' );
    }

    /**
     * Cell locations — ردیف با slug بایتیِ main می‌گذرد؛ slug دیگر و متغیرِ
     * کوچک/بزرگِ آن رد می‌شوند. شاخهٔ `slug IS NULL` دفاعی است (ستون NOT NULL است).
     * Reached guard: has_disallowed_row(locations) false روی main، true روی بقیه.
     * Fails without: بندِ locations.
     */
    public function test_locations_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_locations' );
        $now   = '2026-01-01 00:00:00.000';

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the main location seed passes' );

        $extra = $this->insert_row( 'cpms_locations', [
            'clinic_id'  => 1,
            'name'       => 'PTT Extra Location',
            'slug'       => 'ptt-extra-location',
            'timezone'   => 'UTC',
            'is_primary' => 0,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ] );
        self::assertNotNull( $this->row_exists( $table, $extra ), 'fixture: the extra location row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a non-main location slug refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_locations', [ 'id' => $extra ] ), 'fixture cleanup: the extra location row is removed' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE slug = %s', [ $table, 'Main', 'main' ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a case-variant main slug refuses (CAST AS BINARY)' );

        $this->db->execute( 'UPDATE %i SET slug = %s WHERE slug = %s', [ $table, 'main', 'Main' ] );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the restored seed passes again' );
    }

    /**
     * Cell license_install — فقط id=1 می‌گذرد.
     * Reached guard: has_disallowed_row(license_install) false با id=1، true با id دیگر.
     * Fails without: بندِ license_install.
     */
    public function test_license_install_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_license_install' );
        $now   = '2026-01-01 00:00:00.000';

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the id=1 license install seed passes' );

        self::assertTrue( $this->db->insert( 'cpms_license_install', [
            'id'         => 2,
            'install_id' => str_repeat( 'a', 32 ),
            'created_at' => $now,
            'updated_at' => $now,
        ] ), 'fixture: the second license install row is written' );
        self::assertNotNull( $this->row_exists( $table, 2 ), 'fixture: the second license install row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a license install row other than id=1 refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_license_install', [ 'id' => 2 ] ), 'fixture cleanup: the second row is removed' );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the seed-only state passes again' );
    }

    /**
     * Cell audit_seq — فقط ردیفِ گاردِ id=1 می‌گذرد.
     * Reached guard: has_disallowed_row(audit_seq) false با id=1، true با id دیگر.
     * Fails without: بندِ audit_seq.
     */
    public function test_audit_seq_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_audit_seq' );
        $now   = '2026-01-01 00:00:00.000';

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the id=1 audit guard seed passes' );

        self::assertTrue( $this->db->insert( 'cpms_audit_seq', [
            'id'            => 2,
            'last_audit_id' => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ] ), 'fixture: the second audit guard row is written' );
        self::assertNotNull( $this->row_exists( $table, 2 ), 'fixture: the second audit guard row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'an audit guard row other than id=1 refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_audit_seq', [ 'id' => 2 ] ), 'fixture cleanup: the second row is removed' );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the seed-only state passes again' );
    }

    /**
     * Cell operational_logs — هر یک از پنج پیامِ مجاز می‌گذرد؛ پیامِ دیگر و
     * متغیرِ کوچک/بزرگِ پیامِ مجاز رد می‌شوند (CAST AS BINARY). شاخهٔ `message IS NULL`
     * دفاعی است (ستون NOT NULL است).
     * Reached guard: has_disallowed_row(operational_logs) false با پیام‌های مجاز، true با پیامِ دیگر.
     * Fails without: بندِ operational_logs.
     */
    public function test_operational_logs_allowlist_rule(): void {
        $table    = $this->db->table( 'cpms_operational_logs' );
        $now      = '2026-01-01 00:00:00.000';
        $allowed  = [ 'MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED' ];
        $inserted = [];

        foreach ( $allowed as $message ) {
            $id          = $this->insert_row( 'cpms_operational_logs', [ 'level' => 'info', 'message' => $message, 'created_at' => $now ] );
            $inserted[]  = $id;
            self::assertNotNull( $this->row_exists( $table, $id ), 'fixture: the ' . $message . ' row exists' );
        }
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'a row of each of the five allowed messages passes' );

        $foreign = $this->insert_row( 'cpms_operational_logs', [ 'level' => 'info', 'message' => 'PTT_FOREIGN_MESSAGE', 'created_at' => $now ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a foreign operational message refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_operational_logs', [ 'id' => $foreign ] ), 'fixture cleanup: the foreign row is removed' );

        $case = $this->insert_row( 'cpms_operational_logs', [ 'level' => 'info', 'message' => 'migration_start', 'created_at' => $now ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a case-variant allowed message refuses (CAST AS BINARY)' );
        self::assertSame( 1, $this->db->delete( 'cpms_operational_logs', [ 'id' => $case ] ), 'fixture cleanup: the case-variant row is removed' );

        foreach ( $inserted as $id ) {
            self::assertSame( 1, $this->db->delete( 'cpms_operational_logs', [ 'id' => $id ] ), 'fixture cleanup: the allowed row is removed' );
        }
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the seed-only state passes again' );
    }

    /**
     * Cell settings — فقط کلید jobs.last_tick_at می‌گذرد. دقیقاً یک ردیفِ مجاز
     * (clinic 1، key بایتیِ jobs.last_tick_at، همان شکلِ نوشتنِ App::recordTick)
     * seed می‌شود و checkِ هدفِ آماده آن را می‌پذیرد؛ سپس کلیدِ همان ردیف به
     * متغیرِ کوچک/بزرگ تغییر می‌کند (بدون INSERT دوم: UNIQUE key حساس به حالت نیست)
     * و رد می‌شود؛ کلیدِ دیگر هم رد می‌شود.
     * Reached guard: بندِ settings در has_disallowed_row() (`key` IS NULL OR CAST AS BINARY <> 'jobs.last_tick_at').
     * Fails without: بدون آن بند، ردیفِ seed‌شدهٔ مجاز هم با شاخهٔ پیش‌فرض رد می‌شد (ACCEPTS ناموفق).
     */
    public function test_settings_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_settings' );
        $now   = '2026-01-01 00:00:00.000';

        // Exactly one allowed row, stored the way the legacy writer keeps it (Settings::set -> wp_json_encode of the tick).
        self::assertTrue( $this->db->query( 'DELETE FROM %i', [ $table ] ), 'fixture: the settings table starts empty' );
        $allowed = $this->insert_row( 'cpms_settings', [
            'clinic_id'  => 1,
            'key'        => 'jobs.last_tick_at',
            'value_json' => '1767225600',
            'updated_at' => $now,
        ] );
        self::assertNotNull( $this->row_exists( $table, $allowed ), 'fixture: the allowed settings row exists' );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the jobs.last_tick_at setting passes' );
        self::assertNull( $this->assert_prepared_code(), 'the prepared-target check accepts the allowed settings row' );

        // Case variant of the SAME row: no second INSERT, the UNIQUE key (clinic_id, key) folds case.
        $this->db->execute( 'UPDATE %i SET `key` = %s WHERE id = %d', [ $table, 'Jobs.Last_Tick_At', $allowed ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a case-variant settings key refuses (CAST AS BINARY)' );
        self::assertSame( 'RESTORE_TARGET_NOT_EMPTY', $this->assert_prepared_code(), 'the prepared-target check refuses the case variant' );

        $this->db->execute( 'UPDATE %i SET `key` = %s WHERE id = %d', [ $table, 'jobs.last_tick_at', $allowed ] );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the restored key passes again' );

        $other = $this->insert_row( 'cpms_settings', [
            'clinic_id'  => 1,
            'key'        => 'ptt.other_key',
            'value_json' => '{}',
            'updated_at' => $now,
        ] );
        self::assertNotNull( $this->row_exists( $table, $other ), 'fixture: the other-key setting row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'another settings key refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_settings', [ 'id' => $other ] ), 'fixture cleanup: the other-key row is removed' );

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the single allowed row passes again' );
    }

    /**
     * Cell jobs — ردیفِ job از هر یک از نوع‌های دوره‌ایِ ثبت‌شده می‌گذرد؛ نوعِ دیگر رد می‌شود.
     * Reached guard: has_disallowed_row(jobs) false با نوع‌های دوره‌ای، true با نوعِ دیگر.
     * Fails without: بندِ jobs.
     */
    public function test_jobs_allowlist_rule(): void {
        $table    = $this->db->table( 'cpms_jobs' );
        $now      = '2026-01-01 00:00:00.000';
        $inserted = [];

        foreach ( array_keys( App::RECURRING_JOBS ) as $type ) {
            $id          = $this->insert_row( 'cpms_jobs', [
                'type'       => $type,
                'status'     => 'queued',
                'priority'   => 5,
                'attempts'   => 0,
                'run_after'  => $now,
                'created_at' => $now,
            ] );
            $inserted[]  = $id;
            self::assertNotNull( $this->row_exists( $table, $id ), 'fixture: the ' . $type . ' job row exists' );
        }
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'a job row of each recurring type passes' );

        $foreign = $this->insert_row( 'cpms_jobs', [
            'type'       => 'ptt.oneshot',
            'status'     => 'queued',
            'priority'   => 5,
            'attempts'   => 0,
            'run_after'  => $now,
            'created_at' => $now,
        ] );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a foreign job type refuses' );
        self::assertSame( 1, $this->db->delete( 'cpms_jobs', [ 'id' => $foreign ] ), 'fixture cleanup: the foreign job row is removed' );

        foreach ( $inserted as $id ) {
            self::assertSame( 1, $this->db->delete( 'cpms_jobs', [ 'id' => $id ] ), 'fixture cleanup: the recurring job row is removed' );
        }
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'the seed-only state passes again' );
    }

    /**
     * Cell rate_limits — کل جدول مجاز است.
     * Reached guard: has_disallowed_row(rate_limits) با یک ردیفِ پنجره false می‌ماند.
     * Fails without: بندِ rate_limits (شاخهٔ پیش‌فرض همان ردیف را رد می‌کند).
     */
    public function test_rate_limits_allowlist_rule(): void {
        $table = $this->db->table( 'cpms_rate_limits' );

        self::assertTrue( $this->db->query( 'INSERT INTO %i (window_key, window_id, hits) VALUES (%s, %d, %d)', [ $table, 'ptt-window', 7, 3 ] ), 'fixture: the rate-limit window row is written' );
        self::assertNotNull( $this->db->fetchValue( 'SELECT hits FROM %i WHERE window_key = %s AND window_id = %d', [ $table, 'ptt-window', 7 ] ), 'fixture: the rate-limit window row exists' );
        self::assertFalse( $this->target->has_disallowed_row( $table ), 'a rate-limit window row passes' );
    }

    /**
     * Cell default branch — ردیفِ کاریِ یک جدولِ فهرست‌نشده رد می‌شود.
     * Reached guard: has_disallowed_row(patient_logins) با یک ردیفِ account true.
     * Fails without: شاخهٔ پایانی (جدولِ فهرست‌نشده بی‌قاعده می‌ماند).
     */
    public function test_business_table_default_branch_refuses(): void {
        $table = $this->db->table( 'cpms_patient_logins' );
        $now   = '2026-01-01 00:00:00.000';

        self::assertFalse( $this->target->has_disallowed_row( $table ), 'an empty business table passes' );

        $id = $this->insert_row( 'cpms_patient_logins', [
            'kind'        => 'account',
            'wp_user_id'  => 1,
            'mobile'      => '09120000099',
            'state'       => 'active',
            'account_key' => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ] );
        self::assertNotNull( $this->row_exists( $table, $id ), 'fixture: the business row exists' );
        self::assertTrue( $this->target->has_disallowed_row( $table ), 'a business row refuses through the default branch' );
        self::assertSame( 1, $this->db->delete( 'cpms_patient_logins', [ 'id' => $id ] ), 'fixture cleanup: the business row is removed' );
    }

    /**
     * Cell end-to-end — assert_prepared(): هدفِ تازه‌نصب می‌گذرد (ردیف‌های ledger
     * نادیده گرفته می‌شوند)؛ یک ردیفِ کاری با RESTORE_TARGET_NOT_EMPTY رد می‌شود.
     * Reached guard: assert_prepared() روی seedها بدون خطا، با ردیفِ کاری با کدِ خطا.
     * Fails without: پرشِ ledger در حلقه (ردیف‌های ledger خودشان رد می‌شوند) یا بندهای allowlist.
     */
    public function test_assert_prepared_passes_on_install_seeds_and_refuses_a_business_row(): void {
        $version = (string) $this->db->fetchValue( 'SELECT MAX(version) FROM %i', [ $this->db->table( 'schema_migrations' ) ] );
        self::assertNotSame( '', $version, 'fixture: the ledger holds rows that assert_prepared() must skip' );

        $code = $this->assert_prepared_code();
        self::assertNull( $code, 'the install-time seeds pass, actual=' . var_export( $code, true ) );

        $id = $this->insert_row( 'cpms_patient_logins', [
            'kind'        => 'account',
            'wp_user_id'  => 1,
            'mobile'      => '09120000098',
            'state'       => 'active',
            'account_key' => 1,
            'created_at'  => '2026-01-01 00:00:00.000',
            'updated_at'  => '2026-01-01 00:00:00.000',
        ] );
        self::assertNotNull( $this->row_exists( $this->db->table( 'cpms_patient_logins' ), $id ), 'fixture: the business row exists' );

        self::assertSame( 'RESTORE_TARGET_NOT_EMPTY', $this->assert_prepared_code(), 'a business row refuses the whole target' );
    }

    /**
     * شکلِ تازه‌نصب داخل تراکنش همین آزمون: seedهای نصب و ردیف‌های مجازِ اولین
     * بارگذاری می‌مانند؛ بقیه حذف می‌شوند (الگوی RestorePreparedEmptyTest).
     */
    private function normalize_to_fresh_install(): void {
        $prefix = $this->db->table( '' );
        $rows   = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $this->db->esc_like( $prefix ) . '%' ]
        );
        $this->db->query( 'SET FOREIGN_KEY_CHECKS = 0' );
        foreach ( $rows as $row ) {
            $table = (string) $row['table_name'];
            if ( $table === $this->db->table( 'schema_migrations' ) || $table === $this->db->table( 'cpms_rate_limits' ) ) {
                continue;
            }
            if ( $table === $this->db->table( 'cpms_clinics' ) || $table === $this->db->table( 'cpms_organizations' ) ) {
                $this->db->query( 'DELETE FROM %i WHERE NOT (id = 1 AND slug = %s)', [ $table, 'default' ] );
                continue;
            }
            if ( $table === $this->db->table( 'cpms_locations' ) ) {
                $this->db->query( 'DELETE FROM %i WHERE slug IS NULL OR slug <> %s', [ $table, 'main' ] );
                continue;
            }
            if ( $table === $this->db->table( 'cpms_license_install' ) || $table === $this->db->table( 'cpms_audit_seq' ) ) {
                $this->db->query( 'DELETE FROM %i WHERE id <> 1', [ $table ] );
                continue;
            }
            if ( $table === $this->db->table( 'cpms_operational_logs' ) ) {
                $this->db->query( 'DELETE FROM %i WHERE message NOT IN (%s, %s, %s, %s, %s)', [ $table, 'MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED' ] );
                continue;
            }
            if ( $table === $this->db->table( 'cpms_settings' ) ) {
                $this->db->query( 'DELETE FROM %i WHERE `key` <> %s', [ $table, 'jobs.last_tick_at' ] );
                continue;
            }
            if ( $table === $this->db->table( 'cpms_jobs' ) ) {
                $types = array_keys( App::RECURRING_JOBS );
                $in    = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
                $this->db->query( "DELETE FROM %i WHERE type NOT IN ($in)", array_merge( [ $table ], $types ) );
                continue;
            }
            $this->db->query( 'DELETE FROM %i', [ $table ] );
        }
        $this->db->query( 'SET FOREIGN_KEY_CHECKS = 1' );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert_row( string $short_table, array $row ): int {
        self::assertTrue( $this->db->insert( $short_table, $row ), 'fixture: the ' . $short_table . ' row is written' );
        $id = $this->db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $id, 'fixture: the ' . $short_table . ' row got an id' );

        return $id;
    }

    private function row_exists( string $table, int $id ): ?string {
        $found = $this->db->fetchValue( 'SELECT id FROM %i WHERE id = %d', [ $table, $id ] );

        return null === $found ? null : (string) $found;
    }

    private function assert_prepared_code(): ?string {
        try {
            $this->target->assert_prepared();
        } catch ( BackupException $error ) {
            return $error->getErrorCode();
        }

        return null;
    }
}
