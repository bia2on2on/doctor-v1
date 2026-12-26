<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use RuntimeException;
use WP_UnitTestCase;

final class PaymentMethodsMigrationTest extends WP_UnitTestCase
{
    private const PREVIOUS_ENUM = "enum('cash','card_pos','online','other')";
    private const EXTENDED_ENUM = "enum('cash','card_pos','online','other','card_to_card')";

    public function testMigrationAddsCardToCardWithoutChangingLegacyRowsAndGuardsRollback(): void
    {
        $db = App::db();
        $table = $db->table('cpms_payments');
        $created = $db->query(
            'CREATE TEMPORARY TABLE ' . $table . ' (' .
            '`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,' .
            "`method` ENUM('cash','card_pos','online','other') NOT NULL," .
            '`legacy_payload` VARCHAR(64) NOT NULL,' .
            'PRIMARY KEY (`id`)' .
            ') ENGINE=InnoDB'
        ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name comes from CpmsDb.
        self::assertTrue($created, 'temporary payments table is available for the migration probe');

        try {
            self::assertTrue($db->insert('cpms_payments', ['method' => 'online', 'legacy_payload' => 'online-row']));
            self::assertTrue($db->insert('cpms_payments', ['method' => 'other', 'legacy_payload' => 'other-row']));
            $before = $this->legacyRows($db, $table);
            self::assertCount(2, $before);

            /** @var array{up: callable(CpmsDb): void, down: callable(CpmsDb): void} $migration */
            $migration = require dirname(__DIR__, 2) . '/src/Migrations/2026_12_26_0039_payment_methods.php';
            $migration['up']($db);
            self::assertSame(self::EXTENDED_ENUM, $this->methodEnum($db, $table));
            self::assertSame($before, $this->legacyRows($db, $table), 'adding a new enum member must preserve all legacy row values');

            // Reapplying the forward closure is a no-op for an already extended enum.
            $migration['up']($db);
            self::assertSame(self::EXTENDED_ENUM, $this->methodEnum($db, $table), 'reapplying up keeps the extended enum');
            self::assertSame($before, $this->legacyRows($db, $table));

            self::assertTrue($db->insert('cpms_payments', ['method' => 'card_to_card', 'legacy_payload' => 'new-row']));
            try {
                $migration['down']($db);
                self::fail('rollback must not discard card_to_card rows');
            } catch (RuntimeException $exception) {
                self::assertSame('card_to_card payment rows remain; rollback stopped.', $exception->getMessage());
            }
            self::assertSame(self::EXTENDED_ENUM, $this->methodEnum($db, $table), 'a refused rollback leaves the enum unchanged');
            self::assertSame($before, $this->legacyRows($db, $table));
            self::assertSame(1, (int) $db->fetchValue("SELECT COUNT(*) FROM {$table} WHERE `method` = 'card_to_card'"));

            self::assertSame(1, $db->delete('cpms_payments', ['method' => 'card_to_card']));
            $migration['down']($db);
            self::assertSame(self::PREVIOUS_ENUM, $this->methodEnum($db, $table));
            self::assertSame($before, $this->legacyRows($db, $table), 'rollback also keeps the historical rows unchanged');
        } finally {
            $db->query('DROP TEMPORARY TABLE IF EXISTS ' . $table); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name comes from CpmsDb.
        }
    }

    /** @return list<array{id: int|string, method: string, legacy_payload: string}> */
    private function legacyRows(CpmsDb $db, string $table): array
    {
        $rows = $db->fetchAll(
            "SELECT id, method, legacy_payload FROM {$table} WHERE method IN ('online', 'other') ORDER BY id ASC"
        ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name comes from CpmsDb.

        return array_map(
            static fn (array $row): array => [
                'id' => $row['id'],
                'method' => (string) $row['method'],
                'legacy_payload' => (string) $row['legacy_payload'],
            ],
            $rows
        );
    }

    private function methodEnum(CpmsDb $db, string $table): string
    {
        $column = $db->fetchRow("SHOW COLUMNS FROM {$table} LIKE 'method'"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name comes from CpmsDb.
        self::assertNotNull($column);

        return strtolower((string) ($column['Type'] ?? ''));
    }
}
