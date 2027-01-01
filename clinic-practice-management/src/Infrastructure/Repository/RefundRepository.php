<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Repository;

use ClinicCore\Infrastructure\Db\CpmsDb;
use RuntimeException;

/**
 * Durable refund records for the feature-scoped F1 idempotency protocol.
 *
 * A claim and its response snapshot are completed in the caller's transaction;
 * there is no separately committed pending state.
 */
final class RefundRepository
{
    public function __construct( private readonly CpmsDb $db )
    {
    }

    /** @return array<string, mixed>|null */
    public function find_by_clinic_and_key( int $clinicId, string $key, bool $forUpdate = false ): ?array {
        $sql = 'SELECT * FROM ' . $this->db->table( 'cpms_refunds' )
            . ' WHERE clinic_id = %d AND idempotency_key = %s LIMIT 1';
        if ( $forUpdate ) {
            $sql .= ' FOR UPDATE';
        }
        $rows = $this->db->fetch_all_strict( $sql, [ $clinicId, $key ] );

        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function find_by_id_strict( int $id ): ?array {
        $rows = $this->db->fetch_all_strict(
            'SELECT * FROM ' . $this->db->table( 'cpms_refunds' ) . ' WHERE id = %d LIMIT 1',
            [ $id ]
        );

        return $rows[0] ?? null;
    }

    /**
     * Insert the unique key claim.
     *
     * @param array<string, mixed> $row
     * @return int|false row id, or false only for a positively identified duplicate key
     * @throws RuntimeException for every other failed or ambiguous insert
     */
    public function insert_claim( array $row ): int|false {
        try {
            $inserted = $this->db->insert( 'cpms_refunds', $row );
        } catch ( RuntimeException $exception ) {
            // Strict mode throws from CpmsDb::insert() after wpdb has recorded
            // the error. Classify a positively identified duplicate here; every
            // other failure remains exceptional and can never mean "proceed".
            $inserted = false;
        }
        $error    = (string) $this->db->wpdb()->last_error;
        if ( ! $inserted || '' !== $error ) {
            if ( false !== stripos( $error, 'duplicate entry' ) || 1 === preg_match( '/\b1062\b/', $error ) ) {
                return false;
            }
            throw new RuntimeException( 'Refund idempotency claim failed.' );
        }
        $id = $this->db->wpdb_last_insert_id();
        if ( $id <= 0 ) {
            throw new RuntimeException( 'Refund idempotency claim returned no row id.' );
        }

        return $id;
    }

    /** @param array<string, mixed> $row */
    public function complete_snapshot( int $id, array $row ): void {
        $updated = $this->db->update( 'cpms_refunds', $row, [ 'id' => $id ], true );
        if ( 1 !== $updated ) {
            throw new RuntimeException( 'Refund response snapshot was not persisted.' );
        }
    }
}
