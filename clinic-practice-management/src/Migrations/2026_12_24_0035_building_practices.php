<?php

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return array(
	'version'     => '2026_12_24_0035',
	'description' => 'Practice totals grants and staff requests',
	'up'          => static function ( CpmsDb $db ): void {
		$managers = $db->table( 'cpms_manager_requests' );
		$db->query(
			"CREATE TABLE IF NOT EXISTS {$managers} (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`clinic_id` BIGINT UNSIGNED NOT NULL,
			`organization_id` BIGINT UNSIGNED NOT NULL,
			`requested_by` BIGINT UNSIGNED NOT NULL,
			`target_user` BIGINT UNSIGNED NOT NULL,
			`requested_at` DATETIME(3) NOT NULL,
			`approved_by` BIGINT UNSIGNED NULL,
			`approved_at` DATETIME(3) NULL,
			PRIMARY KEY (`id`),
			KEY `practice_pending` (`clinic_id`,`organization_id`,`approved_at`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
		);
		$grants   = $db->table( 'cpms_building_totals_grants' );
		$requests = $db->table( 'cpms_building_staff_requests' );
		$db->query(
			"CREATE TABLE IF NOT EXISTS {$grants} (
			`clinic_id` BIGINT UNSIGNED NOT NULL,
			`organization_id` BIGINT UNSIGNED NOT NULL,
			`granted_by` BIGINT UNSIGNED NOT NULL,
			`granted_at` DATETIME(3) NOT NULL,
			`revoked_by` BIGINT UNSIGNED NULL,
			`revoked_at` DATETIME(3) NULL,
			PRIMARY KEY (`clinic_id`,`organization_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
		);
		$db->query(
			"CREATE TABLE IF NOT EXISTS {$requests} (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`clinic_id` BIGINT UNSIGNED NOT NULL,
			`organization_id` BIGINT UNSIGNED NOT NULL,
			`requested_by` BIGINT UNSIGNED NOT NULL,
			`requested_at` DATETIME(3) NOT NULL,
			`full_name` VARCHAR(190) NOT NULL,
			`contact` VARCHAR(190) NOT NULL,
			`requested_role` ENUM('doctor','secretary') NOT NULL,
			`status` ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
			`resolved_by` BIGINT UNSIGNED NULL,
			`resolved_at` DATETIME(3) NULL,
			PRIMARY KEY (`id`),
			KEY `practice_queue` (`clinic_id`,`organization_id`,`status`,`id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
		);
	},
	'down'        => static function ( CpmsDb $db ): void {
		$db->query( 'DROP TABLE IF EXISTS ' . $db->table( 'cpms_manager_requests' ) );
		$db->query( 'DROP TABLE IF EXISTS ' . $db->table( 'cpms_building_staff_requests' ) );
		$db->query( 'DROP TABLE IF EXISTS ' . $db->table( 'cpms_building_totals_grants' ) );
	},
);
