<?php

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
    'version'     => '2026_12_26_0041',
    'description' => 'Durable per-clinic refund idempotency and response snapshots (CPMS-20261224-215 F1)',
    'up'          => static function ( CpmsDb $db ): void {
        $table    = $db->table( 'cpms_refunds' );
        $clinics  = $db->table( 'cpms_clinics' );
        $payments = $db->table( 'cpms_payments' );
        $invoices = $db->table( 'cpms_invoices' );
        // F1: a JSON column normalises key order and numeric forms, which
        // breaks exact replay. The raw JSON text is stored unchanged.
        $db->query(
            "CREATE TABLE IF NOT EXISTS {$table} (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `clinic_id` BIGINT UNSIGNED NOT NULL,
            `payment_id` BIGINT UNSIGNED NOT NULL,
            `invoice_id` BIGINT UNSIGNED NOT NULL,
            `idempotency_key` CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `request_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `spec_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            `amount_intent` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            `reason` LONGTEXT NOT NULL,
            `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
            `response_json` LONGTEXT NULL,
            `actor_wp_user_id` BIGINT UNSIGNED NOT NULL,
            `refunded_at` DATETIME(3) NULL,
            `created_at` DATETIME(3) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `u_refund_clinic_key` (`clinic_id`,`idempotency_key`),
            KEY `idx_refund_payment` (`payment_id`,`id`),
            KEY `idx_refund_invoice` (`invoice_id`,`id`),
            CONSTRAINT `fk_refunds_clinic` FOREIGN KEY (`clinic_id`) REFERENCES {$clinics} (`id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_refunds_payment` FOREIGN KEY (`payment_id`) REFERENCES {$payments} (`id`) ON DELETE RESTRICT,
            CONSTRAINT `fk_refunds_invoice` FOREIGN KEY (`invoice_id`) REFERENCES {$invoices} (`id`) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    },
    'down'        => static function ( CpmsDb $db ): void {
        $table  = $db->table( 'cpms_refunds' );
        $exists = $db->fetchValue(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            [ $table ]
        );
        if ( ! is_string( $exists ) || '' === $exists ) {
            return;
        }
        $count = (int) $db->fetchValue( "SELECT COUNT(*) FROM {$table}" );
        if ( $count > 0 ) {
            throw new RuntimeException( 'Refund history exists; rollback stopped.' );
        }
        $db->query( "DROP TABLE IF EXISTS {$table}" );
    },
];
