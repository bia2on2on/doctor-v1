<?php

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return array(
	'version'     => '2026_12_26_0040',
	'description' => 'Per-doctor building-manager finance read consent (CPMS-20261224-167)',
	'up'          => static function ( CpmsDb $db ): void {
		$table = $db->table( 'cpms_building_finance_consents' );
		$db->query(
			"CREATE TABLE IF NOT EXISTS {$table} (
			`clinician_id` BIGINT UNSIGNED NOT NULL,
			`clinic_id` BIGINT UNSIGNED NOT NULL,
			`organization_id` BIGINT UNSIGNED NOT NULL,
			`granted_by` BIGINT UNSIGNED NOT NULL,
			`granted_at` DATETIME(3) NOT NULL,
			`revoked_by` BIGINT UNSIGNED NULL,
			`revoked_at` DATETIME(3) NULL,
			PRIMARY KEY (`clinician_id`),
			KEY `idx_bfc_clinic` (`clinic_id`,`organization_id`),
			CONSTRAINT `fk_bfc_clinician` FOREIGN KEY (`clinician_id`) REFERENCES " . $db->table( 'cpms_clinicians' ) . ' (`id`) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
		);
	},
	'down'        => static function ( CpmsDb $db ): void {
		$db->query( 'DROP TABLE IF EXISTS ' . $db->table( 'cpms_building_finance_consents' ) );
	},
);
