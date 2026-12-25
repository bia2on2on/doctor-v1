<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Repository;

use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * Repository نسخه (Prescription) + آیتم‌ها — ADR-0021.
 *
 * جداول: `cpms_prescriptions` (status: draft/finalized/voided) +
 * `cpms_prescription_items` (CASCADE به نسخه).
 *
 * شماره نسخه (FR-11.1): `RX-NNNNNN` یکتا در کلینیک — توسط Service با
 * شمارنده Settings-محور تولید و اینجا فقط یکتایی DB (u_rx_number) پشتیبان است.
 */
final class PrescriptionRepository
{
    public function __construct(private readonly CpmsDb $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(int $clinic_id, array $row): int
    {
        $now = $this->db->nowUtcSql();
        $row += [
            // ADR-0003 — هر ردیف Clinic خودش را دارد (پارامتر صریح — C6)؛
            // بدون این، ستون NOT NULL بدون Default مقدار ضمنی 0 می‌گرفت و
            // فیلترهای clinic_id (مثل E18) ردیف را گم می‌کردند.
            'clinic_id' => $clinic_id,
            'status' => 'draft',
            'is_patient_visible' => 1,
            'void_reason' => null,
            'correction_of_prescription_id' => null,
            'finalized_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->db->insert('cpms_prescriptions', $row);

        return $this->db->wpdb_last_insert_id();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $data['updated_at'] = $this->db->nowUtcSql();
        $this->db->update('cpms_prescriptions', $data, ['id' => $id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_prescriptions') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * انتخاب/قفل **در داخل مرز Clinic** — C6‑F (Class A repair): predicate
     * tenant داخل خودِ SQL است (نه فیلتر PHP پس از بارگذاری ردیف Clinic دیگر)،
     * قابل ایندکس از طریق PRIMARY (`id`) و مانع هرگونه جهش بین‌کلینیکی.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdateForClinic(int $id, int $clinicId): ?array
    {
        return $this->db->fetchRowForUpdate(
            'SELECT * FROM ' . $this->db->table('cpms_prescriptions') . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [$id, $clinicId]
        );
    }

    /**
     * به‌روزرسانی با شرط Clinic در WHERE — لایهٔ دوم دفاع (اگر Query Layer
     * تغییر کند، جهش همچنان در مرزِ درست مهار می‌شود).
     */
    public function updateForClinic(int $clinicId, int $id, array $data): int
    {
        $data['updated_at'] = $this->db->nowUtcSql();

        return $this->db->update('cpms_prescriptions', $data, ['id' => $id, 'clinic_id' => $clinicId]);
    }

    /**
     * Row Lock — نهایی‌سازی/ابطال Race-safe.
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(int $id): ?array
    {
        return $this->db->fetchRowForUpdate(
            'SELECT * FROM ' . $this->db->table('cpms_prescriptions') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insertItem(int $prescriptionId, array $row): void
    {
        $row += [
            'prescription_id' => $prescriptionId,
            'drug_ref_id' => null,
            'brand_name' => null,
            'strength' => null,
            'form' => 'tablet',
            'dose' => null,
            'frequency' => null,
            'route' => 'oral',
            'duration_days' => null,
            'instructions' => null,
            'source' => 'manual',
            'ocr_job_id' => null,
            'sort_order' => 0,
            'created_at' => $this->db->nowUtcSql(),
        ];
        $this->db->insert('cpms_prescription_items', $row);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function itemsFor(int $prescriptionId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_prescription_items') .
            ' WHERE prescription_id = %d ORDER BY sort_order ASC, id ASC',
            [$prescriptionId]
        ) ?: [];
    }

    /**
     * نسخه‌های یک ویزیت — E7 (پزشک همه را می‌بیند).
     *
     * @return list<array<string, mixed>>
     */
    public function forVisit(int $visitId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_prescriptions') .
            ' WHERE visit_id = %d ORDER BY id DESC',
            [$visitId]
        ) ?: [];
    }

    /**
     * نسخه‌های بیمار — نمای patient-visible فقط lifecycle نهایی و دارای
     * `finalized_at` را در خود SQL برمی‌گرداند (C7/FR-11.6). Draft و voided
     * حتی با visibility قدیمیِ ۱، فقط در تاریخچهٔ حرفه‌ای باقی می‌مانند.
     *
     * @return list<array<string, mixed>>
     */
    public function forPatient(int $patientId, ?bool $onlyPatientVisible, int $limit = 100): array
    {
        $where = 'patient_id = %d';
        $params = [$patientId];
        if ($onlyPatientVisible !== null) {
            $where .= ' AND is_patient_visible = %d';
            $params[] = $onlyPatientVisible ? 1 : 0;
        }
        if ( true === $onlyPatientVisible ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing public method parameter is retained.
            // Patient surfaces expose active prescriptions only. A voided row
            // remains durable clinical history for staff, even when its legacy
            // visibility flag is still set, and must never reach the patient.
            $where .= " AND status = 'finalized' AND finalized_at IS NOT NULL";
        }
        $params[] = $limit;

        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_prescriptions') .
            ' WHERE ' . $where . ' ORDER BY id DESC LIMIT %d',
            $params
        ) ?: [];
    }

    /**
     * Phase 13 Slice 2 — bounded Doctor Portal finalized-prescription history.
     *
     * ONE bounded statement (no N+1 enrichment, no unbounded read). Every row
     * returned is proven by persisted relationships only:
     *   - prescription belongs to its Visit (`rx.visit_id = v.id`);
     *   - Visit belongs to the trusted Clinic AND the prescription carries the
     *     same durable Clinic;
     *   - Visit belongs to the CURRENT trusted Location (resolved by the
     *     established strict 0/1/N policy before this call);
     *   - Visit patient == prescription patient (and the patient row belongs
     *     to the same Clinic);
     *   - Visit clinician == prescription clinician == the server-derived
     *     current doctor;
     *   - lifecycle is exactly `finalized` with a persisted `finalized_at`
     *     (drafts and voided/ineligible states are excluded) and at least one
     *     structured item exists, i.e. the row is eligible for the delivered
     *     Phase 13 Slice 1 structured print flow.
     * Deterministic order: newest finalized first with a stable id tie-break.
     * The caller passes limit+1 to derive `has_more` (established convention).
     *
     * @return list<array<string, mixed>>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Repository-wide established camelCase method naming.
    public function finalizedPortalHistory(
        int $clinic_id,
        int $location_id,
        int $clinician_id,
        int $limit
    ): array {
        $rows = $this->db->fetchAll(
            'SELECT rx.id AS prescription_id, rx.visit_id AS visit_id,' .
            ' rx.prescription_number AS prescription_number, rx.finalized_at AS finalized_at,' .
            ' p.first_name AS patient_first_name, p.last_name AS patient_last_name' .
            ' FROM ' . $this->db->table( 'cpms_prescriptions' ) . ' rx' .
            ' INNER JOIN ' . $this->db->table( 'cpms_visits' ) . ' v ON v.id = rx.visit_id' .
            ' INNER JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id = rx.patient_id' .
            ' WHERE rx.clinic_id = %d AND rx.clinician_id = %d' .
            " AND rx.status = 'finalized' AND rx.finalized_at IS NOT NULL" .
            ' AND v.clinic_id = %d AND v.location_id = %d AND v.clinician_id = %d' .
            ' AND v.patient_id = rx.patient_id AND p.clinic_id = rx.clinic_id' .
            ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_prescription_items' ) .
            ' i WHERE i.prescription_id = rx.id)' .
            ' ORDER BY rx.finalized_at DESC, rx.id DESC LIMIT %d',
            [ $clinic_id, $clinician_id, $clinic_id, $location_id, $clinician_id, $limit ]
        );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * شماره بعدی نسخه (RX-NNNNNN) — از MAX فعلی + 1 (داخل Transaction فراخوانی شود).
     */
    public function nextPrescriptionNumber(): string
    {
        $max = $this->db->fetchValue(
            'SELECT MAX(CAST(SUBSTRING_INDEX(prescription_number, %s, -1) AS UNSIGNED)) FROM ' .
            $this->db->table('cpms_prescriptions'),
            ['-']
        );

        return sprintf('RX-%06d', (int) $max + 1);
    }

    /**
     * جستجوی نسخه بر اساس دارو (E18) — نام ژنریک/برند.
     *
     * @return list<array<string, mixed>>
     */
    public function searchByDrug( int $clinicId, string $q, string $from, string $to, int $limit = 25, ?int $only_clinician_id = null ): array // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
    {
        $like = '%' . $this->db->esc_like( $q ) . '%';

        $own    = '';
        $params = [ $clinicId, $like, $like, $from . ' 00:00:00', $to . ' 23:59:59.999' ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
        if ( null !== $only_clinician_id ) {
            $own      = ' AND rx.clinician_id = %d';
            $params[] = $only_clinician_id;
        }
        $params[] = $limit;

        return $this->db->fetchAll(
            'SELECT DISTINCT rx.* FROM ' . $this->db->table('cpms_prescriptions') . ' rx' .
            ' JOIN ' . $this->db->table('cpms_prescription_items') . ' i ON i.prescription_id = rx.id' .
            ' WHERE rx.clinic_id = %d AND (i.generic_name LIKE %s OR i.brand_name LIKE %s)' .
            ' AND rx.created_at >= %s AND rx.created_at < %s' . $own .
            ' ORDER BY rx.id DESC LIMIT %d',
            $params
        ) ?: [];
    }
}
