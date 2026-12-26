<?php

/**
 * Migration 0038 — clinic-wide holiday calendar (CPMS-20261224-059, box F).
 *
 * The audit (CPMS-20261224-048, item S6) found one per-clinician day exception
 * «تعطیل رسمی» and no clinic-wide holiday setting. This adds the missing table:
 * one row per closed date per Clinic, with a Persian title, an optional note and
 * the user who recorded it.
 *
 * Booking reads this table and refuses a date that appears in it. Appointments
 * that already exist on a closed date are NOT touched by this migration and are
 * not cancelled when a holiday is added — the screen lists them beside a warning
 * and the practice manager decides.
 *
 * Why number 0038 (box F): 0035 and 0036 are taken by other tasks in flight and
 * 0037 belongs to CPMS-20261224-052. The runner in
 * src/Migrations/MigrationRunner.php sorts file names and applies what it finds,
 * so the gap needs no change in THIS runner.
 *
 * Idempotent: SHOW TABLES decides the additive step, so a re-run after a partial
 * application finds the table and changes nothing.
 *
 * DDL is portable MySQL 8 / MariaDB 10.11 / 11.4.
 */

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
	'version'     => '2026_12_25_0038',
	'description' => 'Clinic-wide holiday calendar for CPMS-20261224-059 (box F)',
	'up'          => static function ( CpmsDb $db ): void {
		$holidays = $db->table( 'cpms_clinic_holidays' );

		$exists = $db->fetchValue(
			'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
			[ $holidays ]
		);
		if ( (int) $exists > 0 ) {
			return;
		}

		$clinics = $db->table( 'cpms_clinics' );

		$db->query(
			'CREATE TABLE IF NOT EXISTS ' . $holidays . ' (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `clinic_id` BIGINT UNSIGNED NOT NULL,
            `holiday_date` DATE NOT NULL,
            `title` VARCHAR(160) NOT NULL,
            `note` VARCHAR(500) NULL,
            `created_by_wp_user_id` BIGINT UNSIGNED NULL,
            `created_at` DATETIME(3) NOT NULL,
            `updated_at` DATETIME(3) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `u_holiday` (`clinic_id`,`holiday_date`),
            KEY `idx_holidays_date` (`clinic_id`,`holiday_date`),
            CONSTRAINT `fk_holiday_clinic` FOREIGN KEY (`clinic_id`) REFERENCES ' . $clinics . ' (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;'
		);
	},

	/**
	 * CPMS-20261224-065 (part C) — the inverse of the additive step above.
	 *
	 * This migration shipped without a `down()`, which left
	 * `MigrationRunner::rollbackOne()` throwing "Migration 2026_12_25_0038 has no
	 * down()" as soon as 0038 became the schema head — and it is the head on the
	 * combined tree, where 0035 and 0037 both do define one. Two integration tests
	 * (MigrationTest::testUpgradePathFromLegacyIdempotencyState and
	 * testPreflightAbortsOnDuplicateIdempotencyScope) were red for that reason. The
	 * forward behaviour of this migration is unchanged; the rollback now drops the
	 * one table it created, in the same idempotent form the up() uses.
	 */
	'down'        => static function ( CpmsDb $db ): void {
		$db->query( 'DROP TABLE IF EXISTS ' . $db->table( 'cpms_clinic_holidays' ) );
	},
];
