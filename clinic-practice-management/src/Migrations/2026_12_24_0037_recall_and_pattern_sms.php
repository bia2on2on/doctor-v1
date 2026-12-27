<?php

/**
 * Migration 0037 — patient return reminders (recall) + SMS pattern codes.
 *
 * Adds the `cpms_recalls` table (B1–B4) and one nullable column on
 * `cpms_sms_messages` is NOT added: the recall row itself keeps the pointer to
 * the message it produced, so the SMS archive keeps its existing shape and the
 * phone number column stays visible (box B7 — phone numbers are not hidden in
 * the SMS archive).
 *
 * Why number 0037 (box B8): 0035 and 0036 are taken by other tasks that are in
 * flight in parallel. The runner in `src/Migrations/MigrationRunner.php` sorts
 * file names and applies whatever it finds, so a gap in the numbering is not a
 * problem for THIS runner. What the combine step has to do is written in
 * docs/sms/recall-combine-step.md and repeated in the delivery notes.
 *
 * Idempotent: SHOW TABLES decides the additive step, so a re-run after a
 * partial application finds the table and changes nothing.
 *
 * DDL is portable MySQL 8 / MariaDB 10.11 / 11.4.
 */

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
    'version'     => '2026_12_24_0037',
    'description' => 'Patient return reminder (recall) table for the recall reminder and pattern SMS task',
    'up'          => static function ( CpmsDb $db ): void {
        $recalls = $db->table( 'cpms_recalls' );

        $exists = $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
            [ $recalls ]
        );
        if ( (int) $exists > 0 ) {
            return;
        }

        $patients   = $db->table( 'cpms_patients' );
        $clinicians = $db->table( 'cpms_clinicians' );
        $clinics    = $db->table( 'cpms_clinics' );
        $messages   = $db->table( 'cpms_sms_messages' );
        $appts      = $db->table( 'cpms_appointments' );

        $db->query(
            "CREATE TABLE {$recalls} (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `clinic_id` BIGINT UNSIGNED NOT NULL,
            `patient_id` BIGINT UNSIGNED NOT NULL,
            `clinician_id` BIGINT UNSIGNED NOT NULL,
            `due_date` DATE NOT NULL,
            `due_jalali` VARCHAR(10) NOT NULL,
            `preset_key` VARCHAR(16) NOT NULL DEFAULT 'custom',
            `reason_private` VARCHAR(500) NULL DEFAULT NULL,
            `status` ENUM('waiting','sent','failed','cancelled') NOT NULL DEFAULT 'waiting',
            `remind_offset_days` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            `remind_time` CHAR(5) NOT NULL DEFAULT '10:00',
            `remind_at_utc` DATETIME NULL DEFAULT NULL,
            `sent_at` DATETIME NULL DEFAULT NULL,
            `sms_message_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `last_error` VARCHAR(190) NULL DEFAULT NULL,
            `cancelled_reason` VARCHAR(32) NULL DEFAULT NULL,
            `cancelled_at` DATETIME NULL DEFAULT NULL,
            `cancel_appointment_id` BIGINT UNSIGNED NULL DEFAULT NULL,
            `dedupe_key` CHAR(64) NOT NULL,
            `created_by_wp_user_id` BIGINT UNSIGNED NOT NULL,
            `created_by_role` VARCHAR(32) NOT NULL DEFAULT '',
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_recall_dedupe` (`dedupe_key`),
            KEY `idx_recall_due` (`clinic_id`,`status`,`due_date`),
            KEY `idx_recall_patient` (`clinic_id`,`patient_id`,`clinician_id`,`status`),
            KEY `idx_recall_dispatch` (`status`,`remind_at_utc`),
            CONSTRAINT `fk_recall_clinic` FOREIGN KEY (`clinic_id`) REFERENCES {$clinics} (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_recall_patient` FOREIGN KEY (`patient_id`) REFERENCES {$patients} (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_recall_clinician` FOREIGN KEY (`clinician_id`) REFERENCES {$clinicians} (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_recall_sms` FOREIGN KEY (`sms_message_id`) REFERENCES {$messages} (`id`) ON DELETE SET NULL,
            CONSTRAINT `fk_recall_appt` FOREIGN KEY (`cancel_appointment_id`) REFERENCES {$appts} (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },
    'down'        => static function ( CpmsDb $db ): void {
        // Development only — production restores from backup.
        $recalls = $db->table( 'cpms_recalls' );
        $db->query( "DROP TABLE IF EXISTS {$recalls}" );
    },
];
