<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Phase 2 — Schema Foundation (Migrations 0010–0020، ADR-0031/P2-D1/P2-D2):
 *
 *  - fresh-install state (bootstrap) + final version
 *  - upgrade path 0009 → 0020 (rollback + re-migrate؛ الگوی MigrationTest)
 *  - idempotency (re-run = no-op)
 *  - FK integrity (clinic/location)
 *  - UNIQUE های Location-scoped (u_sched_slot / u_slot)
 *  - P2-D2: timezone precedence + گزارش واگرایی
 *  - B-11: audit_logs.clinic_id NULL-able
 *  - حذف DEFAULT tenant=1
 *  - Seed عضویت/clinician_locations (M-13)
 *  - AD-14: patients.identity_id
 */
final class Phase2SchemaTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
    }

    protected function tearDown(): void
    {
        // Self-heal: اگر تستی lifecycle را نصفه گذاشته باشد، دوباره کامل می‌شود
        // (با semantics جدول واقعی — جزئیات: RealTableMigrations).
        try {
            $this->withRealTables(static fn (): array => App::migrations()->migrate());
        } finally {
            App::resetScope();
            parent::tearDown();
        }
    }

    private function db(): \ClinicCore\Infrastructure\Db\CpmsDb
    {
        return App::db();
    }

    private function primaryLocationId(): int
    {
        return (int) $this->db()->fetchValue(
            'SELECT id FROM ' . $this->db()->table('cpms_locations') .
            ' WHERE clinic_id = 1 AND is_primary = 1 LIMIT 1'
        );
    }

    // ================= Fresh install =================

    public function testFreshInstallReachesPhaseTwoSchema(): void
    {
        // CPMS-20261224-065 set the combined head to 0038; CPMS-20261224-086:
        // OLD '2026_12_25_0038' -> NEW '2026_12_26_0039' after adding card_to_card.
        // The new migration is additive; no assertion was removed.
        self::assertSame('2026_12_26_0041', App::migrations()->currentVersion()); // CPMS-20261224-205 F1: head 0041.

        foreach ([
            'cpms_organizations', 'cpms_locations', 'cpms_clinic_memberships',
            'cpms_membership_capabilities', 'cpms_membership_locations',
            'cpms_clinician_locations', 'cpms_patient_identities', 'cpms_audit_seq',
            'cpms_patient_logins',
        ] as $table) {
            $exists = $this->db()->fetchValue(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
                [$this->db()->table($table)]
            );
            self::assertSame(1, (int) $exists, $table . ' باید ساخته شده باشد.');
        }
    }

    public function testClinicsBelongToOrganizationWithFk(): void
    {
        $orgId = $this->db()->fetchValue(
            'SELECT organization_id FROM ' . $this->db()->table('cpms_clinics') . ' LIMIT 1'
        );
        self::assertNotNull($orgId, 'Clinic باید organization_id داشته باشد (NOT NULL — AD-02).');

        $org = $this->db()->fetchRow(
            'SELECT id, slug FROM ' . $this->db()->table('cpms_organizations') . ' WHERE id = %d',
            [(int) $orgId]
        );
        self::assertNotNull($org, 'سازمان پیش‌فرض باید seeded شده باشد.');

        $rejected = $this->db()->wpdb()->query(
            'UPDATE ' . $this->db()->wpdb()->prefix . 'cpms_clinics SET organization_id = 999999 WHERE id = 1' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertFalse((bool) $rejected, 'FK سازمان باید مقدار ناموجود را رد کند.');
    }

    public function testEveryClinicHasPrimaryLocationWithTimezone(): void
    {
        $clinics = $this->db()->fetchAll('SELECT id FROM ' . $this->db()->table('cpms_clinics'));
        self::assertNotEmpty($clinics);

        foreach ($clinics as $clinic) {
            $loc = $this->db()->fetchRow(
                'SELECT id, timezone FROM ' . $this->db()->table('cpms_locations') .
                ' WHERE clinic_id = %d AND is_primary = 1',
                [(int) $clinic['id']]
            );
            self::assertNotNull($loc, 'هر Clinic حداقل یک Location اصلی دارد (AD-15).');
            self::assertNotSame('', (string) $loc['timezone'], 'Location.timezone NOT NULL (P2-D2).');
            self::assertContains((string) $loc['timezone'], \DateTimeZone::listIdentifiers(), 'TZ باید IANA-valid باشد.');
        }
    }

    // ================= Upgrade path =================

    public function testUpgradePathFromSchema0009ToPhaseTwo(): void
    {
        // دادهٔ پیش از فاز ۲ (باقی می‌ماند؟)
        $now = $this->db()->nowUtcSql();
        $this->db()->insert('cpms_patients', [
            'clinic_id' => 1,
            'mrn' => 'P-UPG-2',
            'first_name' => 'بیمار',
            'last_name' => 'ارتقا',
            'mobile' => '09120001122',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $patientId = (int) $this->db()->wpdb_last_insert_id();

        // بازگشت به 0009 — real-table (فیلتر temporary-table وردپرس معلق)
        $versions = [];
        $this->withRealTables(function () use (&$versions): void {
            while (App::migrations()->currentVersion() !== '2026_09_07_0009') {
                $v = App::migrations()->rollbackOne();
                self::assertNotNull($v, 'باید بتوان تا 0009 برگشت.');
                $versions[] = $v;
            }
        });
        self::assertSame(
            // CPMS-20261224-065 (combined tree) — the rollback chain from the head down to
            // 0009 gained four entries: 0039, 0038, 0037 and the previously first 0035. The list
            // is unchanged below 0035. No assertion removed.
            ['2026_12_26_0041', '2026_12_26_0040', '2026_12_26_0039', '2026_12_25_0038', '2026_12_24_0037', '2026_12_24_0035', '2026_11_20_0034', '2026_11_20_0033', '2026_11_20_0032', '2026_10_31_0031', '2026_10_27_0030', '2026_10_18_0029', '2026_10_18_0028', '2026_10_13_0027', '2026_10_11_0026', '2026_10_11_0025', '2026_10_10_0024', '2026_09_26_0023', '2026_09_20_0022', '2026_09_20_0021', '2026_09_09_0020', '2026_09_09_0019', '2026_09_09_0018', '2026_09_09_0017', '2026_09_09_0016', '2026_09_09_0015', '2026_09_09_0014', '2026_09_09_0013', '2026_09_09_0012', '2026_09_09_0011', '2026_09_09_0010'],
            $versions
        );

        // پیش از فاز ۲: ستون‌ها نیستند
        $col = $this->db()->fetchRow('SHOW COLUMNS FROM ' . $this->db()->table('cpms_clinics') . " LIKE 'organization_id'");
        self::assertNull($col);

        // ارتقا
        $applied = $this->withRealTables(static fn (): array => App::migrations()->migrate());
        self::assertContains('2026_09_09_0010', $applied);
        // CPMS-20261224-086: OLD '2026_12_25_0038' -> NEW '2026_12_26_0039'
        // because migration 0039 adds card_to_card while preserving legacy rows.
        self::assertSame('2026_12_26_0041', App::migrations()->currentVersion()); // CPMS-20261224-205 F1: head 0041.

        // داده دست‌نخورده
        $survived = $this->db()->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->db()->table('cpms_patients') . ' WHERE id = %d AND mrn = %s',
            [$patientId, 'P-UPG-2']
        );
        self::assertSame(1, (int) $survived, 'دادهٔ موجود باید از ارتقا جان سالم به در ببرد (AD-12).');

        // idempotent — اجرای دوباره = no-op
        self::assertSame([], $this->withRealTables(static fn (): array => App::migrations()->migrate()));
    }

    // ================= FK integrity =================

    public function testClinicAndLocationForeignKeysRejectOrphans(): void
    {
        global $wpdb;
        $now = $this->db()->nowUtcSql();

        // clinic_id ناموجود (sms_messages — FK تصحیح 0017)
        // ابتدا positive-control: همان INSERT با Clinic واقعی باید موفق شود
        // تا ردِ ردیف دوم قطعاً به‌خاطر FK باشد نه ستون‌های NOT NULL.
        $valid = $wpdb->query(
            'INSERT INTO ' . $wpdb->prefix . "cpms_sms_messages
             (clinic_id, event, recipient, message, status, created_at)
             VALUES (1, 'test', '09120000000', 'x', 'QUEUED', '" . $now . "')" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertTrue((bool) $valid, 'positive-control: INSERT معتبر sms باید موفق شود.');
        $rejected = $wpdb->query(
            'INSERT INTO ' . $wpdb->prefix . "cpms_sms_messages
             (clinic_id, event, recipient, message, status, created_at)
             VALUES (999999, 'test', '09120000001', 'x', 'QUEUED', '" . $now . "')" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertFalse((bool) $rejected, 'FK جدید clinic_id باید یتیمی را رد کند.');

        // location_id ناموجود (schedule_slots — 0013؛ Clinician واقعی، Location غیرواقعی)
        $this->db()->insert('cpms_clinicians', [
            'clinic_id' => 1,
            'full_name' => 'دکتر FK',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $clinicianId = (int) $this->db()->wpdb_last_insert_id();

        $rejected = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                     (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, is_open, created_at, updated_at)
                 VALUES (1, 999999, %d, %s, %s, 20, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicianId,
                '2026-09-10',
                '10:00:00',
                $now,
                $now
            )
        );
        self::assertFalse((bool) $rejected, 'FK location_id باید مقدار ناموجود را رد کند.');
    }

    // ================= UNIQUE های Location-scoped =================

    public function testScheduleUniqueAllowsMultiShiftAndMultiLocation(): void
    {
        global $wpdb;
        $now = $this->db()->nowUtcSql();
        $loc = $this->primaryLocationId();

        $this->db()->insert('cpms_clinicians', [
            'clinic_id' => 1,
            'full_name' => 'دکتر برنامه',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $clinicianId = (int) $this->db()->wpdb_last_insert_id();

        $insert = static function (int $locationId, string $start) use ($wpdb, $now, $clinicianId): bool {
            return (bool) $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule
                         (clinic_id, location_id, clinician_id, day_of_week, start_time, end_time, appointment_duration_min, slot_capacity, is_active, created_at, updated_at)
                     VALUES (1, %d, %d, 0, %s, %s, 20, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    $locationId,
                    $clinicianId,
                    $start,
                    '18:00:00',
                    $now,
                    $now
                )
            );
        };

        // دو شیفت در یک روز/مکان — قبلاً ناممکن (u_sched_day فقط یک ردیف در روز می‌داد)
        self::assertTrue($insert($loc, '09:00:00'));
        self::assertTrue($insert($loc, '14:00:00'), 'شیفت دوم همان روز باید مجاز باشد.');

        // تکرار دقیق ⇒ رد
        self::assertFalse($insert($loc, '09:00:00'), 'تکرار (clinic,location,clinician,dow,start) باید رد شود.');
    }

    public function testSlotUniqueAllowsSameSlotTimeInTwoLocations(): void
    {
        global $wpdb;
        $now = $this->db()->nowUtcSql();
        $loc = $this->primaryLocationId();

        $this->db()->insert('cpms_clinicians', [
            'clinic_id' => 1,
            'full_name' => 'دکتر اسلات',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $clinicianId = (int) $this->db()->wpdb_last_insert_id();

        // Location دوم در همان Clinic
        $wpdb->query(
            'INSERT INTO ' . $wpdb->prefix . "cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (1, 'شعبه دوم', 'second', 'Asia/Tehran', 0, 1, '" . $now . "', '" . $now . "')" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        $loc2 = (int) $wpdb->insert_id;

        $insert = static function (int $locationId) use ($wpdb, $now, $clinicianId): bool {
            return (bool) $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                         (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, is_open, created_at, updated_at)
                     VALUES (1, %d, %d, %s, %s, 20, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    $locationId,
                    $clinicianId,
                    '2026-09-10',
                    '10:00:00',
                    $now,
                    $now
                )
            );
        };

        self::assertTrue($insert($loc));
        self::assertTrue($insert($loc2), 'همان زمان برای همان پزشک در Location دیگر باید مجاز باشد.');
        self::assertFalse($insert($loc), 'تکرار (location,clinician,date,time) باید رد شود.');
    }

    // ================= P2-D2 — Timezone precedence =================

    /**
     * اجرای مستقیم up() مهاجرت 0011 — با semantics جدول واقعی: بدنهٔ up با
     * CREATE TABLE IF NOT EXISTS شروع می‌شود و اگر فیلتر temporary-table وردپرس
     * فعال باشد، CREATE TEMPORARY با FK ساخته می‌شود که InnoDB رد می‌کند
     * (errno 150 — evidence: run 34305395185).
     */
    private function runLocationsMigrationUp(): void
    {
        $migration = require dirname(__DIR__) . '/../src/Migrations/2026_09_09_0011_locations.php';
        $db = $this->db();
        $this->withRealTables(static fn (): mixed => ($migration['up'])($db));
    }

    /**
     * Clinic آزمایشی تازه (بدون Location) — مسیر seed مهاجرت 0011 را تمرین
     * می‌کند، بدون حذف مخرب ردیف‌های واقعیِ Clinicهای موجود.
     */
    private function insertTzClinic(int $id, string $slug, string $columnTz): void
    {
        global $wpdb;
        $now = $this->db()->nowUtcSql();
        // organization جدا resolve می‌شود — MySQL زیرکوئری روی جدولِ هدفِ INSERT
        // را رد می‌کند (ERROR 1093 — رگرسیون run 34309090175).
        $orgId = (int) $wpdb->get_var('SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, %d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $id,
                $orgId,
                'کلینیک ' . $slug,
                $slug,
                $columnTz,
                $now,
                $now
            )
        );
        self::assertNotFalse($ok, 'insertTzClinic باید Clinic واقعی بسازد.');
    }

    /**
     * پاک‌سازی committed-safe Clinic آزمایشی — مستقل از اینکه MySQL روی
     * CREATE TABLE IF NOT EXISTSِ no-op، commit ضمنی انجام داده یا نه:
     *
     *  1) DELETE ردیف‌های Clinic (settings اول — FK به clinics RESTRICT است؛
     *     locations با CASCADE حذف می‌شوند) و لاگ واگرایی همین تست.
     *  2) یک DDL واقعیِ تضمینی (probe) — presence-commit قطعی؛ اگر DELETEها
     *     uncommitted بودند، همین‌جا commit می‌شوند و در پایان تست، ROLLBACK
     *     دیگر آن‌ها را «برنمی‌گرداند» و Clinics leaked باقی نمی‌مانند.
     */
    private function gcTzClinic(int $clinicId): void
    {
        $db = $this->db();
        $db->query('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$clinicId]);
        $db->query('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinicId]);
        $db->query(
            'DELETE FROM ' . $db->table('cpms_operational_logs') .
            " WHERE message LIKE 'PHASE2_TZ_DIVERGENCE%'"
        );

        $probe = $db->wpdb()->prefix . 'cpms_tzgc_probe';
        $this->withRealTables(static function () use ($db, $probe): void {
            $db->query("CREATE TABLE IF NOT EXISTS {$probe} (id INT) ENGINE=InnoDB"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $db->query("DROP TABLE IF EXISTS {$probe}"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        });
    }

    public function testTimezoneSeedPrefersWizardSettingAndReportsDivergence(): void
    {
        try {
            // دادهٔ واگرا برای Clinic تازه: setting معتبرِ متفاوت با ستون
            $this->insertTzClinic(2, 'tz-prefer', 'Asia/Tehran');
            $this->db()->query(
                'INSERT INTO ' . $this->db()->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at)
                 VALUES (2, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = VALUES(updated_at)',
                ['setup.clinic.timezone', '"Asia/Kabul"', $this->db()->nowUtcSql()]
            );
            $this->db()->query(
                'DELETE FROM ' . $this->db()->table('cpms_operational_logs') .
                " WHERE message LIKE 'PHASE2_TZ_DIVERGENCE%'"
            );

            $this->runLocationsMigrationUp();

            $tz = $this->db()->fetchValue(
                'SELECT timezone FROM ' . $this->db()->table('cpms_locations') . ' WHERE clinic_id = 2 AND is_primary = 1 LIMIT 1'
            );
            self::assertSame('Asia/Kabul', (string) $tz, 'قاعدهٔ P2-D2: setting معتبر مقدم است.');

            // واگرایی گزارش شده — نه sync خاموش
            $divergence = $this->db()->fetchValue(
                'SELECT COUNT(*) FROM ' . $this->db()->table('cpms_operational_logs') .
                " WHERE level = 'warning' AND message LIKE 'PHASE2_TZ_DIVERGENCE%'"
            );
            self::assertSame(1, (int) $divergence, 'واگرایی setting/ستون باید گزارش شود.');
            $columnTz = $this->db()->fetchValue('SELECT timezone FROM ' . $this->db()->table('cpms_clinics') . ' WHERE id = 2');
            self::assertSame('Asia/Tehran', (string) $columnTz, 'هیچ سمتی sync نمی‌شود.');
        } finally {
            $this->gcTzClinic(2);
        }
    }

    public function testTimezoneSeedFallsBackToColumnWhenSettingInvalid(): void
    {
        try {
            $this->insertTzClinic(2, 'tz-fallback', 'Asia/Baghdad');
            $this->db()->query(
                'INSERT INTO ' . $this->db()->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at)
                 VALUES (2, %s, %s, %s)
                 ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = VALUES(updated_at)',
                ['setup.clinic.timezone', '"Mars/Olympus_Mons"', $this->db()->nowUtcSql()]
            );
            $this->db()->query(
                'DELETE FROM ' . $this->db()->table('cpms_operational_logs') .
                " WHERE message LIKE 'PHASE2_TZ_DIVERGENCE%'"
            );

            $this->runLocationsMigrationUp();

            $tz = $this->db()->fetchValue(
                'SELECT timezone FROM ' . $this->db()->table('cpms_locations') . ' WHERE clinic_id = 2 AND is_primary = 1 LIMIT 1'
            );
            self::assertSame('Asia/Baghdad', (string) $tz, 'setting نامعتبر ⇒ ستون معتبر.');

            $divergence = $this->db()->fetchValue(
                'SELECT COUNT(*) FROM ' . $this->db()->table('cpms_operational_logs') .
                " WHERE message LIKE 'PHASE2_TZ_DIVERGENCE%'"
            );
            self::assertSame(0, (int) $divergence, 'بدون دو منبع معتبر، واگرایی گزارش نمی‌شود.');
        } finally {
            $this->gcTzClinic(2);
        }
    }

    // ================= B-11 + tenant hygiene =================

    public function testAuditLogAcceptsNullClinicForPreScopeEvents(): void
    {
        $this->db()->insert('cpms_audit_logs', [
            'clinic_id' => null,
            'actor_wp_user_id' => null,
            'actor_role' => 'patient',
            'action' => 'LOGIN_FAILED',
            'resource_type' => 'auth',
            'resource_id' => null,
            'patient_id' => null,
            'prev_hash' => str_repeat('0', 64),
            'row_hash' => hash('sha256', 'phase2-test-null-clinic'),
            'meta_json' => '{}',
            'created_at' => $this->db()->nowUtcSql(),
        ]);
        $count = $this->db()->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->db()->table('cpms_audit_logs') . ' WHERE clinic_id IS NULL AND action = %s',
            ['LOGIN_FAILED']
        );
        self::assertSame(1, (int) $count, 'B-11: رویداد پیش از Scope باید بدون Clinic ثبت شود (NULL، نه 1).');
    }

    public function testTenantDefaultOneRemovedFromSchema(): void
    {
        foreach (['cpms_drug_reference', 'cpms_idempotency_keys', 'cpms_sms_messages'] as $table) {
            $col = $this->db()->fetchRow('SHOW COLUMNS FROM ' . $this->db()->table($table) . " LIKE 'clinic_id'");
            self::assertNotNull($col, $table);
            self::assertNull($col['Default'], $table . '.clinic_id نباید DEFAULT 1 داشته باشد (AD-13 در سطح schema).');
        }

        // sms هم‌نوع با clinics.id
        $sms = $this->db()->fetchRow('SHOW COLUMNS FROM ' . $this->db()->table('cpms_sms_messages') . " LIKE 'clinic_id'");
        self::assertStringContainsStringIgnoringCase('bigint', (string) $sms['Type']);
    }

    // ================= Membership/clinician-location seed =================

    public function testMembershipSeedFromExistingWpRoles(): void
    {
        // کاربر دارای نقش cpms_doctor (DML — در پایان تست rollback می‌شود)
        $created = wp_insert_user([
            'user_login' => 'docmember',
            'user_email' => 'docmember@t.cpms.local',
            'user_pass' => 'x',
        ]);
        self::assertNotInstanceOf(\WP_Error::class, $created, 'wp_insert_user نباید خطا دهد.');
        $userId = (int) $created;
        $doctor = get_role('cpms_doctor');
        self::assertNotNull($doctor);
        $this->db()->wpdb()->query(
            'INSERT INTO ' . $this->db()->wpdb()->prefix . "usermeta (user_id, meta_key, meta_value)
             VALUES (" . $userId . ", '" . $this->db()->wpdb()->prefix . "capabilities', 'a:1:{s:11:\"cpms_doctor\";b:1;}')" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );

        // Seed: migration عضویت idempotent است — بازاجرای مستقیم با کاربرِ
        // جدیدِ دارای نقش، عضویت او را می‌سازد (همان منطق M-13).
        $migration = require dirname(__DIR__) . '/../src/Migrations/2026_09_09_0012_memberships.php';
        ($migration['up'])($this->db());

        $membership = $this->db()->fetchRow(
            'SELECT * FROM ' . $this->db()->table('cpms_clinic_memberships') . ' WHERE wp_user_id = %d LIMIT 1',
            [$userId]
        );
        self::assertNotNull($membership, 'کاربر دارای نقش cpms_* باید Membership seeded شود.');
        self::assertSame('cpms_doctor', (string) $membership['role_key']);
        self::assertSame('active', (string) $membership['status']);
        self::assertSame(1, (int) $membership['is_primary']);
    }

    public function testClinicianLocationSeedLinksHomeClinicPrimaryLocation(): void
    {
        $now = $this->db()->nowUtcSql();
        $this->db()->insert('cpms_clinicians', [
            'clinic_id' => 1,
            'full_name' => 'دکتر مکان',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $clinicianId = (int) $this->db()->wpdb_last_insert_id();

        $migration = require dirname(__DIR__) . '/../src/Migrations/2026_09_09_0012_memberships.php';
        ($migration['up'])($this->db());

        $link = $this->db()->fetchRow(
            'SELECT location_id, is_primary FROM ' . $this->db()->table('cpms_clinician_locations') .
            ' WHERE clinician_id = %d LIMIT 1',
            [$clinicianId]
        );
        self::assertNotNull($link, 'Clinician باید به Location اصلیِ کلینیکِ خانه لینک شود (compatibility).');
        self::assertSame($this->primaryLocationId(), (int) $link['location_id']);
        self::assertSame(1, (int) $link['is_primary']);
    }

    // ================= AD-14 — Patient identity =================

    public function testPatientIdentityIsOrganizationLevelAndDetachable(): void
    {
        $now = $this->db()->nowUtcSql();
        $orgId = (int) $this->db()->fetchValue('SELECT organization_id FROM ' . $this->db()->table('cpms_clinics') . ' WHERE id = 1');

        $this->db()->insert('cpms_patient_identities', [
            'organization_id' => $orgId,
            'internal_ref' => 'PI-TEST-0001',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $identityId = (int) $this->db()->wpdb_last_insert_id();

        $this->db()->insert('cpms_patients', [
            'clinic_id' => 1,
            'identity_id' => $identityId,
            'mrn' => 'P-IDN-1',
            'first_name' => 'بیمار',
            'last_name' => 'هویت',
            'mobile' => '09120003344',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $patientId = (int) $this->db()->wpdb_last_insert_id();

        // حذف Identity ⇒ رکورد بالینی می‌ماند و identity_id NULL می‌شود (SET NULL)
        $this->db()->query('DELETE FROM ' . $this->db()->table('cpms_patient_identities') . ' WHERE id = %d', [$identityId]);
        $after = $this->db()->fetchValue(
            'SELECT identity_id FROM ' . $this->db()->table('cpms_patients') . ' WHERE id = %d',
            [$patientId]
        );
        self::assertNull($after, 'حذف Identity نباید رکورد بالینی Clinic-scoped را حذف کند (AD-14).');
    }
}
