<?php

declare(strict_types=1);

use ClinicCore\Infrastructure\Db\CpmsDb;

return [
    'version'     => '2026_12_26_0039',
    'description' => 'Add card-to-card payment method while retaining existing method values',
    'up'          => static function ( CpmsDb $db ): void {
        $table  = $db->table( 'cpms_payments' );
        $column = $db->fetchRow( "SHOW COLUMNS FROM {$table} LIKE 'method'" );
        if ( null === $column ) {
            throw new \RuntimeException( 'Payment method column is missing.' );
        }

        $type          = strtolower( (string) ( $column['Type'] ?? '' ) );
        $previous_type = "enum('cash','card_pos','online','other')";
        $next_type     = "enum('cash','card_pos','online','other','card_to_card')";
        if ( $type === $next_type ) {
            return;
        }
        if ( $type !== $previous_type ) {
            throw new \RuntimeException( 'Payment method enum definition is not recognized.' );
        }

        $db->query(
            "ALTER TABLE {$table} MODIFY COLUMN `method` ENUM('cash','card_pos','online','other','card_to_card') NOT NULL"
        );
    },
    'down'        => static function ( CpmsDb $db ): void {
        $table  = $db->table( 'cpms_payments' );
        $column = $db->fetchRow( "SHOW COLUMNS FROM {$table} LIKE 'method'" );
        if ( null === $column ) {
            throw new \RuntimeException( 'Payment method column is missing.' );
        }

        $type          = strtolower( (string) ( $column['Type'] ?? '' ) );
        $previous_type = "enum('cash','card_pos','online','other')";
        $next_type     = "enum('cash','card_pos','online','other','card_to_card')";
        if ( $type === $previous_type ) {
            return;
        }
        if ( $type !== $next_type ) {
            throw new \RuntimeException( 'Payment method enum definition is not recognized.' );
        }

        $new_method_rows = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM {$table} WHERE `method` = 'card_to_card'"
        );
        if ( $new_method_rows > 0 ) {
            throw new \RuntimeException( 'card_to_card payment rows remain; rollback stopped.' );
        }

        $db->query(
            "ALTER TABLE {$table} MODIFY COLUMN `method` ENUM('cash','card_pos','online','other') NOT NULL"
        );
    },
];
