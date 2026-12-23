<?php

/**
 * Migration 0034 — doctor profile photo pointer (`cpms_clinicians.photo_key`).
 *
 * Adds one nullable column and nothing else: `photo_key VARCHAR(190) NULL`.
 * The column holds a STORAGE-RELATIVE key produced by
 * `LocalFileStorage::store()` (`{clinic_id}/{xx}/{32 hex}.{ext}`), not an
 * absolute path and not a file name from a browser upload. The bytes live in
 * the protected clinical storage root shared with medical files, so the folder
 * layout stays `{clinic-files}/{clinic_id}/...`.
 *
 * NULL means "this doctor has no photo": the screens then render the letter
 * circle, and the public read route answers 404. No default value, no backfill.
 *
 * Idempotent: SHOW COLUMNS decides the single additive step, so a re-run after
 * a partial application finds the column and changes nothing.
 *
 * DDL is portable MySQL 8 / MariaDB 10.11 / 11.4 (plain ADD COLUMN, no
 * generated column, no FOREIGN KEY, no default expression).
 */

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
    'version'     => '2026_11_20_0034',
    'description' => 'Doctor profile photo pointer (nullable cpms_clinicians.photo_key)',
    'up'          => static function ( CpmsDb $db ): void {
        $clinicians = $db->table( 'cpms_clinicians' );

        $column = $db->fetchRow( "SHOW COLUMNS FROM {$clinicians} LIKE 'photo_key'" );
        if ( $column !== null ) {
            return;
        }

        $db->query(
            "ALTER TABLE {$clinicians}
            ADD COLUMN `photo_key` VARCHAR(190) NULL DEFAULT NULL"
        );
    },
    'down'        => static function ( CpmsDb $db ): void {
        // Development only — production restores from backup.
        $clinicians = $db->table( 'cpms_clinicians' );

        $column = $db->fetchRow( "SHOW COLUMNS FROM {$clinicians} LIKE 'photo_key'" );
        if ( $column === null ) {
            return;
        }

        $db->query( "ALTER TABLE {$clinicians} DROP COLUMN `photo_key`" );
    },
];
