<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Repository;

use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * Repository فاکتورها + اقلام + اصلاحات (cpms_invoices / cpms_invoice_items /
 * cpms_payment_adjustments) — D12/D15/D17.
 *
 * فقط Data-Access (ADR-0021). مبلغ‌ها DECIMAL(12,2) — محاسبات در Service
 * با integer-cents انجام می‌شود (TP-18).
 */
final class InvoiceRepository
{
    public function __construct(private readonly CpmsDb $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(int $clinic_id, array $row): int
    {
        $row += [
            'clinic_id' => $clinic_id,
            'status' => 'open',
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'total' => 0,
            'currency' => 'IRR',
            'paid_amount' => 0,
            'balance' => 0,
            'void_reason' => null,
            'voided_at' => null,
            'created_at' => $this->db->nowUtcSql(),
            'updated_at' => $this->db->nowUtcSql(),
        ];
        $this->db->insert('cpms_invoices', $row);

        return $this->db->wpdb_last_insert_id();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $data['updated_at'] = $this->db->nowUtcSql();
        $this->db->update('cpms_invoices', $data, ['id' => $id]);
    }

    /** @param array<string, mixed> $data */
    public function update_checked(int $id, array $data): void
    {
        $data['updated_at'] = $this->db->nowUtcSql();
        $updated = $this->db->update('cpms_invoices', $data, ['id' => $id], true);
        if (1 !== $updated) {
            throw new \RuntimeException('Invoice update was not persisted.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_invoices') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForUpdate(int $id): ?array
    {
        return $this->db->fetchRowForUpdate(
            'SELECT * FROM ' . $this->db->table('cpms_invoices') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * فاکتور فعال (open/partial/paid — نه voided) ویزیت — I1/I4:
     * هر ویزیت حداکثر یک فاکتور غیرابطال‌شده.
     *
     * @return array<string, mixed>|null
     */
    public function activeForVisit(int $visitId): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_invoices') .
            " WHERE visit_id = %d AND status != 'voided' ORDER BY id DESC LIMIT 1",
            [$visitId]
        );
    }

    /**
     * بدهی فعال ویزیت برای گارد NOT_SETTLED در Checkout (V14).
     *
     * @return array{balance: float, count: int}
     */
    public function unsettledForVisit(int $visitId): array
    {
        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS n, COALESCE(SUM(balance), 0) AS bal FROM ' . $this->db->table('cpms_invoices') .
            " WHERE visit_id = %d AND status IN ('open', 'partial')",
            [$visitId]
        );

        return ['balance' => (float) ($row['bal'] ?? 0), 'count' => (int) ($row['n'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertItem(int $invoiceId, array $row): void
    {
        $row += [
            'invoice_id' => $invoiceId,
            'service_id' => null,
            'discount' => 0,
        ];
        $this->db->insert('cpms_invoice_items', $row);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function itemsFor(int $invoiceId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_invoice_items') .
            ' WHERE invoice_id = %d ORDER BY id ASC',
            [$invoiceId]
        ) ?: [];
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertAdjustment(array $row): int
    {
        $row += [
            'payment_id' => null,
            'created_at' => $this->db->nowUtcSql(),
        ];
        $this->db->insert('cpms_payment_adjustments', $row);

        return $this->db->wpdb_last_insert_id();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function adjustmentsFor(int $invoiceId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_payment_adjustments') .
            ' WHERE invoice_id = %d ORDER BY id ASC',
            [$invoiceId]
        ) ?: [];
    }

    /**
     * @return array{credit: float, debit: float}
     */
    public function adjustmentTotals(int $invoiceId): array
    {
        $row = $this->db->fetchRow(
            'SELECT' .
            " COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS credit," .
            " COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END), 0) AS debit" .
            ' FROM ' . $this->db->table('cpms_payment_adjustments') .
            ' WHERE invoice_id = %d',
            [$invoiceId]
        );

        return ['credit' => (float) ($row['credit'] ?? 0), 'debit' => (float) ($row['debit'] ?? 0)];
    }

    /**
     * شماره بعدی فاکتور: INV-YYMMDD-NNN — مستقل برای هر Clinic؛
     * قفل ردیف همان Clinic در Service گرفته می‌شود.
     */
    public function nextInvoiceNumber(int $clinicId): string
    {
        $prefix = 'INV-' . gmdate('ymd') . '-';
        $max = $this->db->fetchValue(
            'SELECT MAX(invoice_number) FROM ' . $this->db->table('cpms_invoices') .
            " WHERE clinic_id = %d AND invoice_number LIKE %s",
            [$clinicId, $prefix . '%']
        );

        $seq = 0;
        if (is_string($max) && preg_match('/^INV-\d{6}-(\d{3,})$/', $max, $m) === 1) {
            $seq = (int) $m[1];
        }

        return $prefix . str_pad((string) ($seq + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * فاکتورهای باز یک Clinic صریح (بدهی‌های باز — FR-14.8).
     *
     * @return list<array<string, mixed>>
     */
    public function openInvoices( int $clinicId, int $limit = 100, ?int $only_clinician_id = null ): array // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
    {
        $own    = '';
        $params = [ $clinicId ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
        if ( null !== $only_clinician_id ) {
            $own      = ' AND i.visit_id IN (SELECT ov.id FROM ' . $this->db->table( 'cpms_visits' ) . ' ov WHERE ov.clinician_id = %d)';
            $params[] = $only_clinician_id;
        }
        $params[] = $limit;

        return $this->db->fetchAll(
            'SELECT i.*, p.first_name AS patient_first_name, p.last_name AS patient_last_name, p.mrn AS patient_mrn' .
            ' FROM ' . $this->db->table('cpms_invoices') . ' i' .
            ' JOIN ' . $this->db->table('cpms_patients') . ' p ON p.id = i.patient_id' .
            " WHERE i.clinic_id = %d AND i.status IN ('open', 'partial')" . $own .
            ' ORDER BY i.id DESC LIMIT %d',
            $params
        ) ?: [];
    }

    /** Open invoices are paged after calculating the practice-scoped totals. The date range narrows the listed invoices only; totals ignore it. */
    public function debts( int $clinic, ?int $clinician, array $filter, ?array $clinician_ids = null ): array {
        $sql  = ' FROM ' . $this->db->table( 'cpms_invoices' ) . ' i JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id=i.patient_id AND p.clinic_id=i.clinic_id';
        $sql .= " WHERE i.clinic_id=%d AND i.status IN ('open','partial')";
        $args = array( $clinic );
        if ( null !== $clinician_ids ) {
            if ( array() === $clinician_ids ) {
                $sql .= ' AND 1=0';
            } else {
                $placeholders = implode( ',', array_fill( 0, count( $clinician_ids ), '%d' ) );
                $sql         .= ' AND i.visit_id IN (SELECT id FROM ' . $this->db->table( 'cpms_visits' ) . ' WHERE clinic_id=%d AND clinician_id IN (' . $placeholders . '))';
                $args[]       = $clinic;
                foreach ( $clinician_ids as $clinician_id ) {
                    $args[] = (int) $clinician_id;
                }
            }
        } elseif ( null !== $clinician ) {
            $sql .= ' AND i.visit_id IN (SELECT id FROM ' . $this->db->table( 'cpms_visits' ) . ' WHERE clinic_id=%d AND clinician_id=%d)';
            array_push( $args, $clinic, $clinician );
        }
        if ( ! empty( $filter['patient'] ) ) {
            $sql   .= ' AND p.id=%d';
            $args[] = $filter['patient'];
        }
        if ( ! empty( $filter['exclude_visit'] ) ) {
            $sql   .= ' AND i.visit_id<>%d';
            $args[] = $filter['exclude_visit'];
        }
        if ( '' !== ( $filter['search'] ?? '' ) ) {
            $like = '%' . $this->db->esc_like( $filter['search'] ) . '%';
            $sql .= " AND (CONCAT_WS(' ',p.first_name,p.last_name) LIKE %s OR p.mobile LIKE %s OR p.mrn LIKE %s)";
            array_push( $args, $like, $like, $like );
        }
        $row_sql  = $sql;
        $row_args = $args;
        foreach ( array( 'start', 'end' ) as $key ) {
            if ( empty( $filter[ $key ] ) ) {
                continue;
            }
            $day        = new \DateTimeImmutable( $filter[ $key ], new \DateTimeZone( 'Asia/Tehran' ) );
            $row_sql   .= 'start' === $key ? ' AND i.created_at >= %s' : ' AND i.created_at < %s';
            $day        = 'end' === $key ? $day->modify( '+1 day' ) : $day;
            $row_args[] = $day->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        }
        $stats      = $this->db->fetchRow( 'SELECT COUNT(*) AS invoice_count' . $row_sql, $row_args );
        $total      = $this->db->fetchValue( 'SELECT COALESCE(SUM(i.balance),0)' . $sql, $args );
        $page       = min( max( 1, (int) ( $filter['page'] ?? 1 ) ), max( 1, (int) ceil( (int) $stats['invoice_count'] / 50 ) ) );
        $row_args[] = ( $page - 1 ) * 50;
        $rows       = $this->db->fetchAll( "SELECT i.id,i.patient_id,i.invoice_number,i.balance,i.status,p.mrn,CONCAT_WS(' ',p.first_name,p.last_name) AS patient_name" . $row_sql . ' ORDER BY p.id,i.id DESC LIMIT 50 OFFSET %d', $row_args );
        if ( $rows ) {
            $by_patient = array();
            $ids        = array_values( array_unique( array_map( static fn ( array $r ): int => (int) $r['patient_id'], $rows ) ) );
            $marks      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $t_sql      = 'SELECT i.patient_id, SUM(i.balance) AS patient_total FROM ' . $this->db->table( 'cpms_invoices' ) . ' i WHERE i.clinic_id=%d AND i.status IN (\'open\',\'partial\') AND i.patient_id IN (' . $marks . ')';
            $t_args     = array_merge( array( $clinic ), $ids );
            if ( null !== $clinician_ids ) {
                if ( array() === $clinician_ids ) {
                    $t_sql .= ' AND 1=0';
                } else {
                    $placeholders = implode( ',', array_fill( 0, count( $clinician_ids ), '%d' ) );
                    $t_sql       .= ' AND i.visit_id IN (SELECT ov.id FROM ' . $this->db->table( 'cpms_visits' ) . ' ov WHERE ov.clinic_id=%d AND ov.clinician_id IN (' . $placeholders . '))';
                    $t_args[]     = $clinic;
                    foreach ( $clinician_ids as $clinician_id ) {
                        $t_args[] = (int) $clinician_id;
                    }
                }
            } elseif ( null !== $clinician ) {
                $t_sql .= ' AND i.visit_id IN (SELECT ov.id FROM ' . $this->db->table( 'cpms_visits' ) . ' ov WHERE ov.clinic_id=%d AND ov.clinician_id=%d)';
                array_push( $t_args, $clinic, $clinician );
            }
            if ( ! empty( $filter['exclude_visit'] ) ) {
                $t_sql   .= ' AND i.visit_id<>%d';
                $t_args[] = $filter['exclude_visit'];
            }
            $t_sql .= ' GROUP BY i.patient_id';
            $t_rows = $this->db->fetchAll( $t_sql, $t_args );
            if ( null === $t_rows ) {
                $t_rows = array();
            }
            foreach ( $t_rows as $t ) {
                $by_patient[ (int) $t['patient_id'] ] = (int) $t['patient_total'];
            }
            foreach ( $rows as &$row ) {
                $row['patient_total'] = isset( $by_patient[ (int) $row['patient_id'] ] ) ? $by_patient[ (int) $row['patient_id'] ] : 0;
            }
            unset( $row );
        }
        return array( 'page' => $page, 'invoice_count' => (int) $stats['invoice_count'], 'total' => (int) $total, 'invoices' => $rows );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forVisit(int $visitId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_invoices') .
            ' WHERE visit_id = %d ORDER BY id DESC',
            [$visitId]
        ) ?: [];
    }
}
