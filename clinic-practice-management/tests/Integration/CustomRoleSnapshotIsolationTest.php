<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\CustomRoleRepository;
use RuntimeException;
use WP_UnitTestCase;

/** Snapshot visibility on a server with snapshot isolation enabled. */
final class CustomRoleSnapshotIsolationTest extends WP_UnitTestCase
{
    private int $clinicId = 0;
    private int $manager = 0;
    private int $target = 0;
    private int $clinicCountBefore = 0;

    private const SNAPSHOT_PROBE = "SHOW VARIABLES LIKE 'innodb_snapshot_isolation'";
    private const BINLOG_PROBE = 'SELECT @@SESSION.binlog_format AS format';

    /**
     * Reached guard: a snapshot read precedes a committed definition change.
     * Fails without: the opted-in transaction using READ COMMITTED.
     */
    public function testOptedInSnapshotTransactionSeesWinner(): void
    {
        $db = App::db();
        $snapshot = $db->fetch_all_strict(self::SNAPSHOT_PROBE);
        if (!in_array(strtoupper((string) ($snapshot[0]['Value'] ?? 'OFF')), ['ON', '1'], true)) {
            self::markTestSkipped('Requires innodb_snapshot_isolation=ON; the server reports absent or OFF.');
        }
        $binlog = $db->fetch_all_strict(self::BINLOG_PROBE);
        if ('STATEMENT' === strtoupper((string) ($binlog[0]['format'] ?? 'STATEMENT'))) {
            self::markTestSkipped('READ COMMITTED write coverage requires a row-capable binlog format.');
        }
        $defaults = $db->fetch_all_strict("SHOW VARIABLES LIKE 'tx_isolation'");
        if ('REPEATABLE-READ' !== strtoupper((string) ($defaults[0]['Value'] ?? ''))) {
            self::markTestSkipped('The next-transaction reset control requires a REPEATABLE READ session default.');
        }

        $key = 'arc_snapshot_' . bin2hex(random_bytes(3));
        $id = (new CustomRoleRepository($db))->define($this->clinicId, $key, ['cpms_search'], 'Snapshot before');
        $table = $db->table('cpms_custom_role_defs');
        global $wpdb;
        self::assertNotFalse($wpdb->query('COMMIT'));
        $hooks = isset($GLOBALS['wp_filter']['query']) ? clone $GLOBALS['wp_filter']['query'] : null;
        $reader = null;
        $writer = null;
        remove_all_filters('query');
        try {
            $reader = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
            $reader->set_prefix($wpdb->prefix);
            $reader_db = new CpmsDb($reader);
            $writer = $this->freshMysqli();
            $reader_db->transactional(function () use ($reader_db, $writer, $table, $id): void {
                self::assertSame(1, (int) $reader_db->fetchValue('SELECT version FROM ' . $table . ' WHERE id = %d', [$id]));
                self::assertTrue($writer->query('UPDATE ' . $table . " SET version = 2, display_name = 'Snapshot winner' WHERE id = " . $id));
                self::assertSame(1, $writer->affected_rows);
                $row = $reader_db->fetchRowForUpdate('SELECT version, display_name FROM ' . $table . ' WHERE id = %d', [$id]);
                self::assertNotNull($row);
                self::assertSame(2, (int) $row['version']);
                self::assertSame('Snapshot winner', $row['display_name']);
            }, true);

            $reader_db->transactional(function () use ($reader_db, $writer, $table, $id): void {
                self::assertSame(2, (int) $reader_db->fetchValue('SELECT version FROM ' . $table . ' WHERE id = %d', [$id]));
                self::assertTrue($writer->query('UPDATE ' . $table . ' SET version = 3 WHERE id = ' . $id));
                self::assertSame(1, $writer->affected_rows);
                self::assertSame(2, (int) $reader_db->fetchValue('SELECT version FROM ' . $table . ' WHERE id = %d', [$id]));
            });
        } finally {
            if ($reader instanceof \wpdb) {
                $reader->close();
            }
            if ($writer instanceof \mysqli) {
                $writer->close();
            }
            if ($hooks !== null) {
                $GLOBALS['wp_filter']['query'] = $hooks;
            } else {
                unset($GLOBALS['wp_filter']['query']);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        $this->clinicCountBefore = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics'));
        $organization = (int) App::db()->fetchValue('SELECT organization_id FROM ' . App::db()->table('cpms_clinics') . ' ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $organization);
        $this->clinicId = $this->makeClinic($organization, 'archive-race');
        $this->manager = $this->makeUser('arc_race_manager_' . bin2hex(random_bytes(3)));
        $this->target = $this->makeUser('arc_race_target_' . bin2hex(random_bytes(3)));
        App::membership_service()->create_membership($this->clinicId, $this->manager, RolesAndCapabilities::ROLE_MANAGER);
        App::membership_service()->create_membership($this->clinicId, $this->target, RolesAndCapabilities::ROLE_SECRETARY);
        wp_set_current_user($this->manager);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        $this->removeOwnFixtures();
        parent::tearDown();
    }

    private function removeOwnFixtures(): void
    {
        if ($this->clinicId <= 0) {
            return;
        }
        global $wpdb;
        $db = App::db();
        $failures = [];

        // 1) The WordPress users this fixture created. Deleted first so no
        // membership can outlive its user; their usermeta goes with them.
        $userIds = array_values(array_filter(
            [$this->manager, $this->target],
            static fn (int $id): bool => $id > 0
        ));
        if ($userIds !== []) {
            if (!function_exists('wp_delete_user')) {
                require_once ABSPATH . 'wp-admin/includes/user.php';
            }
            foreach ($userIds as $userId) {
                if (get_userdata($userId) !== false) {
                    wp_delete_user($userId);
                }
            }
        }

        // 2) Clinic-owned rows in foreign-key order: audit rows first
        // (cpms_audit_logs.clinic_id references the Clinic without a delete
        // cascade), then the definition (its capability rows cascade) and the
        // memberships (their capability/assignment rows cascade), then the Clinic.
        $statements = [
            'audit rows' => [
                'DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE clinic_id = %d',
                [$this->clinicId],
            ],
            'custom-role definitions' => [
                'DELETE FROM ' . $db->table('cpms_custom_role_defs') . ' WHERE clinic_id = %d',
                [$this->clinicId],
            ],
            'memberships' => [
                'DELETE FROM ' . $db->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d',
                [$this->clinicId],
            ],
            'clinic' => [
                'DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
                [$this->clinicId],
            ],
        ];
        foreach ($statements as $label => [$sql, $params]) {
            if (!$db->query($sql, $params)) {
                $failures[] = $label;
            }
        }

        // 3) Durable: the fixtures were committed, so the removal must be too —
        // the framework's own per-test transaction would otherwise roll the
        // deletes back while a count read inside it still looked clean
        // (run 38427517780: four cases, four Clinic rows left behind).
        if ($wpdb->query('COMMIT') === false) {
            $failures[] = 'commit';
        }
        if ($failures !== []) {
            self::fail(
                'archival race cleanup failed ('
                . implode(', ', $failures)
                . '); the test body result above is unaffected by this cleanup failure'
            );
        }

        // 4) Prove ownership row by row, by the keys this test created.
        $after = $this->ownershipRowCounts($db, $wpdb);
        self::assertSame(
            array_fill_keys(array_keys($after), 0),
            $after,
            'cleanup must remove owned rows (by key, not by count)'
        );
        foreach ($userIds as $userId) {
            self::assertFalse(
                get_userdata($userId) !== false,
                'tracked WordPress user ' . $userId . ' must be gone after cleanup'
            );
        }
        $remaining = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics'));
        self::assertSame(
            $this->clinicCountBefore,
            $remaining,
            'the archival race must leave the shared database exactly as it found it'
        );
    }

    /** @return array<string, int> */
    private function ownershipRowCounts(CpmsDb $db, \wpdb $wpdb): array
    {
        $userIds = array_values(array_filter(
            [$this->manager, $this->target],
            static fn (int $id): bool => $id > 0
        ));
        $in = $userIds === [] ? '0' : implode(',', array_map('intval', $userIds));

        return [
            'clinic_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
                [$this->clinicId]
            ),
            'definition_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_custom_role_defs') . ' WHERE clinic_id = %d',
                [$this->clinicId]
            ),
            'definition_capability_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_custom_role_capabilities')
                . ' WHERE role_def_id IN (SELECT id FROM ' . $db->table('cpms_custom_role_defs') . ' WHERE clinic_id = %d)',
                [$this->clinicId]
            ),
            'membership_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d',
                [$this->clinicId]
            ),
            'audit_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table('cpms_audit_logs') . ' WHERE clinic_id = %d',
                [$this->clinicId]
            ),
            'owned_user_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'users` WHERE ID IN (' . $in . ')'
            ),
            'owned_usermeta_rows' => (int) $db->fetchValue(
                'SELECT COUNT(*) FROM `' . $wpdb->prefix . 'usermeta` WHERE user_id IN (' . $in . ')'
            ),
        ];
    }

    private function freshMysqli(): \mysqli
    {
        global $wpdb;
        try {
            $connection = new \mysqli($wpdb->dbhost, $wpdb->dbuser, $wpdb->dbpassword, $wpdb->dbname);
        } catch (\mysqli_sql_exception $exception) {
            throw new RuntimeException('Could not open the independent Performance Schema observer connection.', 0, $exception);
        }
        if ($connection->connect_errno !== 0) {
            throw new RuntimeException('Could not open the independent Performance Schema observer connection: ' . $connection->connect_error);
        }

        if (!$connection->set_charset('utf8mb4')) {
            throw new RuntimeException('Could not set the observer connection character set: ' . $connection->error);
        }

        return $connection;
    }

    private function makeClinic(int $organizationId, string $prefix): int
    {
        global $wpdb;
        $slug = $prefix . '-' . bin2hex(random_bytes(4));
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $organizationId,
            'Lifecycle test ' . $slug,
            $slug,
            'Asia/Tehran',
            $now,
            $now
        ));

        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $login, string $role = 'subscriber'): int
    {
        $id = self::factory()->user->create(['user_login' => $login, 'role' => $role]);
        self::assertGreaterThan(0, $id);

        return (int) $id;
    }
}
