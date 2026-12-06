<?php

/**
 * Migration 0033 — DB guard: one active hold per (patient, slot).
 *
 * Adds two objects to `{wp_prefix}cpms_slot_holds` and nothing else:
 *   `active_hold` TINYINT UNSIGNED GENERATED ALWAYS AS (IF(`status` = 'active', 1, NULL)) STORED
 *   UNIQUE KEY `u_hold_active` (`active_hold`, `patient_id`, `slot_id`)
 *
 * A UNIQUE index admits repeated NULLs on MySQL 8.0 and MariaDB, so rows whose
 * status is not 'active' carry NULL and stay outside the guard, while two active
 * rows of one patient on one slot collide. Historical rows with patient_id NULL
 * also stay outside it. The column set is the same in either order; the leading
 * generated column is deliberate. MySQL 8.0 FOREIGN KEY Constraints
 * (https://dev.mysql.com/doc/refman/8.0/en/create-table-foreign-keys.html):
 * an index that InnoDB created for a foreign key "might be silently dropped
 * later if you create another index that can be used to enforce the foreign key
 * constraint". `fk_slot_holds_patient` (0022) relies on such an implicit index,
 * so a unique index leading with patient_id could take it over and then block
 * DROP INDEX in down(). Leading with active_hold keeps the FK indexes in place.
 *
 * Syntax sources: MySQL 8.0 CREATE TABLE generated columns
 * (https://dev.mysql.com/doc/refman/8.0/en/create-table-generated-columns.html),
 * MySQL 8.0 CREATE INDEX (https://dev.mysql.com/doc/refman/8.0/en/create-index.html),
 * MariaDB indexes guide
 * (https://mariadb.com/docs/server/mariadb-quickstart-guides/mariadb-indexes-guide).
 *
 * Preflight ahead of the DDL: duplicate active groups refuse the migration with
 * an operator message and change nothing (pattern of 0022 :70-74). Expired rows
 * are closed by the minute job, so the message asks the operator to wait one
 * minute and re-run. The preflight is a read-only count and may be re-run.
 *
 * Idempotent: SHOW COLUMNS / SHOW INDEX decide each step, so a re-run after a
 * partial application finishes the missing object only.
 */

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
    'version'     => '2026_11_20_0033',
    'description' => 'One active hold per patient and slot (generated active_hold + UNIQUE u_hold_active)',
    'up'          => static function ( CpmsDb $db ): void {
        $holds = $db->table( 'cpms_slot_holds' );

        $column = $db->fetchRow( "SHOW COLUMNS FROM {$holds} LIKE 'active_hold'" );
        $index  = $db->fetchRow( "SHOW INDEX FROM {$holds} WHERE Key_name = 'u_hold_active'" );
        if ( $column !== null && $index !== null ) {
            return;
        }

        // Preflight (read-only, no expires_at filter): a group of two or more
        // active rows for one patient on one slot would make the UNIQUE index
        // build fail, so refuse before touching the table.
        $duplicate_groups = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM (
                SELECT patient_id, slot_id FROM {$holds}
                WHERE status = 'active' AND patient_id IS NOT NULL
                GROUP BY patient_id, slot_id HAVING COUNT(*) > 1
            ) AS duplicate_active_groups"
        );
        if ( $duplicate_groups > 0 ) {
            throw new RuntimeException(
                'Migration 0033 aborted: ' . $duplicate_groups . ' (patient_id, slot_id) group(s) in cpms_slot_holds '
                . 'carry more than one active row — the minute job closes expired rows, so wait one minute and re-run; '
                . 'close the remaining duplicate holds manually, then re-run. No data was changed.'
            );
        }

        if ( $column === null ) {
            $db->query(
                "ALTER TABLE {$holds} ADD COLUMN `active_hold` TINYINT UNSIGNED
                GENERATED ALWAYS AS (IF(`status` = 'active', 1, NULL)) STORED"
            );
        }
        if ( $index === null ) {
            $db->query(
                "ALTER TABLE {$holds} ADD UNIQUE KEY `u_hold_active` (`active_hold`, `patient_id`, `slot_id`)"
            );
        }
    },
    'down'        => static function ( CpmsDb $db ): void {
        // Development only — production restores from backup.
        // One statement carries both drops. ALTER TABLE commits implicitly, so
        // two statements could leave the index gone and the column present while
        // rollbackOne() rolls its version-row DELETE back. The MariaDB lane
        // failure cause is UNKNOWN (sanitized diagnostics carry no SQL text);
        // this is engine-neutral hardening, not a diagnosed fix.
        $holds = $db->table( 'cpms_slot_holds' );

        $index  = $db->fetchRow( "SHOW INDEX FROM {$holds} WHERE Key_name = 'u_hold_active'" ) !== null;
        $column = $db->fetchRow( "SHOW COLUMNS FROM {$holds} LIKE 'active_hold'" ) !== null;

        if ( $index && $column ) {
            $db->query( "ALTER TABLE {$holds} DROP INDEX `u_hold_active`, DROP COLUMN `active_hold`" );

            return;
        }
        if ( $index ) {
            $db->query( "ALTER TABLE {$holds} DROP INDEX `u_hold_active`" );
        }
        if ( $column ) {
            $db->query( "ALTER TABLE {$holds} DROP COLUMN `active_hold`" );
        }
    },
];
