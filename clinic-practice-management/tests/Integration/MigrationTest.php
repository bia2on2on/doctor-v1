<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * TP-15 — Migration: اجرا، Idempotency، Rollback.
 *
 * نکته: DDL در MySQL Commit ضمني دارد؛ WP_UnitTestCase tables را Rollback نمی‌کند.
 * به همین دلیل migrate() در setUp (idempotent) و re-migrate در tearDown.
 *
 * Phase 2 — Real-Table isolation: هر عملیات Migration lifecycle (migrate/
 * rollback) داخل withRealTables اجرا می‌شود چون فیلتر temporary-table خود
 * WP، CREATE/DROP TABLE را به TEMPORARY تبدیل می‌کند و InnoDB روی جدول موقت
 * FK نمی‌پذیرد ( جزئیات: RealTableMigrations).
 */
final class MigrationTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    /** آخرین Migration موجود در src/Migrations (با افزودن Migration جدید به‌روز شود). */
    // CPMS-20261224-065 (combined tree) — schema-head expectation updated, no method
    // deleted and no assertion removed. OLD: '2026_11_20_0034' on release 1 and
    // '2026_12_24_0035' on the CPMS-20261224-030e branch alone. NEW: '2026_12_25_0038',
    // because this combine delivers 0035 (building practices), 0037 (recall and
    // pattern SMS) and 0038 (clinic holidays), and 0038 is the last of them.
    // CPMS-20261224-086: OLD 0038; NEW 0039 after adding the payment method enum value.
    private const LATEST_VERSION = '2026_12_26_0041';

    private const EXPECTED_TABLES = [
        'cpms_clinics', 'cpms_clinicians', 'cpms_patients', 'cpms_patient_user_links',
        'cpms_patient_merges', 'cpms_otp_tokens', 'cpms_idempotency_keys', 'cpms_schedule',
        'cpms_schedule_exceptions', 'cpms_schedule_slots', 'cpms_slot_holds', 'cpms_appointments',
        'cpms_visits', 'cpms_visit_status_history', 'cpms_clinical_notes', 'cpms_clinical_note_versions',
        'cpms_handwriting_documents', 'cpms_handwriting_pages', 'cpms_handwriting_page_versions',
        'cpms_ocr_jobs', 'cpms_prescriptions', 'cpms_prescription_items', 'cpms_drug_reference',
        'cpms_recommendations', 'cpms_follow_ups', 'cpms_medical_attachments', 'cpms_services',
        'cpms_invoices', 'cpms_invoice_items', 'cpms_payments', 'cpms_payment_adjustments',
        'cpms_notifications', 'cpms_jobs', 'cpms_audit_logs', 'cpms_audit_seq', 'cpms_operational_logs',
        'cpms_settings', 'cpms_rate_limits',
        'cpms_license_install', 'cpms_license_state',
        'cpms_organizations', 'cpms_locations', 'cpms_clinic_memberships',
        'cpms_membership_capabilities', 'cpms_membership_locations',
        'cpms_clinician_locations', 'cpms_patient_identities', 'cpms_patient_identity_links',
        'cpms_custom_role_defs', 'cpms_custom_role_capabilities',
        'cpms_patient_logins', 'cpms_building_finance_consents', 'cpms_refunds',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
    }

    protected function tearDown(): void
    {
        try {
            $this->withRealTables(static fn (): array => App::migrations()->migrate()); // بازیابی برای تست‌های بعد
        } finally {
            parent::tearDown();
            cpms_install_demo_test_license();
            self::commit_transaction();
        }
    }

    public function testInitialMigrationCreatesAllTables(): void
    {
        global $wpdb;

        foreach (self::EXPECTED_TABLES as $short) {
            $table = App::db()->table($short);
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->assertSame($table, $exists, "missing table: {$short}");
        }
        // آخرین Migration اعمال‌شده — با افزودن 0002/0003 به‌روز شد
        $this->assertSame(self::LATEST_VERSION, App::migrations()->currentVersion());
    }

    public function testDefaultClinicSeeded(): void
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, slug, timezone FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                1
            ),
            ARRAY_A
        );
        $this->assertNotNull($row);
        $this->assertSame('default', $row['slug']);
        $this->assertSame('Asia/Tehran', $row['timezone']);
    }

    public function testMigrateIsIdempotent(): void
    {
        $secondRun = $this->withRealTables(static fn (): array => App::migrations()->migrate());
        $this->assertSame([], $secondRun, 'اجرای دوم نباید Migration جدید داشته باشد');
    }

    public function testSlotUniqueConstraint(): void
    {
        // K-2 + Phase2/0014: UNIQUE (location_id, clinician_id, slot_date, slot_time)
        // — Location-scoped؛ دو مکانِ یک Clinician می‌توانند Slot همسان داشته باشند.
        $this->assertTrue($this->hasUnique('cpms_schedule_slots', ['location_id', 'clinician_id', 'slot_date', 'slot_time']));
        $this->assertFalse(
            $this->hasUnique('cpms_schedule_slots', ['clinician_id', 'slot_date', 'slot_time']),
            'UNIQUE سه‌ستونی قدیمی باید با تعریف Location-scoped جایگزین شده باشد'
        );
    }

    public function testPaymentIdempotencyUnique(): void
    {
        // K-3: UNIQUE (invoice_id, idempotency_key) — ضد Double Payment
        $this->assertTrue($this->hasUnique('cpms_payments', ['invoice_id', 'idempotency_key']));
    }

    public function testRefundIdempotencyUniquePerClinic(): void
    {
        $this->assertTrue($this->hasUnique('cpms_refunds', ['clinic_id', 'idempotency_key']));
        $this->assertFalse($this->hasUnique('cpms_refunds', ['idempotency_key']));
    }

    public function testIdempotencyScopeUnique(): void
    {
        // F9 (بدهی F7 §9) + C6/0020: دامنه یکتایی = ستون‌های کتاب‌keeping + clinic_id
        $this->assertTrue($this->hasUnique('cpms_idempotency_keys', ['key', 'endpoint', 'wp_user_id', 'context_id', 'clinic_id']));
        $this->assertFalse($this->hasUnique('cpms_idempotency_keys', ['key']), 'u_idem_key قدیمی باید حذف شده باشد');
    }

    public function testClinicianUserUnique(): void
    {
        // F9 (ADR-0027 Minor #12): یکپارچگی 1:1 Clinician ↔ WP User
        $this->assertTrue($this->hasUnique('cpms_clinicians', ['wp_user_id']));
    }


    /**
     * Phase 2 — rollback تا جایی که $target «آخرین نسخهٔ اعمال‌شده» باشد.
     *
     * معنا: پس از بازگشت، $target هنوز اعمال است و مابقی revert شده‌اند.
     * برای حالت «پیش از X» باید target = نسخهٔ قبل از X باشد (الگوی تست
     * قدیمی: rollback از 0009 تا 0006 ⇒ آخرین اعمال‌شده = 0005).
     * رگرسیون 6990d1e: target=0006 یعنی 0006 هنوز اعمال است — حالت ناهمخوان
     * که migrate بعدی را به خطای FK کشاند (evidence: run 34303558072).
     */
    private function rollbackTo(string $target): void
    {
        $this->withRealTables(function () use ($target): void {
            while (App::migrations()->currentVersion() !== $target) {
                $v = App::migrations()->rollbackOne();
                self::assertNotNull($v, 'rollbackOne نباید پیش از ' . $target . ' به null برسد.');
            }
        });
    }

    /**
     * F9 — Upgrade Path: دیتابیسِ حالت قدیمی (0005: ستون‌های Nullable +
     * u_idem_key تک‌ستونی) → migrate() → نرمال‌سازی NULL→0 + ایندکس جدید؛
     * داده موجود حفظ می‌شود (بدون حذف/merge).
     */
    public function testUpgradePathFromLegacyIdempotencyState(): void
    {
        global $wpdb;
        $t = App::db()->table('cpms_idempotency_keys');

        // بازگشت به حالت پیش از 0006/0007 — ابتدا از روی Migrationهای فاز ۲
        // (0010..0018 و 0020 دارای down() کامل‌اند) و سپس 0009/0008/0007/0006
        $this->rollbackTo('2026_09_07_0005');

        // شکل قدیمی: ستون Nullable + u_idem_key
        $col = $wpdb->get_row("SHOW COLUMNS FROM {$t} LIKE 'context_id'", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $this->assertSame('YES', $col['Null']);
        $this->assertNotNull($wpdb->get_row("SHOW INDEX FROM {$t} WHERE Key_name = 'u_idem_key'")); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // داده legacy (context NULL — الگوی booking/confirm قبل از F9)
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$t} (`key`, clinic_id, wp_user_id, endpoint, context_id, status, created_at) VALUES (%s, 1, 7, 'booking/confirm', NULL, 0, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'legacy-key-0001',
                $now
            )
        );
        $legacyId = (int) $wpdb->insert_id;

        // Upgrade
        $applied = $this->withRealTables(static fn (): array => App::migrations()->migrate());
        $this->assertContains('2026_09_07_0006', $applied);
        $this->assertContains('2026_09_07_0007', $applied);

        // ستون‌ها NOT NULL + ایندکس جدید؛ u_idem_key حذف
        $col = $wpdb->get_row("SHOW COLUMNS FROM {$t} LIKE 'context_id'", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $this->assertSame('NO', $col['Null']);
        $this->assertNotNull($wpdb->get_row("SHOW INDEX FROM {$t} WHERE Key_name = 'u_idem_scope'")); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $this->assertNull($wpdb->get_row("SHOW INDEX FROM {$t} WHERE Key_name = 'u_idem_key'")); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // داده legacy حفظ + نرمال‌سازی NULL→0 (نه حذف، نه merge)
        $row = $wpdb->get_row($wpdb->prepare("SELECT wp_user_id, context_id FROM {$t} WHERE id = %d", $legacyId), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $this->assertSame(7, (int) $row['wp_user_id']);
        $this->assertSame(0, (int) $row['context_id']);

        // سرویسِ جدید ردیف legacy را پیدا می‌کند (کتاب‌keeping سالم پس از Upgrade)
        $svc = new \ClinicCore\Infrastructure\Security\Idempotency(App::db());
        $check = $svc->check('legacy-key-0001', 'booking/confirm', 7, null, 1);
        $this->assertTrue($check['is_replay'], 'کلید PENDING قدیمی باید به‌عنوان in-flight شناسایی شود');
        $this->assertSame(409, $check['response_code']);
    }

    /**
     * F9 — Preflight: تکراری در دامنه هدف → Migration با خطا متوقف می‌شود؛
     * بدون تغییر داده (نه حذف، نه merge خودکار) و بدون ثبت version.
     */
    public function testPreflightAbortsOnDuplicateIdempotencyScope(): void
    {
        global $wpdb;
        $t = App::db()->table('cpms_idempotency_keys');

        // شبیه‌سازی داده معیوب: u_idem_key حذف + دو ردیف هم‌دامنه (مثلاً حاصل Restore/Import)
        $this->rollbackTo('2026_09_07_0005');
        $wpdb->query("ALTER TABLE {$t} DROP INDEX `u_idem_key`"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        $now = App::db()->nowUtcSql();
        foreach ([11, 12] as $i) {
            $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO {$t} (`key`, clinic_id, wp_user_id, endpoint, context_id, status, created_at) VALUES (%s, 1, 7, 'booking/confirm', NULL, 0, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    'corrupt-key-' . $i,
                    $now
                )
            );
        }
        // همان کلید در هر دو ردیف → پس از نرمال‌سازی در دامنه هدف تکراری
        $wpdb->query($wpdb->prepare("UPDATE {$t} SET `key` = %s WHERE `key` LIKE 'corrupt-key-%%'", 'corrupt-key-same')); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        try {
            try {
                $this->withRealTables(static fn (): array => App::migrations()->migrate());
                $this->fail('Preflight باید Migration را متوقف می‌کرد');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('duplicate idempotency rows', $e->getMessage());
            }

            // بدون تغییر داده + بدون ثبت version → 0006 هنوز اعمال‌نشده
            $applied = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . App::db()->table('cpms_schema_migrations') . " WHERE version = '2026_09_07_0006'"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->assertSame(0, $applied);
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE `key` = 'corrupt-key-same'"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->assertSame(2, $count, 'هیچ ردیفی حذف/merge نشده است');
        } finally {
            // پاک‌سازی دستی (مثل سناریوی واقعی) — حتی اگر assertion شکست بخورد تا
            // tearDown/migrate سوئیچ بعدی سالم بماند (DDL تراکنش تست را می‌شکند)
            $wpdb->query("DELETE FROM {$t} WHERE `key` = 'corrupt-key-same' AND id > (SELECT min_id FROM (SELECT MIN(id) min_id FROM {$t} WHERE `key` = 'corrupt-key-same') x)"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }

        $applied = $this->withRealTables(static fn (): array => App::migrations()->migrate());
        $this->assertContains('2026_09_07_0006', $applied);
    }

    /**
     * F9 — Preflight ایندکس Clinician: تکراری wp_user_id → توقف بدون تغییر.
     */
    public function testPreflightAbortsOnDuplicateClinicianUser(): void
    {
        global $wpdb;
        $t = App::db()->table('cpms_clinicians');
        $now = App::db()->nowUtcSql();
        // Rows present before this test adds its fixture, re-checked after cleanup.
        $baseline = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        // شبیه‌سازی نصب قدیمی: ایندکس نیست + دو پزشک به یک کاربر متصل
        $wpdb->query("ALTER TABLE {$t} DROP INDEX `u_clinician_user`"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->delete(App::db()->table('cpms_schema_migrations'), ['version' => '2026_09_07_0007']);

        $uid = (int) wp_create_user('mig_dup_doctor', 'pass-12345', 'mig_dup@test.local');
        $u = get_userdata($uid);
        if ($u !== false) {
            $u->set_role('cpms_doctor');
        }
        // Ids of the rows inserted below; real DDL in this test commits implicitly,
        // so the cleanup needs these ids to remove precisely these rows.
        $ids = [];
        foreach ([1, 2] as $i) {
            $inserted = $wpdb->query(
                $wpdb->prepare(
                    "INSERT INTO {$t} (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (1, %s, %d, 1, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    'Dr Dup ' . $i,
                    $uid,
                    $now,
                    $now
                )
            );
            if ($inserted !== false) {
                $ids[] = (int) $wpdb->insert_id; // wpdb::query() returns false on error
            }
        }

        try {
            try {
                $this->withRealTables(static fn (): array => App::migrations()->migrate());
                $this->fail('Preflight باید Migration را متوقف می‌کرد');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('share the same wp_user_id', $e->getMessage());
            }

            // بدون تغییر داده
            $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE wp_user_id = %d", $uid)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->assertSame(2, $count);
            $this->assertNull($wpdb->get_row("SHOW INDEX FROM {$t} WHERE Key_name = 'u_clinician_user'")); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        } finally {
            // رفع دستی (NULL کردن پیوند اضافی) — حتی اگر assertion شکست بخورد
            $wpdb->query($wpdb->prepare("UPDATE {$t} SET wp_user_id = NULL WHERE wp_user_id = %d AND full_name = 'Dr Dup 2'", $uid)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            // Remove the two fixtures by their ids and commit: the real DDL above
            // commits implicitly, so these rows outlive the suite transaction.
            if ($ids !== []) {
                $wpdb->query('COMMIT');
                foreach ($ids as $id) {
                    if ($id > 0) {
                        App::db()->delete('cpms_clinicians', ['id' => $id]);
                    }
                }
                $wpdb->query('COMMIT');
            }
        }

        // Rows left behind here would be still present for the next test in this
        // suite; checked after cleanup so a failure points at the leftover rows.
        $after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $this->assertSame(
            $baseline,
            $after,
            "cpms_clinicians row count changed across this test: before={$baseline}, after={$after}"
        );

        $applied = $this->withRealTables(static fn (): array => App::migrations()->migrate());
        $this->assertContains('2026_09_07_0007', $applied);
    }

    /**
     * F1 — A refund claim is durable history. Rolling back 0041 must not drop
     * the table or its migration marker while a claim exists.
     *
     * The fixture builds a fully valid financial parent chain with foreign key
     * checks enabled, so the guard is exercised without disabling integrity.
     * WP_UnitTestCase rolls the rows back at tear down; the explicit deletion
     * below also covers the case where a DDL statement implicitly committed.
     */
    public function testRefundRollbackRefusesWhenClaimExists(): void
    {
        global $wpdb;

        $db     = App::db();
        $now    = $db->nowUtcSql();
        $table  = $db->table('cpms_refunds');
        $parent = [
            'clinician' => $db->table('cpms_clinicians'),
            'patient'   => $db->table('cpms_patients'),
            'visit'     => $db->table('cpms_visits'),
            'invoice'   => $db->table('cpms_invoices'),
            'payment'   => $db->table('cpms_payments'),
        ];
        $ids    = [];
        $suffix = bin2hex(random_bytes(5));
        $this->withRealTables(function () use ($wpdb, $db, $table, $parent, $now, $suffix, &$ids): void {
            try {
                self::assertNotFalse($wpdb->insert($parent['clinician'], [
                    'clinic_id' => 1, 'full_name' => 'Rollback Guard Clinician',
                    'created_at' => $now, 'updated_at' => $now,
                ]), 'fixture clinician');
                $ids['clinician'] = (int) $wpdb->insert_id;

                self::assertNotFalse($wpdb->insert($parent['patient'], [
                    'clinic_id' => 1, 'mrn' => 'RBG-' . $suffix, 'first_name' => 'Guard',
                    'last_name' => 'Fixture', 'mobile' => '09' . $suffix,
                    'created_at' => $now, 'updated_at' => $now,
                ]), 'fixture patient');
                $ids['patient'] = (int) $wpdb->insert_id;

                $location = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE clinic_id = %d AND is_primary = 1 ORDER BY id LIMIT 1',
                    1
                ));
                self::assertGreaterThan(0, $location, 'fixture: the primary Location exists');
                self::assertNotFalse($wpdb->insert($parent['visit'], [
                    'clinic_id' => 1, 'location_id' => $location, 'clinician_id' => $ids['clinician'],
                    'patient_id' => $ids['patient'], 'visit_date' => substr($now, 0, 10),
                    'check_in_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]), 'fixture visit');
                $ids['visit'] = (int) $wpdb->insert_id;

                self::assertNotFalse($wpdb->insert($parent['invoice'], [
                    'clinic_id' => 1, 'invoice_number' => 'INV-' . $suffix,
                    'patient_id' => $ids['patient'], 'visit_id' => $ids['visit'],
                    'issued_by_wp_user_id' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]), 'fixture invoice');
                $ids['invoice'] = (int) $wpdb->insert_id;

                self::assertNotFalse($wpdb->insert($parent['payment'], [
                    'clinic_id' => 1, 'payment_number' => 'PAY-' . $suffix,
                    'invoice_id' => $ids['invoice'], 'patient_id' => $ids['patient'],
                    'amount' => 0, 'method' => 'cash', 'idempotency_key' => 'rb-' . $suffix,
                    'paid_at' => $now, 'received_by_wp_user_id' => 1, 'created_at' => $now,
                ]), 'fixture payment');
                $ids['payment'] = (int) $wpdb->insert_id;

                self::assertNotFalse($wpdb->insert($table, [
                    'clinic_id' => 1, 'payment_id' => $ids['payment'],
                    'invoice_id' => $ids['invoice'],
                    'idempotency_key' => $suffix . '-0041',
                    'request_fingerprint' => str_repeat('a', 64),
                    'spec_version' => 1, 'amount_intent' => 'remaining',
                    'reason' => 'rollback guard fixture', 'amount' => 0,
                    'response_json' => null, 'actor_wp_user_id' => 1,
                    'refunded_at' => null, 'created_at' => $now,
                ]), 'the rollback fixture must be inserted');
                $ids['refund'] = (int) $wpdb->insert_id;

                try {
                    App::migrations()->rollbackOne();
                    self::fail('0041 rollback must refuse to discard durable refund history');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('Refund history exists', $error->getMessage());
                }

                self::assertSame('2026_12_26_0041', App::migrations()->currentVersion());
                self::assertSame(1, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE id = %d", $ids['refund'])));
                self::assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)));
            } finally {
                $cleanup = [
                    ['refund', $table], ['payment', $parent['payment']],
                    ['invoice', $parent['invoice']], ['visit', $parent['visit']],
                    ['patient', $parent['patient']], ['clinician', $parent['clinician']],
                ];
                foreach ($cleanup as [$key, $target]) {
                    if (isset($ids[$key])) {
                        $wpdb->query($wpdb->prepare("DELETE FROM {$target} WHERE id = %d", $ids[$key]));
                    }
                }
                $this->withRealTables(static fn (): array => App::migrations()->migrate());
            }
        });
    }

    /**
     * F1-2 — Fail-loud: خطای SQL در up() → Migration واقعاً شکست می‌خورد؛
     * version ثبت نمی‌شود و Migrationهای بعدی اجرا نمی‌شوند.
     * (پیش از رفع، خطای SQL soft-fail می‌شد و Migration «موفق» ثبت می‌شد —
     * همان کلاس خطایی که در Migration 0009 رخ داد: ALTER بی‌صدا رد شد
     * ولی version ثبت شد.)
     */
    public function testFailingMigrationAbortsAndIsNotRecorded(): void
    {
        $dir = sys_get_temp_dir() . '/cpms_mig_fail_test_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($dir);

        file_put_contents($dir . '/2099_01_01_0001_bad_migration.php', <<<'PHP'
<?php
declare(strict_types=1);
use ClinicCore\Infrastructure\Db\CpmsDb;
return [
    'version' => '2099_01_01_0001',
    'description' => 'F1-2 regression: deliberately failing migration',
    'up' => function (CpmsDb $db): void {
        $db->query('SELECT * FROM cpms_table_that_does_not_exist');
    },
    'down' => function (CpmsDb $db): void {},
];
PHP);
        file_put_contents($dir . '/2099_01_01_0002_good_migration.php', <<<'PHP'
<?php
declare(strict_types=1);
use ClinicCore\Infrastructure\Db\CpmsDb;
return [
    'version' => '2099_01_01_0002',
    'description' => 'F1-2 regression: good migration after the failing one',
    'up' => function (CpmsDb $db): void {},
    'down' => function (CpmsDb $db): void {},
];
PHP);

        $runner = new \ClinicCore\Migrations\MigrationRunner(App::db(), App::op(), $dir);

        try {
            try {
                $runner->migrate();
                $this->fail('Migration دارای خطای SQL باید RuntimeException می‌داد');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('SQL error', $e->getMessage());
            }

            $applied = $runner->applied();
            $this->assertContains('2026_09_05_0001', $applied, 'applied() must return individual version elements, not a concatenated string');
            $this->assertNotContains('2099_01_01_0001', $applied, 'version Migration شکست‌خورده نباید ثبت شود');
            $this->assertNotContains('2099_01_01_0002', $applied, 'Migrationهای پس از Migration شکست‌خورده نباید اجرا شوند');
        } finally {
            foreach (glob($dir . '/*.php') ?: [] as $f) {
                unlink($f);
            }
            rmdir($dir);
        }
    }

    private function hasUnique(string $short, array $columns): bool
    {
        global $wpdb;
        $table = App::db()->table($short);
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table}", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        foreach ($indexes as $idx) {
            $col = $idx['Column_name'];
            $name = $idx['Key_name'];
            $isUnique = (int) $idx['Non_unique'] === 0 && $name !== 'PRIMARY';
            if (!$isUnique) {
                continue;
            }
            // جمع کلیدهای همین index
            $cols = [];
            foreach ($indexes as $i2) {
                if ($i2['Key_name'] === $name) {
                    $cols[$i2['Seq_in_index']] = $i2['Column_name'];
                }
            }
            ksort($cols);
            if (array_values($cols) === $columns) {
                return true;
            }
        }

        return false;
    }
}
