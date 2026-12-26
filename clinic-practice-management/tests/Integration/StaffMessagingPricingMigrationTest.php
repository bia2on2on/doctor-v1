<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Iran V1 migration 0030 — upgrade safety on MySQL 8 / MariaDB 11.4.
 *
 * Additive-only: seven new tables, no change to any pre-existing financial,
 * clinical, visit or membership column. Repeated migrate() is a no-op and a
 * real 0029 → 0030 upgrade preserves existing invoice/payment rows byte-for-byte.
 */
final class StaffMessagingPricingMigrationTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const VERSION = '2026_10_27_0030';
    // CPMS-20261224-065 (combined tree) — schema-head expectation updated, no method
    // deleted and no assertion removed. OLD: '2026_11_20_0034'. NEW: '2026_12_25_0038', because this combine
    // delivers 0035 (building practices, CPMS-20261224-030e), 0037 (recall and
    // pattern SMS, CPMS-20261224-052) and 0038 (clinic holidays,
    // CPMS-20261224-059), and 0038 is the last of the three.
    // CPMS-20261224-086: OLD 0038; NEW 0039 after adding the payment method enum value.
    private const HEAD_VERSION = '2026_12_26_0039';

    private const TABLES = [
        'cpms_message_threads',
        'cpms_message_participants',
        'cpms_messages',
        'cpms_doctor_consultation_fees',
        'cpms_visit_consultation_fees',
        'cpms_visit_charge_items',
        'cpms_visit_fee_snapshot_failures',
    ];

    /**
     * Durable rows created by the real-table upgrade test. Migration DDL causes
     * an implicit MySQL commit, so WP_UnitTestCase cannot roll these back; they
     * are removed explicitly by tearDown before the next test observes them.
     *
     * @var array<string, int>
     */
    private array $upgradeRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
    }

    protected function tearDown(): void
    {
        try {
            // DDL in the upgrade simulation commits the open WP test
            // transaction. Remove these durable fixture rows before the next
            // integration test counts visits, payments or invoices.
            $this->cleanupUpgradeRows();
            $this->withRealTables(static fn (): array => App::migrations()->migrate());
        } finally {
            parent::tearDown();
        }
    }

    public function testSevenAdditiveTablesExistWithPortableColumnsAndNoForeignKeys(): void
    {
        $db = App::db();
        self::assertSame(self::HEAD_VERSION, App::migrations()->currentVersion());
        self::assertContains(self::VERSION, App::migrations()->applied());
        self::assertSame([], $this->withRealTables(static fn (): array => App::migrations()->migrate()));

        foreach (self::TABLES as $short) {
            $table = $db->table($short);
            $info  = $db->fetchRow(
                'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                [$table]
            );
            self::assertNotNull($info, $short . ' must exist as a real table');
            self::assertSame('InnoDB', (string) $info['ENGINE']);
            self::assertStringStartsWith('utf8mb4_', (string) $info['TABLE_COLLATION']);
        }

        $columns = static function (string $short) use ($db): array {
            return array_column($db->fetchAll(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION',
                [$db->table($short)]
            ), 'COLUMN_NAME');
        };
        self::assertContains('organization_id', $columns('cpms_message_threads'));
        self::assertContains('location_id', $columns('cpms_message_threads'));
        self::assertContains('last_read_message_id', $columns('cpms_message_participants'));
        self::assertContains('body', $columns('cpms_messages'));
        self::assertContains('fee', $columns('cpms_doctor_consultation_fees'));
        self::assertContains('quantity', $columns('cpms_visit_charge_items'));
        self::assertContains('invoiced_invoice_id', $columns('cpms_visit_charge_items'));
        self::assertContains('failed_at', $columns('cpms_visit_fee_snapshot_failures'));

        // The DDL is portable under the WP test-suite temporary-table rewrite:
        // no FOREIGN KEY is declared on the seven new tables.
        foreach (self::TABLES as $short) {
            $fk = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS'
                . " WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
                [$db->table($short)]
            );
            self::assertSame(0, $fk, $short . ' must not add an engine-specific FK');
        }
    }

    public function testUpgradeFrom0029PreservesExistingFinancialRows(): void
    {
        global $wpdb;
        $db  = App::db();
        $now = $db->nowUtcSql();

        // A pre-0030 installation with an already settled invoice and payment.
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => 1, 'full_name' => 'پزشک پیش از ارتقا', 'is_active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]));
        $clinician = $this->rememberUpgradeRow('clinician', (int) $wpdb->insert_id);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => 1, 'mrn' => 'IV1-MIG-' . bin2hex(random_bytes(4)),
            'first_name' => 'پیش', 'last_name' => 'ازارتقا', 'mobile' => '09120000000',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]));
        $patient = $this->rememberUpgradeRow('patient', (int) $wpdb->insert_id);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_visits', [
            'clinic_id' => 1, 'location_id' => (int) $db->fetchValue('SELECT id FROM ' . $db->table('cpms_locations') . ' ORDER BY id'),
            'clinician_id' => $clinician,
            'patient_id' => $patient, 'status' => 'paid', 'source' => 'walk_in',
            'visit_date' => gmdate('Y-m-d'), 'check_in_at' => $now, 'active' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]));
        $visit = $this->rememberUpgradeRow('visit', (int) $wpdb->insert_id);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_invoices', [
            'clinic_id' => 1, 'invoice_number' => 'INV-MIG-' . bin2hex(random_bytes(4)),
            'patient_id' => $patient, 'visit_id' => $visit, 'status' => 'paid',
            'subtotal' => '250000.00', 'total' => '250000.00', 'currency' => 'IRR',
            'paid_amount' => '250000.00', 'balance' => '0.00', 'issued_by_wp_user_id' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]));
        $invoice = $this->rememberUpgradeRow('invoice', (int) $wpdb->insert_id);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_invoice_items', [
            'invoice_id' => $invoice, 'description' => 'ویزیت قدیمی', 'quantity' => '1.00',
            'unit_price' => '250000.00', 'amount' => '250000.00',
        ]));
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_payments', [
            'clinic_id' => 1, 'payment_number' => 'PAY-MIG-' . bin2hex(random_bytes(4)),
            'invoice_id' => $invoice, 'patient_id' => $patient, 'amount' => '250000.00',
            'method' => 'cash', 'idempotency_key' => 'iv1-mig-' . bin2hex(random_bytes(4)),
            'status' => 'captured', 'paid_at' => $now, 'received_by_wp_user_id' => 1, 'created_at' => $now,
        ]));

        $before = [
            'invoice' => $db->fetchRow('SELECT * FROM ' . $db->table('cpms_invoices') . ' WHERE id = %d', [$invoice]),
            'item'    => $db->fetchRow('SELECT * FROM ' . $db->table('cpms_invoice_items') . ' WHERE invoice_id = %d', [$invoice]),
            'payment' => $db->fetchRow('SELECT * FROM ' . $db->table('cpms_payments') . ' WHERE invoice_id = %d', [$invoice]),
        ];

        $this->withRealTables(function () use ($db): void {
            // Roll back later independent migrations before simulating the exact 0029
            // baseline. This test only drops disposable later schemas, not history.
            // CPMS-20261224-065 (combined tree) — migration-sequence expectation updated.
            // The rollback chain includes payment methods 0039 ahead of 0038, 0037 and 0035. No assertion removed, none weakened.
            self::assertSame(self::HEAD_VERSION, App::migrations()->rollbackOne());
            self::assertSame('2026_12_25_0038', App::migrations()->rollbackOne());
            self::assertSame('2026_12_24_0037', App::migrations()->rollbackOne());
            self::assertSame('2026_12_24_0035', App::migrations()->rollbackOne());
            self::assertSame('2026_11_20_0034', App::migrations()->rollbackOne());
            self::assertSame('2026_11_20_0033', App::migrations()->rollbackOne());
            self::assertSame('2026_11_20_0032', App::migrations()->rollbackOne());
            self::assertSame('2026_10_31_0031', App::migrations()->rollbackOne());
            $db->query('DELETE FROM ' . $db->table('cpms_schema_migrations') . ' WHERE version = %s', [self::VERSION]);
            foreach (array_reverse(self::TABLES) as $short) {
                $db->query('DROP TABLE IF EXISTS ' . $db->table($short));
            }
            self::assertSame('2026_10_18_0029', App::migrations()->currentVersion());

            $applied = App::migrations()->migrate();
            self::assertContains(self::VERSION, $applied, '0030 applies forward-only from 0029');
            self::assertContains(self::HEAD_VERSION, $applied, 'the later guard is restored too');
            self::assertSame([], App::migrations()->migrate(), 'repeat migration is a no-op');
        });

        foreach (self::TABLES as $short) {
            self::assertNotNull($db->fetchRow(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                [$db->table($short)]
            ), $short . ' exists after upgrade');
        }
        self::assertSame($before['invoice'], $db->fetchRow('SELECT * FROM ' . $db->table('cpms_invoices') . ' WHERE id = %d', [$invoice]));
        self::assertSame($before['item'], $db->fetchRow('SELECT * FROM ' . $db->table('cpms_invoice_items') . ' WHERE invoice_id = %d', [$invoice]));
        self::assertSame($before['payment'], $db->fetchRow('SELECT * FROM ' . $db->table('cpms_payments') . ' WHERE invoice_id = %d', [$invoice]));
    }

    private function rememberUpgradeRow(string $key, int $id): int
    {
        self::assertGreaterThan(0, $id, $key . ' fixture row must be persisted');
        $this->upgradeRows[$key] = $id;

        return $id;
    }

    private function cleanupUpgradeRows(): void
    {
        if ($this->upgradeRows === []) {
            return;
        }

        $db = App::db();
        $invoice = (int) ($this->upgradeRows['invoice'] ?? 0);
        $visit = (int) ($this->upgradeRows['visit'] ?? 0);
        $patient = (int) ($this->upgradeRows['patient'] ?? 0);
        $clinician = (int) ($this->upgradeRows['clinician'] ?? 0);

        // Child rows first. These are exact ids created by this test only.
        if ($invoice > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_payments') . ' WHERE invoice_id = %d', [$invoice]);
            $db->query('DELETE FROM ' . $db->table('cpms_invoice_items') . ' WHERE invoice_id = %d', [$invoice]);
            $db->query('DELETE FROM ' . $db->table('cpms_invoices') . ' WHERE id = %d', [$invoice]);
        }
        if ($visit > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_visit_status_history') . ' WHERE visit_id = %d', [$visit]);
            $db->query('DELETE FROM ' . $db->table('cpms_visits') . ' WHERE id = %d', [$visit]);
        }
        if ($patient > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_patients') . ' WHERE id = %d', [$patient]);
        }
        if ($clinician > 0) {
            $db->query('DELETE FROM ' . $db->table('cpms_clinicians') . ' WHERE id = %d', [$clinician]);
        }

        // The upgrade simulation's real DDL performed an implicit COMMIT, so
        // the WP test transaction no longer exists. These DELETEs now live in a
        // fresh implicit transaction; commit them explicitly or WP tearDown's
        // ROLLBACK would resurrect the durable rows and pollute later tests.
        // This raw COMMIT is test-only cleanup, never production code.
        $db->query('COMMIT');
        $this->upgradeRows = [];
    }
}
