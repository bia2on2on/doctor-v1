<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinical;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\ClinicalNoteRepository;
use ClinicCore\Infrastructure\Repository\FollowUpRepository;
use ClinicCore\Infrastructure\Repository\MedicalFileRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\PrescriptionRepository;
use ClinicCore\Infrastructure\Repository\RecommendationRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use ClinicCore\Settings\SettingsFactory;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Validators\NationalIdValidator;

/**
 * سرویس بالینی (F5) — فضای کار ویزیت پزشک + نمای بیمار.
 *
 * Scope (API Contract E7–E15 + C5–C7):
 *  - E7  پرونده کامل ویزیت (cpms_medical_read — فقط پزشک)
 *  - E8/E9 یادداشت بالینی + Correction با نسخه‌بندی append-only (FR-8.5)
 *  - E10/E11 نسخه دارویی (Draft → Finalize) + Void سرویسی
 *  - E12 توصیه‌ها، E13 Follow-up
 *  - E14 پایان ویزیت با Validation (FR-8.7 — پیش‌فرض Chief Complaint)
 *  - E15 Reopen (FR-8.8 — مجوز بالا + دلیل + Audit)
 *  - C5/C6/C7 نمای بیمار: فقط فیلدهای patient_visible
 *
 * تضمین‌های امنیتی:
 *  - **FR-8.4/TP-08:** هر خواندن یادداشت با فیلتر Visibility در سطح Query
 *    (Repository) — doctor_private هرگز به Secretary/Patient برنمی‌گرداند.
 *  - **P-8:** Ownership بیمار علاوه بر Capability (C5–C7 فقط رکوردهای خودش).
 *  - ماتریس 4.3: نسخه‌نویسی فقط روی «ویزیت خودش» (clinician متصل به کاربر).
 *  - Audit برای هر عمل بالینی + مشاهده پرونده (FR-21.1) — بدون متن کامل PHI
 *    در Audit (ارجاع به نسخه‌ها در cpms_clinical_note_versions).
 */
final class ClinicalService
{
    private const NOTE_CATEGORIES = [
        'chief_complaint', 'history', 'examination', 'diagnosis',
        'clinical_note', 'recommendation_text', 'private_note', 'other',
    ];

    private const RX_FORMS = ['tablet', 'capsule', 'syrup', 'injection', 'ointment', 'drops', 'inhaler', 'other'];
    private const RX_ROUTES = ['oral', 'iv', 'im', 'sc', 'topical', 'inhaled', 'other'];
    private const REC_TYPES = ['diet', 'rest', 'activity', 'care', 'lab', 'followup', 'other'];

    public function __construct(
        private readonly CpmsDb $db,
        private readonly VisitRepository $visits,
        private readonly VisitService $visitService,
        private readonly ClinicalNoteRepository $notes,
        private readonly PrescriptionRepository $prescriptions,
        private readonly RecommendationRepository $recommendations,
        private readonly FollowUpRepository $followUps,
        private readonly SettingsFactory $settingsFactory,
        private readonly AuditLogger $audit,
        private readonly PatientRepository $patients,
        private readonly MedicalFileRepository $files
    ) {
    }

    // ================= E7 — پرونده کامل ویزیت (پزشک) =================

    /**
     * @return array<string, mixed>
     */
    public function record( int $actor_user_id, int $visit_id, ?int $requested_location_id = null ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::MEDICAL_READ, 'record' );

        $visit = $this->requireVisit( $visit_id );
        // C6-F: پروندهٔ کامل ویزیت هم Tenant-aware — ویزیت باید داخل Clinicِ
        // context مجاز باشد (context = Scope صریحِ درخواست یا «تنها Clinic»؛
        // مبهَم ⇒ 400 CLINIC_SCOPE_REQUIRED). رد ⇒ همان 404 امنِ «یافت نشد».
        $this->assertVisitInActiveClinic($visit);
        // Phase 3 Slice 5 — پروندهٔ بالینی فقط با عضویت فعال + مجوز
        // `cpms_medical_read` روی **همان** Clinicِ پایدارِ ویزیت.
        $this->authorizeScoped(
            $actor_user_id,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::MEDICAL_READ,
            'visit',
            $visit_id,
            (int) $visit['patient_id']
        );
        // A selector is a consistency hint, never authority. Omitting it must
        // not bypass a location-restricted membership; clinic-wide memberships
        // intentionally retain shared care across their own Clinic Locations.
        $visit_location_id = (int) ( $visit['location_id'] ?? 0 );
        if ( ( $requested_location_id !== null && $requested_location_id !== $visit_location_id ) || $visit_location_id <= 0 ) {
            $this->auditAndThrow( $actor_user_id, 'visit', $visit_id, (int) $visit['patient_id'], 'پرونده یافت نشد' );
        }
        $memberships = new MembershipRepository( $this->db );
        $membership  = $memberships->find_active( (int) $visit['clinic_id'], $actor_user_id );
        if ( $membership !== null && (string) ( $membership['scope_mode'] ?? '' ) === 'location'
            && ! in_array( $visit_location_id, $memberships->location_ids_for( (int) $membership['id'] ), true ) ) {
            $this->auditAndThrow( $actor_user_id, 'visit', $visit_id, (int) $visit['patient_id'], 'پرونده یافت نشد' );
        }

        $patient = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_patients') . ' WHERE id = %d LIMIT 1',
            [(int) $visit['patient_id']]
        );
        if ($patient === null || (int) $patient['clinic_id'] !== (int) $visit['clinic_id']) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404);
        }

        $this->require_own_record( $actor_user_id, $visit );
        $own_limit  = App::doctor_patient_scope()->clinician_limit( $actor_user_id, (int) $visit['clinic_id'] );
        $pastVisits = $this->db->fetchAll(
            'SELECT v.id, v.visit_date, v.status, v.source, v.clinician_id, c.full_name AS clinician_name' .
            ' FROM ' . $this->db->table('cpms_visits') . ' v' .
            ' LEFT JOIN ' . $this->db->table('cpms_clinicians') . ' c ON c.id = v.clinician_id' .
            ' WHERE v.patient_id = %d AND v.clinic_id = %d' . ( null === $own_limit ? '' : ' AND v.clinician_id = %d' ) . ' ORDER BY v.visit_date DESC, v.id DESC LIMIT 50',
            null === $own_limit ? [ (int) $visit['patient_id'], (int) $visit['clinic_id'] ] : [ (int) $visit['patient_id'], (int) $visit['clinic_id'], $own_limit ]
        ) ?: [];

        /*
         * Phase 1B B-01/B-02 — private-note disclosure boundary.
         * SRS A-5 + ADR-0027 §5 + ADR-0026 D-7: being a doctor in the same Clinic is
         * NOT a shared-care policy. The shared clinical record stays readable with
         * `cpms_medical_read`; `doctor_private` notes are returned only to the Visit's
         * persisted clinician holding the separate private-note permission (global
         * capability AND the Clinic-scoped permission). No inter-doctor sharing policy
         * is approved today, so nothing broader is invented here.
         */
        $can_read_private_notes = $this->can_read_private_notes( $actor_user_id, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

        // Query-level visibility filter (FR-8.4 / P-6) — never a post-read PHP filter.
        $note_visibility = $can_read_private_notes ? null : [ 'patient_visible' ];

        $rxRows = $this->prescriptions->forVisit( $visit_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy local.
        $rxList = [];
        foreach ($rxRows as $rx) {
            $rxList[] = $this->presentPrescription($rx, $this->prescriptions->itemsFor((int) $rx['id']));
        }

        $this->audit->log(
            'MEDICAL_RECORD_VIEWED',
            $this->actor( $actor_user_id, 'doctor' ),
            'visit',
            $visit_id,
            (int) $visit['patient_id'],
            null,
            null,
            [ 'via' => 'record_endpoint' ],
            (int) $visit['clinic_id']
        );

        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        $visit_files = $this->visit_owned_files(
            $this->files->forVisit( $visit_id ),
            $visit,
            $actor_user_id
        );
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

        // Location IANA timezone is the operational truth for datetime
        // presentation (same resolver already used by presentPrescription()).
        $location_tz     = $this->resolve_location_timezone( [ 'visit_id' => $visit_id ] );
        $presented_notes = array_map(
            function ( array $note ) use ( $location_tz ): array {
                $presented                      = $this->presentNote( $note );
                $presented['created_at_jalali'] = $this->format_utc_to_jalali( (string) ( $note['created_at'] ?? '' ), $location_tz );
                return $presented;
            },
            $this->notes->forVisit( $visit_id, $note_visibility )
        );

        $record = [
            'visit' => [
                'id' => (int) $visit['id'],
                'status' => (string) $visit['status'],
                'source' => (string) $visit['source'],
                'visit_date' => (string) $visit['visit_date'],
                // Persian/Jalali presentation of the SAME Location-local visit
                // date. Storage/comparisons stay Gregorian (Owner B).
                'jalali_date'               => Jalali::formatYmd( (string) $visit['visit_date'] ),
                'clinician_id' => (int) $visit['clinician_id'],
                'appointment_id' => $visit['appointment_id'] !== null ? (int) $visit['appointment_id'] : null,
                'consultation_started_at' => $visit['consultation_started_at'],
                'consultation_completed_at' => $visit['consultation_completed_at'],
            ],
            'patient' => $this->patientMedicalView($patient),
            'notes'           => $presented_notes,
            'prescriptions' => $rxList,
            'recommendations' => array_map( [ $this, 'presentRecommendation' ], $this->recommendations->forVisit( $visit_id ) ),
            'follow_ups' => array_map( [ $this, 'presentFollowUp' ], $this->followUps->forVisit( $visit_id ) ), // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy alignment/property.
            // E7: patient_visible stays Visit/Clinic-scoped; doctor_private also requires
            // the Visit-owner file authority.
            'files'           => array_map(
                static fn ( array $f ): array => [
                    'id'                     => (int) $f['id'],
                    'original_filename'      => (string) $f['original_filename'],
                    'category'               => (string) $f['category'],
                    'visibility'             => (string) $f['visibility'],
                    'mime_type'              => (string) $f['mime_type'],
                    'file_size'              => (int) $f['file_size'],
                    'uploaded_by_wp_user_id' => (int) $f['uploaded_by_wp_user_id'],
                    'created_at'             => (string) $f['created_at'],
                ],
                $visit_files
            ),
            'past_visits' => array_map(static fn (array $v): array => [
                'id' => (int) $v['id'],
                'visit_date' => (string) $v['visit_date'],
                'status' => (string) $v['status'],
                'source' => (string) $v['source'],
                'clinician_name' => $v['clinician_name'],
            ], $pastVisits),
        ];

        $record['presentation'] = $this->record_date_presentation( $record, $location_tz );
        return $record;
    }

    // ================= E8/E9 — یادداشت‌ها + نسخه‌بندی =================

    /**
     * E8 — ثبت یادداشت (FR-8.2/FR-8.3).
     *
     * @param array<string, mixed> $input {category, visibility, content_text, change_reason?}
     * @return array<string, mixed>
     */
    public function addNote(int $actorUserId, int $visitId, array $input): array
    {
        $visit = $this->require_visit_for_write( $visitId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
        /*
         * Phase 1B B-02 — trusted Clinic boundary BEFORE permission checks and
         * before any mutation: membership in Clinic B never authorizes using
         * Clinic A's active context to write into Clinic B. Denial reuses the
         * existing non-enumerating `CLINIC_NOT_FOUND` and writes nothing.
         * A doctor may note their own Visit; see require_own_record() below.
         */
        $this->assertVisitInActiveClinic( $visit );
        $this->requireRole( $actorUserId, 'doctor', 'ثبت یادداشت بالینی' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
        $this->require_own_record( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

        $category = (string) ($input['category'] ?? '');
        $visibility = (string) ($input['visibility'] ?? 'patient_visible');
        $content = trim((string) ($input['content_text'] ?? ''));

        if (!in_array($category, self::NOTE_CATEGORIES, true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'دسته‌بندی یادداشت نامعتبر است', 422, ['category' => $category]);
        }
        if (!in_array($visibility, ['patient_visible', 'doctor_private'], true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'سطح دسترسی یادداشت نامعتبر است', 422, ['visibility' => $visibility]);
        }
        if ($content === '') {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'متن یادداشت خالی است', 422);
        }
        if (mb_strlen($content) > 65535) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'متن یادداشت بیش از حد مجاز است', 422);
        }

        // P-6/ماتریس: doctor_private فقط با Capability مجزا (PRIVATE_NOTE_CREATE)
        if ($category === 'private_note' && $visibility !== 'doctor_private') {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'یادداشت خصوصی پزشک باید doctor_private باشد', 422);
        }
        // Phase 3 Slice 5 — همان مجوزِ معنایِ شاخه (خصوصی/عمومی)، اما
        // Clinic-scoped و روی Clinicِ پایدارِ ویزیت — پیش از درجِ ردیف.
        if ($visibility === 'doctor_private') {
            $this->requireCap($actorUserId, RolesAndCapabilities::PRIVATE_NOTE_CREATE, 'private_note');
            $this->authorizeScoped(
                $actorUserId,
                (int) $visit['clinic_id'],
                RolesAndCapabilities::PRIVATE_NOTE_CREATE,
                'visit',
                $visitId,
                (int) $visit['patient_id']
            );
        } else {
            $this->requireCap($actorUserId, RolesAndCapabilities::NOTE_CREATE, 'note');
            $this->authorizeScoped(
                $actorUserId,
                (int) $visit['clinic_id'],
                RolesAndCapabilities::NOTE_CREATE,
                'visit',
                $visitId,
                (int) $visit['patient_id']
            );
        }

        // D6 audit atomicity: note row and its mandatory NOTE_CREATED audit
        // share one boundary; a failed audit rolls the insert back.
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        $note_id = $this->db->transactional(
            function () use ( $visit, $visit_id, $actor_user_id, $category, $visibility, $content ): int {
                $note_id = $this->notes->insert(
                    (int) $visit['clinic_id'],
                    [
                        'visit_id'              => $visit_id,
                        'patient_id'            => (int) $visit['patient_id'],
                        'clinician_id'          => (int) $visit['clinician_id'],
                        'category'              => $category,
                        'visibility'            => $visibility,
                        'content_text'          => $content,
                        'version'               => 1,
                        'created_by_wp_user_id' => $actor_user_id,
                        'updated_by_wp_user_id' => $actor_user_id,
                    ]
                );

                $this->audit->log(
                    'NOTE_CREATED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'note',
                    $note_id,
                    (int) $visit['patient_id'],
                    null,
                    [ 'version' => 1, 'category' => $category, 'visibility' => $visibility, 'content_length' => mb_strlen( $content ) ],
                    [ 'visit_id' => $visit_id ],
                    (int) $visit['clinic_id']
                );

                return $note_id;
            }
        );

        return $this->presentNote( $this->notes->find( $note_id ) ?? [ 'id' => $note_id ] );
    }

    /**
     * E9 — Correction یادداشت: نسخه جدید + حفظ Snapshot قبلی (FR-8.5/FR-22.2).
     *
     * هرگز محتوای قبلی overwrite نمی‌شود: قبل از هر تغییر، Snapshot در
     * cpms_clinical_note_versions (append-only، K-6) ثبت می‌شود.
     *
     * @param array<string, mixed> $input {content_text, change_reason}
     * @return array<string, mixed>
     */
    public function updateNote(int $actorUserId, int $noteId, array $input): array
    {
        $this->requireRole($actorUserId, 'doctor', 'ویرایش یادداشت بالینی');

        $content = trim((string) ($input['content_text'] ?? ''));
        $reason = trim((string) ($input['change_reason'] ?? ''));
        if ($content === '') {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'متن یادداشت خالی است', 422);
        }
        if ($reason === '') {
            // FR-8.5/FR-22.2 — Correction پزشکی: دلیل الزامی
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'دلیل اصلاح (change_reason) الزامی است', 422);
        }

        // ماتریس 4.3 — ویرایش یادداشت: «خودش» (پزشک نویسنده). بررسی‌های رد و Capability
        // عمداً خارج از تراکنش انجام می‌شوند تا Audit تلاش غیرمجاز (FR-21.1/P-7)
        // با Rollback تراکنش از بین نرود. created_by ستون تغییرناپذیر است و pre-check
        // race-safe است؛ داخل تراکنش دوباره با قفل FOR UPDATE اعتبارسنجی می‌شود.
        $existing = $this->notes->find($noteId);
        if ($existing === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'یادداشت یافت نشد', 404);
        }
        $visit = $this->requireVisit( (int) $existing['visit_id'] );
        $this->assert_note_visit_in_active_clinic( $visit );
        $this->assert_visit_writable( $visit );
        if ((int) $existing['is_archived'] === 1) {
            throw ClinicalException::of('CLINIC_POLICY_VIOLATION', 'یادداشت آرشیو شده قابل ویرایش نیست', 409);
        }
        if ((int) $existing['created_by_wp_user_id'] !== $actorUserId) {
            $this->auditAndThrow(
                $actorUserId,
                'note',
                $noteId,
                (int) $existing['patient_id'],
                'یادداشت به این پزشک تعلق ندارد (ماتریس 4.3 — ویرایش فقط توسط نویسنده)'
            );
        }
        $this->require_own_record( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

        // Capability متناسب با Visibility (P-6)
        // Phase 3 Slice 5 — ویرایش هم با مجوز Clinic-scoped روی Clinicِ
        // **ردیفِ پایدارِ یادداشت** (نه request) — پیش از تراکنش و Snapshot.
        if ((string) $existing['visibility'] === 'doctor_private') {
            $this->requireCap($actorUserId, RolesAndCapabilities::PRIVATE_NOTE_UPDATE, 'private_note');
            $this->authorizeScoped(
                $actorUserId,
                (int) $existing['clinic_id'],
                RolesAndCapabilities::PRIVATE_NOTE_UPDATE,
                'note',
                $noteId,
                (int) $existing['patient_id']
            );
        } else {
            $this->requireCap($actorUserId, RolesAndCapabilities::NOTE_UPDATE, 'note');
            $this->authorizeScoped(
                $actorUserId,
                (int) $existing['clinic_id'],
                RolesAndCapabilities::NOTE_UPDATE,
                'note',
                $noteId,
                (int) $existing['patient_id']
            );
        }

        $note = $this->db->transactional(function () use ($actorUserId, $noteId, $content, $reason): array {
            $note = $this->notes->findForUpdate($noteId);
            if ($note === null) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'یادداشت یافت نشد', 404);
            }
            $note_visit = $this->requireVisit( (int) $note['visit_id'] );
            $this->assert_note_visit_in_active_clinic( $note_visit );
            if ((int) $note['is_archived'] === 1) {
                throw ClinicalException::of('CLINIC_POLICY_VIOLATION', 'یادداشت آرشیو شده قابل ویرایش نیست', 409);
            }

            // 1) Snapshot نسخه فعلی — append-only، قبل از هر تغییر
            $this->notes->insertVersion($noteId, [
                'version' => (int) $note['version'],
                'content_snapshot' => (string) $note['content_text'],
                'changed_by_wp_user_id' => $actorUserId,
                'change_reason' => $reason,
            ]);

            // 2) نسخه جدید روی رکورد فعال
            $this->notes->update($noteId, [
                'content_text' => $content,
                'version' => (int) $note['version'] + 1,
                'change_reason' => mb_substr($reason, 0, 255),
                'updated_by_wp_user_id' => $actorUserId,
            ]);

            // D6 audit atomicity: version snapshot, correction and mandatory
            // audit commit/roll back together inside this locked boundary.
            $actor_user_id = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $note_id       = (int) $noteId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $updated = $this->notes->find( $note_id ) ?? $note;
            $this->audit->log(
                'NOTE_UPDATED',
                $this->actor( $actor_user_id, 'doctor' ),
                'note',
                $note_id,
                (int) $note['patient_id'],
                [ 'version' => (int) $note['version'], 'content_length' => mb_strlen( (string) $note['content_text'] ) ],
                [ 'version' => (int) $updated['version'], 'content_length' => mb_strlen( $content ) ],
                [ 'visit_id' => (int) $note['visit_id'], 'change_reason' => mb_substr( $reason, 0, 255 ) ],
                (int) $note['clinic_id']
            );

            return $updated;
        });

        // D6: NOTE_UPDATED now commits inside the locked transaction above.
        $updated = $note;

        return $this->presentNote($updated) + ['versions' => count($this->notes->versionsFor($noteId))];
    }

    // ================= E10/E11 — نسخه دارویی =================

    /**
     * E10 — ثبت نسخه Draft (FR-11.1/FR-11.2). ماتریس 4.3: فقط «ویزیت خودش».
     *
     * @param array<string, mixed> $input {items: [...], is_patient_visible, correction_of_prescription_id?}
     * @return array<string, mixed>
     */
    public function createPrescription(int $actorUserId, int $visitId, array $input): array
    {
        $this->requireRole($actorUserId, 'doctor', 'ثبت نسخه');
        $this->requireCap($actorUserId, RolesAndCapabilities::RX_CREATE, 'rx');
        $visit = $this->require_visit_for_write( $visitId, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $this->requireOwnVisit($actorUserId, $visit);
        // Phase 3 Slice 5 — مالکیت شیء (ویزیتِ خودش) شرطِ لازمِ دوم است؛ مجوز
        // `cpms_rx_create` باید روی Clinicِ پایدارِ ویزیت اثبات شود.
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::RX_CREATE,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'نسخه باید حداقل یک قلم دارو داشته باشد', 422);
        }

        $correction_of = isset( $input['correction_of_prescription_id'] )
            ? (int) $input['correction_of_prescription_id']
            : null;
        // FIX-SCOPE-2 item 6 — the correction target must belong to the
        // SAME clinic as the visit: existence alone let a doctor of clinic
        // A link a new prescription to a prescription of clinic B.
        // FIX-REVIEW-3 item 2 — and to the SAME patient as the visit: a
        // same-clinic prescription of another patient answers like a
        // missing target (the 404 parity below).
        $correction_target = $correction_of !== null ? $this->prescriptions->find( $correction_of ) : null;
        if ( $correction_of !== null && ( $correction_target === null || (int) ( $correction_target['clinic_id'] ?? 0 ) !== (int) $visit['clinic_id'] || (int) ( $correction_target['patient_id'] ?? 0 ) !== (int) $visit['patient_id'] ) ) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه اصلاح‌شده (correction_of) یافت نشد', 404);
        }

        // D6 audit atomicity: prescription number/header, every item and the
        // mandatory audit commit/roll back together (partial prescriptions
        // cannot survive an audit failure).
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        $rx_id = $this->db->transactional(
            function () use ( $visit, $visit_id, $actor_user_id, $items, $input ): int {
                $correction_of = isset( $input['correction_of_prescription_id'] )
                    ? (int) $input['correction_of_prescription_id']
                    : null;
                $number        = $this->prescriptions->nextPrescriptionNumber();
                $rx_id         = $this->prescriptions->insert(
                    (int) $visit['clinic_id'],
                    [
                        'prescription_number'           => $number,
                        'visit_id'                      => $visit_id,
                        'patient_id'                    => (int) $visit['patient_id'],
                        'clinician_id'                  => (int) $visit['clinician_id'],
                        'is_patient_visible'            => ! array_key_exists( 'is_patient_visible', $input ) || (bool) $input['is_patient_visible'] ? 1 : 0,
                        'correction_of_prescription_id' => $correction_of,
                    ]
                );

                $sort = 0;
                foreach ( $items as $item ) {
                    $this->prescriptions->insertItem( $rx_id, $this->validateRxItem( $item ) + [ 'sort_order' => $sort++ ] );
                }

                $this->audit->log(
                    'PRESCRIPTION_CREATED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'prescription',
                    $rx_id,
                    (int) $visit['patient_id'],
                    null,
                    [ 'prescription_number' => $number, 'status' => 'draft', 'item_count' => count( $items ) ],
                    [ 'visit_id' => $visit_id, 'correction_of' => $correction_of ],
                    (int) $visit['clinic_id']
                );

                return $rx_id;
            }
        );

        return $this->presentPrescription(
            $this->prescriptions->find( $rx_id ) ?? [ 'id' => $rx_id ],
            $this->prescriptions->itemsFor( $rx_id )
        );
    }

    /**
     * E11 — نهایی‌سازی نسخه (Draft → Finalized). تکرار → CLINIC_INVALID_TRANSITION.
     *
     * @return array<string, mixed>
     */
    public function finalizePrescription(int $actorUserId, int $prescriptionId): array
    {
        $this->requireRole($actorUserId, 'doctor', 'نهایی‌سازی نسخه');
        $this->requireCap($actorUserId, RolesAndCapabilities::RX_CREATE, 'rx');

        // C6‑F (Class A repair): مالکیت Per‑Object — Trusted Scope برای *استقرار*
        // کافی نیست؛ ردیف هدف باید **همان Clinic** باشد. Predicate در خودِ SQL
        // (findForUpdateForClinic + updateForClinic) تا ردیف Clinic دیگر هرگز
        // بارگذاری/جهش نیابد و «وجود» آن هم افشا نشود (safe not‑found).
        $clinicId = App::scope()->clinicId;
        // Phase 3 Slice 5 — مجوز Clinic-scoped روی Clinicِ تأییدشده؛ ردیفِ هدف
        // همان‌جا با predicate در SQL پایداری می‌یابد (safe not-found حفظ است).
        $this->authorizeScoped(
            $actorUserId,
            $clinicId,
            RolesAndCapabilities::RX_CREATE,
            'prescription',
            $prescriptionId
        );
        /*
         * Phase 1B acceptance Blocker 2 — the ownership verdict is derived INSIDE the
         * protected mutation boundary, after `findForUpdateForClinic()` has taken the
         * row lock, because it depends on mutable clinician fields (`wp_user_id`,
         * `is_active`): a reassignment or deactivation committed before the transition
         * must invalidate finalization. This mirrors the convention documented in
         * `updateNote()` (authoritative re-check under the FOR UPDATE lock). The
         * identity re-read is a plain consistent read taken after the row lock, so it
         * adds no lock and cannot invert lock order; the trusted-Clinic predicate, the
         * row lock and the Draft→Finalized semantics are unchanged. Denial throws
         * inside the transaction → ROLLBACK → zero clinical mutation, no audit row and
         * the same non-enumerating `CLINIC_NOT_FOUND` 404. The closure is bound to a
         * variable first so this legacy multi-line call keeps its original bytes
         * (PEAR.Functions.FunctionCallSignature requires the open parenthesis to be the
         * last content on a multi-line call line; reformatting it would re-indent about
         * 30 out-of-scope legacy lines).
         */
        $finalize_rx = function () use ( $actorUserId, $prescriptionId, $clinicId ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $rx = $this->prescriptions->findForUpdateForClinic($prescriptionId, $clinicId);
            if ($rx === null) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404);
            }
            $this->assert_visit_writable( $this->requireVisit( (int) $rx['visit_id'] ) );
            $this->require_own_clinician_for_update( $actorUserId, (int) $rx['clinician_id'], 'نسخه یافت نشد' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            if ((string) $rx['status'] === 'finalized') {
                throw ClinicalException::of('CLINIC_INVALID_TRANSITION', 'این نسخه قبلاً نهایی شده است', 409, ['status' => 'finalized']);
            }
            if ((string) $rx['status'] === 'voided') {
                throw ClinicalException::of('CLINIC_INVALID_TRANSITION', 'نسخه ابطال‌شده قابل نهایی‌سازی نیست', 409, ['status' => 'voided']);
            }

            $affected = $this->prescriptions->updateForClinic($clinicId, $prescriptionId, ['status' => 'finalized', 'finalized_at' => $this->db->nowUtcSql()]);
            if ($affected < 1) {
                // لایهٔ دوم: جهش بیرونِ مرز انجام نشده — همان safe not‑found.
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404);
            }

            // D6 audit atomicity: the Draft → Finalized mutation and its
            // mandatory audit share this locked boundary.
            $actor_user_id   = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $prescription_id = (int) $prescriptionId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $this->audit->log(
                'PRESCRIPTION_FINALIZED',
                $this->actor( $actor_user_id, 'doctor' ),
                'prescription',
                $prescription_id,
                (int) $rx['patient_id'],
                [ 'status' => 'draft' ],
                [ 'status' => 'finalized' ],
                [ 'prescription_number' => (string) $rx['prescription_number'], 'visit_id' => (int) $rx['visit_id'] ],
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
                $clinicId
            );

            return $rx;
        };

        $rx = $this->db->transactional( $finalize_rx );

        // D6: PRESCRIPTION_FINALIZED now commits inside the locked boundary above.

        return $this->presentPrescription(
            $this->prescriptions->find($prescriptionId) ?? $rx,
            $this->prescriptions->itemsFor($prescriptionId)
        );
    }

    /**
     * ابطال نسخه (FR-11.5/ماتریس D با دلیل) — سرویس‌level؛ Endpoint در قرارداد
     * فعلی نیست (تصمیم افزودن E-endpoint با کارفرما — report-f5 §باز).
     *
     * @return array<string, mixed>
     */
    public function voidPrescription(int $actorUserId, int $prescriptionId, string $reason): array
    {
        $this->requireRole($actorUserId, 'doctor', 'ابطال نسخه');
        $this->requireCap($actorUserId, RolesAndCapabilities::RX_VOID, 'rx_void');
        $reason = trim($reason);
        if ($reason === '') {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'دلیل ابطال الزامی است', 422);
        }

        // C6‑F — همان invariant برای ابطال (API سرویس؛ endpoint در قرارداد فعلی نیست).
        $clinicId = App::scope()->clinicId;
        // Phase 3 Slice 5 — ابطال هم مجوزِ خودش (`cpms_rx_void`) را Clinic-scoped
        // می‌خواهد؛ ادغام با rx_create عمداً انجام نشده است.
        $this->authorizeScoped(
            $actorUserId,
            $clinicId,
            RolesAndCapabilities::RX_VOID,
            'prescription',
            $prescriptionId
        );
        $stored_rx = $this->prescriptions->find( $prescriptionId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        if ( null !== $stored_rx ) {
            $this->require_own_record( $actorUserId, $this->requireVisit( (int) $stored_rx['visit_id'] ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        }

        // Bound to a variable first so the multi-line closure keeps the
        // PEAR.Functions.FunctionCallSignature contract (open parenthesis last
        // on its line) and the legacy camelCase imports stay explicitly scoped.
        $void_rx = function () use ( $actorUserId, $prescriptionId, $reason, $clinicId ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy parameter naming preserved inside the transactional boundary.
            $rx = $this->prescriptions->findForUpdateForClinic($prescriptionId, $clinicId);
            if ($rx === null) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404);
            }
            $this->assert_visit_writable( $this->requireVisit( (int) $rx['visit_id'] ) );
            if ((string) $rx['status'] === 'voided') {
                throw ClinicalException::of('CLINIC_INVALID_TRANSITION', 'این نسخه قبلاً ابطال شده است', 409, ['status' => 'voided']);
            }

            $affected = $this->prescriptions->updateForClinic($clinicId, $prescriptionId, ['status' => 'voided', 'void_reason' => mb_substr($reason, 0, 255)]);
            if ($affected < 1) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404);
            }

            // D6 audit atomicity: the void mutation and its mandatory audit
            // commit/roll back together inside this locked boundary.
            $actor_user_id   = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $prescription_id = (int) $prescriptionId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $this->audit->log(
                'PRESCRIPTION_VOIDED',
                $this->actor( $actor_user_id, 'doctor' ),
                'prescription',
                $prescription_id,
                (int) $rx['patient_id'],
                [ 'status' => (string) $rx['status'] ],
                [ 'status' => 'voided' ],
                [ 'prescription_number' => (string) $rx['prescription_number'], 'reason' => mb_substr( $reason, 0, 255 ) ],
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
                $clinicId
            );

            return $rx;
        };
        $rx      = $this->db->transactional( $void_rx );

        // D6: PRESCRIPTION_VOIDED now commits inside the locked transaction above.

        return $this->presentPrescription(
            $this->prescriptions->find($prescriptionId) ?? $rx,
            $this->prescriptions->itemsFor($prescriptionId)
        );
    }

    // ================= E12/E13 — توصیه‌ها و Follow-up =================

    /**
     * E12 — ثبت توصیه‌ها (FR-12.1).
     *
     * @param array<string, mixed> $input {items: [{type, text, is_patient_visible}]}
     * @return array<string, mixed>
     */
    public function addRecommendations(int $actorUserId, int $visitId, array $input): array
    {
        $this->requireRole($actorUserId, 'doctor', 'ثبت توصیه');
        $this->requireCap($actorUserId, RolesAndCapabilities::REC_CREATE, 'rec');
        $visit = $this->require_visit_for_write( $visitId, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $this->require_own_record( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        // Phase 3 Slice 5 — مجوز Clinic-scoped روی Clinicِ پایدارِ ویزیت
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::REC_CREATE,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'حداقل یک توصیه ارسال شود', 422);
        }

        // D6 audit atomicity: every recommendation row and the mandatory audit
        // commit/roll back together — a partial set can never survive.
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        $created = $this->db->transactional(
            function () use ( $visit, $visit_id, $actor_user_id, $items ): array {
                $created = [];
                foreach ( $items as $item ) {
                    $type = (string) ( $item['type'] ?? 'other' );
                    $text = trim( (string) ( $item['text'] ?? '' ) );
                    if ( ! in_array( $type, self::REC_TYPES, true ) ) {
                        throw ClinicalException::of( 'CLINIC_VALIDATION_FAILED', 'نوع توصیه نامعتبر است', 422, [ 'type' => $type ] );
                    }
                    if ( $text === '' || mb_strlen( $text ) > 1000 ) {
                        throw ClinicalException::of( 'CLINIC_VALIDATION_FAILED', 'متن توصیه الزامی است (حداکثر ۱۰۰۰ نویسه)', 422 );
                    }

                    // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- D6 closure keeps the foreach's single-space assignment style; cross-scope alignment anchor is outside this block.
                    $id = $this->recommendations->insert(
                        (int) $visit['clinic_id'],
                        [
                            'visit_id'           => $visit_id,
                            'patient_id'         => (int) $visit['patient_id'],
                            'clinician_id'       => (int) $visit['clinician_id'],
                            'type'               => $type,
                            'text'               => $text,
                            'is_patient_visible' => ! empty( $item['is_patient_visible'] ) ? 1 : 0,
                        ]
                    );
                    $created[] = $id;
                }

                $this->audit->log(
                    'RECOMMENDATIONS_CREATED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'visit',
                    $visit_id,
                    (int) $visit['patient_id'],
                    null,
                    [ 'count' => count( $created ) ],
                    [ 'types' => array_map( static fn ( array $i ): string => (string) ( $i['type'] ?? 'other' ), $items ) ],
                    (int) $visit['clinic_id']
                );

                return $created;
            }
        );

        return ['created' => count($created), 'recommendations' => array_map(
            [$this, 'presentRecommendation'],
            $this->recommendations->forVisit($visitId)
        )];
    }

    /**
     * E13 — ثبت Follow-up (FR-12.2). یادآوری/Recall در F8 (لایه Notification).
     *
     * @param array<string, mixed> $input {is_needed, suggested_date?, interval_days?, reason?}
     * @return array<string, mixed>
     */
    public function addFollowUp(int $actorUserId, int $visitId, array $input): array
    {
        $this->requireRole($actorUserId, 'doctor', 'ثبت پیگیری');
        $this->requireCap($actorUserId, RolesAndCapabilities::REC_CREATE, 'rec');
        $visit = $this->require_visit_for_write( $visitId, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $this->require_own_record( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        // Phase 3 Slice 5 — همان قاعده برای پیگیری (Clinicِ پایدارِ ویزیت)
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::REC_CREATE,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        $isNeeded = !empty($input['is_needed']);
        $suggestedDate = isset($input['suggested_date']) ? (string) $input['suggested_date'] : null;
        $intervalDays = isset($input['interval_days']) ? (int) $input['interval_days'] : null;
        $reason = isset($input['reason']) ? trim((string) $input['reason']) : null;

        if ($isNeeded) {
            if ($suggestedDate === null && $intervalDays === null) {
                throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'برای پیگیری، تاریخ پیشنهادی یا بازه (روز) الزامی است', 422);
            }
        }
        if ($suggestedDate !== null && (!$this->isValidDate($suggestedDate))) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'تاریخ پیشنهادی نامعتبر است (YYYY-MM-DD)', 422, ['suggested_date' => $suggestedDate]);
        }
        if ($intervalDays !== null && ($intervalDays < 1 || $intervalDays > 3650)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'بازه پیگیری باید بین ۱ تا ۳۶۵۰ روز باشد', 422);
        }

        // D6 audit atomicity: the follow-up row and its mandatory audit share
        // one boundary; a failed audit rolls the insert back.
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        $id = $this->db->transactional(
            function () use ( $visit, $visit_id, $actor_user_id, $input, $reason ): int {
                $is_needed      = ! empty( $input['is_needed'] );
                $suggested_date = isset( $input['suggested_date'] ) ? (string) $input['suggested_date'] : null;
                $interval_days  = isset( $input['interval_days'] ) ? (int) $input['interval_days'] : null;

                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- injected repository property retains its published name.
                $id = $this->followUps->insert(
                    (int) $visit['clinic_id'],
                    [
                        'visit_id'       => $visit_id,
                        'patient_id'     => (int) $visit['patient_id'],
                        'clinician_id'   => (int) $visit['clinician_id'],
                        'is_needed'      => $is_needed ? 1 : 0,
                        'suggested_date' => $is_needed ? $suggested_date : null,
                        'interval_days'  => $is_needed ? $interval_days : null,
                        'reason'         => $reason !== null ? mb_substr( $reason, 0, 255 ) : null,
                    ]
                );

                $this->audit->log(
                    'FOLLOW_UP_CREATED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'follow_up',
                    $id,
                    (int) $visit['patient_id'],
                    null,
                    [ 'is_needed' => $is_needed, 'suggested_date' => $is_needed ? $suggested_date : null ],
                    [ 'visit_id' => $visit_id ],
                    (int) $visit['clinic_id']
                );

                return $id;
            }
        );

        return $this->presentFollowUp($this->followUps->find($id) ?? ['id' => $id]);
    }

    // ================= E14/E15 — پایان/بازگشایی ویزیت =================

    /**
     * E14 — پایان ویزیت با Validation بالینی (FR-8.7).
     *
     * پیش‌فرض (Setting `clinical.require_chief_complaint`): Chief Complaint
     * ثبت‌شده باشد؛ سپس Transition ماشین (V10 — یکتایی با Row Lock در
     * VisitService).
     *
     * @return array<string, mixed>
     */
    public function completeConsultation(int $actorUserId, int $visitId): array
    {
        $this->requireRole($actorUserId, 'doctor', 'پایان ویزیت');
        $this->requireCap($actorUserId, RolesAndCapabilities::CONSULT_COMPLETE, 'complete');
        $visit = $this->require_visit_for_write( $visitId, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $this->require_own_consultation( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        // Phase 3 Slice 5 — رد **پیش از** هر validation/transition (هیچ جهشی
        // در cpms_visits و هیچ ردیفِ history نوشته نمی‌شود)
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::CONSULT_COMPLETE,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        // Clinicِ معتبر از ردیفِ **پایدارِ** ویزیت (همان Clinic‌ای که در بالا
        // برای مجوزِ Clinic-scoped سنجیده شد) — نه از Scope محیطیِ زمانِ ساخت.
        if ((bool) $this->settingsFactory->forClinic((int) $visit['clinic_id'])->get('clinical.require_chief_complaint', true)
            && !$this->notes->visitHasCategory($visitId, 'chief_complaint')) {
            throw ClinicalException::of(
                'CLINIC_VALIDATION_FAILED',
                'شکایت اصلی بیمار (Chief Complaint) ثبت نشده است — بدون آن ویزیت قابل پایان نیست',
                422,
                ['missing' => 'chief_complaint']
            );
        }

        // D6 audit atomicity: VisitService::transition() nests as a SAVEPOINT
        // inside this boundary, so the visit transition/history and the clinical
        // CONSULTATION_COMPLETED audit commit/roll back together.
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        return $this->db->transactional(
            function () use ( $actor_user_id, $visit_id, $visit ) {
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- injected VisitService property retains its published name.
                $result = $this->visitService->transition( $actor_user_id, $visit_id, 'complete' );

                $this->audit->log(
                    'CONSULTATION_COMPLETED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'visit',
                    $visit_id,
                    (int) $visit['patient_id'],
                    null,
                    [ 'status' => 'consultation_completed' ],
                    [ 'validation' => 'chief_complaint_ok' ],
                    (int) $visit['clinic_id']
                );

                return $result;
            }
        );
    }

    /**
     * E15 — بازگشایی ویزیت اشتباه (FR-8.8): مجوز بالا + دلیل الزامی + Audit.
     *
     * @return array<string, mixed>
     */
    public function reopenConsultation(int $actorUserId, int $visitId, string $reason): array
    {
        $this->requireRole($actorUserId, 'doctor', 'بازگشایی ویزیت');
        $this->requireCap($actorUserId, RolesAndCapabilities::CONSULT_REOPEN, 'reopen');
        $visit = $this->require_visit_for_write( $visitId, true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $this->require_own_consultation( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
        $reason = trim($reason);
        if ($reason === '') {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'دلیل بازگشایی الزامی است', 422);
        }
        // Phase 3 Slice 5 — Reopen مجوزِ خودش را Clinic-scoped می‌خواهد
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::CONSULT_REOPEN,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        // D6 audit atomicity: the reopen transition (nested SAVEPOINT) and the
        // CONSULTATION_REOPENED audit share one outer boundary.
        $actor_user_id = (int) func_get_arg( 0 );
        $visit_id      = (int) func_get_arg( 1 );

        return $this->db->transactional(
            function () use ( $actor_user_id, $visit_id, $visit, $reason ) {
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- injected VisitService property retains its published name.
                $result = $this->visitService->transition( $actor_user_id, $visit_id, 'reopen', [ 'reason' => $reason ] );

                $this->audit->log(
                    'CONSULTATION_REOPENED',
                    $this->actor( $actor_user_id, 'doctor' ),
                    'visit',
                    $visit_id,
                    (int) $visit['patient_id'],
                    [ 'status' => 'consultation_completed' ],
                    [ 'status' => 'in_consultation' ],
                    [ 'reason' => mb_substr( $reason, 0, 255 ) ],
                    (int) $visit['clinic_id']
                );

                return $result;
            }
        );
    }

    // ================= C5/C6/C7 — نمای بیمار (Ownership — P-5/P-8) =================

    /**
     * C5 — تاریخچه ویزیت‌های بیمار (فقط فیلدهای patient_visible).
     *
     * @return array<string, mixed>
     */
    // ================= Phase 13 Slice 1 — Doctor Portal structured print =================

    /**
     * Minimal read-only print projection for an already-finalized structured
     * prescription in the independent Doctor Portal. The caller supplies the
     * Location resolved by workspace_authorize_visit(); it is checked again
     * against the persisted Visit and active Clinic-owned Location here.
     *
     * This is deliberately separate from the legacy P12/admin print path below:
     * that path includes broader clinical data and writes PRESCRIPTION_PRINTED.
     *
     * @return array<string, mixed>
     */
    public function finalized_prescription_for_portal_print(
        int $actor_user_id,
        int $visit_id,
        int $prescription_id,
        int $trusted_location_id
    ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::RX_READ, 'print' );
        $visit = $this->requireVisit( $visit_id );
        $this->requireOwnVisit( $actor_user_id, $visit );
        $this->assertVisitInActiveClinic( $visit );
        $this->authorizeScoped(
            $actor_user_id,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::RX_READ,
            'visit',
            $visit_id,
            (int) $visit['patient_id']
        );

        if ( $trusted_location_id <= 0 || (int) $visit['location_id'] !== $trusted_location_id ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted Location is not available.',
                403,
                [ 'reason' => 'location' ]
            );
        }

        $rx = $this->prescriptions->find( $prescription_id );
        if (
            $rx === null
            || (int) $rx['visit_id'] !== $visit_id
            || (int) $rx['clinic_id'] !== (int) $visit['clinic_id']
            || (int) $rx['patient_id'] !== (int) $visit['patient_id']
            || (int) $rx['clinician_id'] !== (int) $visit['clinician_id']
            || (string) $rx['status'] !== 'finalized'
            || empty( $rx['finalized_at'] )
        ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404 );
        }

        $location = $this->db->fetchRow(
            'SELECT id, name, timezone FROM ' . $this->db->table( 'cpms_locations' ) .
            ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
            [ $trusted_location_id, (int) $visit['clinic_id'] ]
        );
        if ( $location === null || trim( (string) ( $location['timezone'] ?? '' ) ) === '' ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted Location timezone is not available.',
                403,
                [ 'reason' => 'location' ]
            );
        }

        $timezone_id = trim( (string) $location['timezone'] );
        if ( ! in_array( $timezone_id, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted Location timezone is not valid.',
                403,
                [ 'reason' => 'location' ]
            );
        }
        $date_view = $this->portal_print_date_view( (string) $rx['finalized_at'], $timezone_id );

        $patient   = $this->db->fetchRow(
            'SELECT first_name, last_name FROM ' . $this->db->table( 'cpms_patients' ) .
            ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [ (int) $visit['patient_id'], (int) $visit['clinic_id'] ]
        );
        $clinician = $this->db->fetchRow(
            'SELECT full_name, specialty FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE id = %d AND is_active = 1 LIMIT 1',
            [ (int) $visit['clinician_id'] ]
        );
        if ( $patient === null || $clinician === null ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'اطلاعات نسخه یافت نشد', 404 );
        }

        $items = array_map(
            static function ( array $item ): array {
                return [
                    'generic_name'  => (string) $item['generic_name'],
                    'brand_name'    => $item['brand_name'],
                    'strength'      => $item['strength'],
                    'form'          => (string) $item['form'],
                    'dose'          => (string) $item['dose'],
                    'frequency'     => (string) $item['frequency'],
                    'route'         => (string) $item['route'],
                    'duration_days' => $item['duration_days'] !== null ? (int) $item['duration_days'] : null,
                    'instructions'  => $item['instructions'],
                ];
            },
            $this->prescriptions->itemsFor( $prescription_id )
        );

        if ( $items === [] ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'اقلام نسخه یافت نشد', 404 );
        }

        return [
            'prescription_number' => (string) $rx['prescription_number'],
            'patient'             => [
                'name' => trim( (string) $patient['first_name'] . ' ' . (string) $patient['last_name'] ),
            ],
            'clinician'           => [
                'name'      => (string) $clinician['full_name'],
                'specialty' => $clinician['specialty'],
            ],
            'location'            => [
                'name' => (string) $location['name'],
            ],
            'finalized_at_local'  => $date_view['local'],
            'finalized_at_jalali' => $date_view['jalali'],
            'items'               => $items,
        ];
    }

    /**
     * Phase 13 Slice 2 — bounded, read-only Doctor Portal history of the
     * finalized STRUCTURED prescriptions this doctor may reprint at the
     * CURRENT trusted Location.
     *
     * Authority is server-derived: the caller supplies the trusted Clinic,
     * the CURRENT trusted Location (already resolved by the established
     * strict 0/1/N policy) and the server-derived clinician identity; this
     * method additionally re-checks the existing prescription-read
     * capability/policy and the persisted Location timezone before any date
     * is derived. No mutation, no audit write, no N+1: exactly one bounded
     * repository statement plus the Location lookup.
     *
     * The projection is privacy-minimal — only the selectors required to
     * invoke the delivered Slice 1 print route plus the reference number,
     * patient display name and the Location-local/Jalali finalized date.
     *
     * @return array{prescriptions: list<array<string, mixed>>, has_more: bool}
     */
    public function finalized_prescription_history_for_portal(
        int $actor_user_id,
        int $clinic_id,
        int $clinician_id,
        int $trusted_location_id,
        int $limit,
        bool $allow_inactive_location = false
    ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::RX_READ, 'history' );
        if ( $actor_user_id <= 0 || $clinic_id <= 0 || $clinician_id <= 0 || $trusted_location_id <= 0 || $limit <= 0 ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted clinic context is not available.',
                403,
                [ 'reason' => 'location' ]
            );
        }
        if ( ! App::authorization_service()->can( $actor_user_id, $clinic_id, RolesAndCapabilities::RX_READ ) ) {
            throw ClinicalException::of(
                'CLINIC_PERMISSION_DENIED',
                'دسترسی لازم را ندارید',
                403,
                [ 'scope' => 'history' ]
            );
        }

        // Continuity: the portal boundary admits an inactive Location only for
        // the requesting clinician's ongoing treatment. This read-only history
        // projection must then stay readable there; every other caller keeps the
        // active-Location requirement. Clinic ownership is never relaxed.
        $location = $this->db->fetchRow(
            'SELECT id, timezone FROM ' . $this->db->table( 'cpms_locations' ) .
            ' WHERE id = %d AND clinic_id = %d' . ( $allow_inactive_location ? '' : ' AND is_active = 1' ) . ' LIMIT 1',
            [ $trusted_location_id, $clinic_id ]
        );
        if ( $location === null || trim( (string) ( $location['timezone'] ?? '' ) ) === '' ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted Location timezone is not available.',
                403,
                [ 'reason' => 'location' ]
            );
        }
        $timezone_id = trim( (string) $location['timezone'] );
        if ( ! in_array( $timezone_id, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
            throw ClinicalException::of(
                'CLINIC_SCOPE_UNAVAILABLE',
                'Trusted Location timezone is not valid.',
                403,
                [ 'reason' => 'location' ]
            );
        }

        // ONE bounded statement; limit+1 only probes `has_more` (established convention).
        $rows     = $this->prescriptions->finalizedPortalHistory(
            $clinic_id,
            $trusted_location_id,
            $clinician_id,
            $limit + 1
        );
        $has_more = count( $rows ) > $limit;
        if ( $has_more ) {
            $rows = array_slice( $rows, 0, $limit );
        }

        $prescriptions = [];
        foreach ( $rows as $row ) {
            $date_view       = $this->portal_print_date_view( (string) $row['finalized_at'], $timezone_id );
            $prescriptions[] = [
                // Selectors only — required to invoke the existing Slice 1 print route,
                // which independently re-validates authority and eligibility.
                'prescription_id'     => (int) $row['prescription_id'],
                'visit_id'            => (int) $row['visit_id'],
                'prescription_number' => (string) $row['prescription_number'],
                'patient_name'        => trim( (string) $row['patient_first_name'] . ' ' . (string) $row['patient_last_name'] ),
                'finalized_at_local'  => $date_view['local'],
                'finalized_at_jalali' => $date_view['jalali'],
            ];
        }

        return [
            'prescriptions' => $prescriptions,
            'has_more'      => $has_more,
        ];
    }

    /**
     * Convert one persisted UTC finalized_at instant through its trusted
     * Location IANA timezone before deriving either Gregorian or Jalali output.
     *
     * @return array{local: string, jalali: string}
     */
    private function portal_print_date_view( string $utc_value, string $timezone_id ): array {
        if ( ! preg_match( '/^(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2})(?:\\.(\\d{1,6}))?$/D', $utc_value, $matches ) ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404 );
        }

        $fraction     = str_pad( (string) ( $matches[2] ?? '' ), 6, '0' );
        $normalized   = $matches[1] . '.' . $fraction;
        $utc          = new \DateTimeZone( 'UTC' );
        $instant      = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s.u', $normalized, $utc );
        $parse_errors = \DateTimeImmutable::getLastErrors();
        if (
            $instant === false
            || ( is_array( $parse_errors ) && ( $parse_errors['warning_count'] > 0 || $parse_errors['error_count'] > 0 ) )
            || $instant->format( 'Y-m-d H:i:s.u' ) !== $normalized
        ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'نسخه یافت نشد', 404 );
        }

        $local      = $instant->setTimezone( new \DateTimeZone( $timezone_id ) );
        $local_date = $local->format( 'Y-m-d' );

        return [
			'local'  => $local->format( 'Y-m-d H:i' ),
			'jalali' => Jalali::format_display_ymd( $local_date ),
        ];
    }

    // ================= P12 — نمای چاپ نسخه (Part 2 / ADR-0031) =================

    /**
     * داده‌های نمای چاپ نسخه (ممیزی P12) — در V1 نسخه ثبت می‌شد ولی چاپی وجود
     * نداشت؛ در ایران نسخه کاغذی برای داروخانه الزام واقعی است.
     *
     * مجوز: `cpms_rx_read` + مالکیت ویزیت (الگوی requireOwnVisit — ماتریس 4.3).
     * هر چاپ = Audit `PRESCRIPTION_PRINTED` (Watermark زمان + کاربر در خروجی).
     *
     * @return array<string, mixed>
     */
    public function prescriptionForPrint(int $actorUserId, int $visitId, ?int $prescriptionId = null): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::RX_READ, 'print');
        $visit = $this->requireVisit($visitId);
        $visitClinicId = (int) $visit['clinic_id']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing method variable style.
        $explicitScope = ScopeContext::tryGet(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing method variable style.
        if ( $explicitScope !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing method variable style.
            if ( $explicitScope->clinicId !== $visitClinicId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing API names.
                throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
            }
        } else {
            try {
                if ( App::scope()->clinicId !== $visitClinicId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing API names.
                    throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
                }
            } catch ( ScopeRequiredException ) {
                try {
                    $establisher = new TrustedClinicEstablisher( $this->db, new MembershipRepository( $this->db ) );
                    $establisher->establish( $actorUserId, $visitClinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing method parameters.
                } catch ( ScopeRequiredException ) {
                    throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
                }
            }
        }
        $this->requireOwnVisit($actorUserId, $visit);
        // Phase 3 Slice 5 — چاپ هم روی Clinicِ پایدارِ ویزیت مجوز می‌خواهد
        $this->authorizeScoped(
            $actorUserId,
            (int) $visit['clinic_id'],
            RolesAndCapabilities::RX_READ,
            'visit',
            $visitId,
            (int) $visit['patient_id']
        );

        $rx = null;
        if ($prescriptionId !== null) {
            $rx = $this->prescriptions->find($prescriptionId);
            if ($rx === null || (int) $rx['visit_id'] !== $visitId) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه به این ویزیت تعلق ندارد', 404);
            }
        } else {
            foreach ($this->prescriptions->forVisit($visitId) as $candidate) {
                if ((string) $candidate['status'] !== 'voided') {
                    $rx = $candidate;
                    break;
                }
            }
        }
        if ($rx === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'نسخه‌ای برای این ویزیت ثبت نشده است', 404);
        }

        $patient = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_patients') . ' WHERE id = %d LIMIT 1',
            [(int) $visit['patient_id']]
        );
        if ($patient === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404);
        }

        $doctor = $this->db->fetchRow(
            'SELECT full_name, specialty, room FROM ' . $this->db->table('cpms_clinicians') . ' WHERE id = %d LIMIT 1',
            [(int) $visit['clinician_id']]
        );
        $clinic = $this->db->fetchRow(
            'SELECT name, phone, address FROM ' . $this->db->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
            [(int) $visit['clinic_id']]
        );

        $complaint = null;
        $can_read_private_notes = $this->can_read_private_notes( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
        $note_visibility        = $can_read_private_notes ? null : [ 'patient_visible' ];
        foreach ( $this->notes->forVisit( $visitId, $note_visibility ) as $note ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            if ((string) $note['category'] === 'chief_complaint') {
                $complaint = (string) $note['content_text'];
                break;
            }
        }

        $visitDate = (string) $visit['visit_date'];
        $view = [
            'prescription' => $this->presentPrescription($rx, $this->prescriptions->itemsFor((int) $rx['id'])),
            'visit_date' => $visitDate,
			'visit_jalali'    => Jalali::format_display_ymd( (string) $visit['visit_date'] ),
            'patient' => [
                'mrn' => (string) $patient['mrn'],
                'full_name' => trim((string) $patient['first_name'] . ' ' . (string) $patient['last_name']),
                'gender' => (string) $patient['gender'],
                'age' => $patient['birth_date'] !== null ? $this->ageFromBirthDate((string) $patient['birth_date']) : null,
            ],
            'doctor' => [
                'name' => (string) ($doctor['full_name'] ?? ''),
                'specialty' => $doctor['specialty'] ?? null,
                'room' => $doctor['room'] ?? null,
            ],
            'clinic' => [
                'name' => (string) ($clinic['name'] ?? ''),
                'phone' => $clinic['phone'] ?? null,
                'address' => $clinic['address'] ?? null,
            ],
            'chief_complaint' => $complaint,
            'printed_at_utc' => gmdate('Y-m-d H:i:s'),
        ];

        $this->audit->log(
            'PRESCRIPTION_PRINTED',
            $this->actor($actorUserId, 'doctor'),
            'prescription',
            (int) $rx['id'],
            (int) $visit['patient_id'],
            null,
            null,
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
            ['visit_id' => $visitId],
            (int) $visit['clinic_id']
        );

        return $view;
    }

    /**
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve existing public method and named arguments.
    public function patientVisits( int $wpUserId, ?string $from = null, ?string $to = null, ?int $link_id = null ): array
    {
        $patient   = $this->selected_visit_patient( $wpUserId, $link_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
        $patientId = (int) $patient['id']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
        $from = $from !== null && $this->isValidDate($from) ? $from : gmdate('Y-m-d', strtotime('-1 year'));
        $to = $to !== null && $this->isValidDate($to) ? $to : gmdate('Y-m-d', strtotime('+1 day'));

        $rows = $this->db->fetchAll(
            'SELECT v.*, c.full_name AS clinician_name FROM ' . $this->db->table('cpms_visits') . ' v' .
            ' LEFT JOIN ' . $this->db->table('cpms_clinicians') . ' c ON c.id = v.clinician_id' .
            ' WHERE v.patient_id = %d AND v.clinic_id = %d AND v.visit_date >= %s AND v.visit_date <= %s' .
            ' ORDER BY v.visit_date DESC, v.id DESC LIMIT 100',
            [$patientId, (int) $patient['clinic_id'], $from, $to] // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
        ) ?: [];

        return [
            'from' => $from,
            'to' => $to,
            'visits' => array_map(static fn (array $v): array => [
                'id' => (int) $v['id'],
                'visit_date' => (string) $v['visit_date'],
                'visit_jalali'   => Jalali::formatYmd( (string) $v['visit_date'] ),
                'status' => (string) $v['status'],
                'source' => (string) $v['source'],
                'clinician_name' => $v['clinician_name'],
            ], $rows),
        ];
    }

    /**
     * C6 — جزئیات ویزیت بیمار: یادداشت‌ها/نسخه/توصیه/پیگیری — فقط مجازها.
     *
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Preserve existing public method and named arguments.
    public function patientVisitDetail( int $wpUserId, int $visitId, ?int $link_id = null ): array
    {
        $patient   = $this->selected_visit_patient( $wpUserId, $link_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
        $patientId = (int) $patient['id']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
        $visit = $this->requireVisit($visitId);
        if ( (int) $visit['patient_id'] !== $patientId || (int) $visit['clinic_id'] !== (int) $patient['clinic_id'] ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Retain existing argument/local naming in this legacy method.
            // TP-07/TP-08 — IDOR: منابع دیگران 404 + Audit
            $this->auditAndThrow($wpUserId, 'visit', $visitId, (int) $visit['patient_id'], 'ویزیت به این بیمار تعلق ندارد');
        }

        // فقط نسخهٔ دقیقاً نهایی‌شده برای بیمار؛ draft/voided تاریخچهٔ حرفه‌ای‌اند.
        $rxList = array_values(array_filter(
            $this->prescriptions->forPatient($patientId, true),
            static fn ( array $rx ): bool => (int) $rx['visit_id'] === $visitId // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                && (string) $rx['status'] === 'finalized'
                && ! empty( $rx['finalized_at'] )
        ));

        return [
            'visit' => [
                'id' => (int) $visit['id'],
                'visit_date' => (string) $visit['visit_date'],
                'visit_jalali' => Jalali::formatYmd( (string) $visit['visit_date'] ),
                'status' => (string) $visit['status'],
                'source' => (string) $visit['source'],
            ],
            // FR-8.4/TP-08 — فیلتر در سطح Query
            'notes' => array_map([$this, 'presentNote'], $this->notes->forVisit($visitId, ['patient_visible'])),
            'prescriptions' => array_map(
                fn (array $rx): array => $this->presentPrescription($rx, $this->prescriptions->itemsFor((int) $rx['id'])),
                $rxList
            ),
            'recommendations' => array_map(
                [$this, 'presentRecommendation'],
                $this->recommendations->forVisit($visitId, true)
            ),
            'follow_ups' => array_map([$this, 'presentFollowUp'], $this->followUps->forVisit($visitId)),
        ];
    }

    /**
     * C7 — نسخه‌های بیمار (فقط patient_visible و غیر-Draft — FR-11.6).
     *
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve existing public method name.
    public function patientPrescriptions( int $wp_user_id, ?int $link_id = null ): array {
        $patient    = $this->selected_visit_patient( $wp_user_id, $link_id );
        $patient_id = (int) $patient['id'];
        $clinic_id  = (int) $patient['clinic_id'];

        $rows = array_values(
            array_filter(
                $this->prescriptions->forPatient( $patient_id, true ),
                static fn ( array $rx ): bool => (int) ( $rx['clinic_id'] ?? 0 ) === $clinic_id
                    && (string) $rx['status'] === 'finalized'
                    && ! empty( $rx['finalized_at'] )
            )
        );

        return [
            'prescriptions' => array_map(
                fn ( array $rx ): array => $this->presentPrescription( $rx, $this->prescriptions->itemsFor( (int) $rx['id'] ) ),
                $rows
            ),
        ];
    }

    // ================= E18 — جستجوی جامع Role-Aware =================

    /**
     * E18 — جستجوی جامع (بیمار/یادداشت/نسخه) با فیلتر نقش (ماتریس §4).
     *
     * `cpms_search`: منشی + پزشک. نتایج بالینی فقط برای پزشک — منشی فاقد
     * cpms_note_read/cpms_rx_read/cpms_medical_read است و نتایج note/rx برایش
     * خالی برمی‌گردد (TP-08 — doctor_private هرگز نشت نمی‌کند؛ حتی در جستجو).
     *
     * @param string $type patient|note|rx|all
     * @return array<string, mixed>
     */
    public function globalSearch(int $actorUserId, string $q, string $type = 'all', ?string $from = null, ?string $to = null): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::SEARCH, 'search');

        // Phase 3 Slice 5 — جستجو فقط روی Clinicِ مورد اجازه و با مجوز
        // `cpms_search`ِ **همان** Clinic (بدون fallback به «Clinic اول»).
        $trustedClinicId = $this->trustedClinicId();
        $this->authorizeScoped(
            $actorUserId,
            $trustedClinicId,
            RolesAndCapabilities::SEARCH,
            'clinic',
            $trustedClinicId
        );

        $q = trim($q);
        if (mb_strlen($q) < 2) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'عبارت جستجو باید حداقل ۲ کاراکتر باشد', 422);
        }
        // B0-PR1 (F3): a term that normalizes to exactly ten ASCII digits is a
        // national-ID candidate — notes/prescriptions are NOT searched by it;
        // the patient branch matches national_id by exact equality only.
        $nid_candidate = NationalIdValidator::exact_ascii_digits( $q );
        if (!in_array($type, ['patient', 'note', 'rx', 'all'], true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'type باید patient|note|rx|all باشد', 422);
        }
        $from = $from ?? '2000-01-01';
        $to = $to ?? gmdate('Y-m-d', strtotime('+1 day'));
        foreach (['from' => $from, 'to' => $to] as $label => $date) {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
            if ($dt === false || $dt->format('Y-m-d') !== $date) {
                throw ClinicalException::of('CLINIC_VALIDATION_FAILED', "پارامتر {$label} باید تاریخ YYYY-MM-DD باشد", 422);
            }
        }

        // Role-Aware: clinical results belong to the DOCTOR, and "doctor" is
        // CPMS data (Round-4): the durable membership of the trusted Clinic with
        // the doctor preset, or the clinician profile linked to this user. A
        // WordPress role alone never classifies the actor, so a Subscriber doctor
        // sees clinical results and a WP-role holder without a doctor membership
        // does not.
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- established camelCase host variables
        $scope_for_role = ScopeContext::tryGet();
        $role_clinic    = ( $scope_for_role !== null && (int) $scope_for_role->clinicId > 0 ) ? (int) $scope_for_role->clinicId : 0;
        $isDoctor       = false;
        if ( $role_clinic > 0 ) {
            $doctor_membership = ( new MembershipRepository( $this->db ) )->find_active( $role_clinic, $actorUserId );
            $isDoctor          = null !== $doctor_membership
                && RolesAndCapabilities::ROLE_DOCTOR === (string) ( $doctor_membership['role_key'] ?? '' );
            if ( ! $isDoctor ) {
                $isDoctor = null !== $this->active_clinician_id_of_user( $actorUserId );
            }
        } else {
            $user      = get_userdata( $actorUserId );
            $isDoctor  = $user !== false && in_array( RolesAndCapabilities::ROLE_DOCTOR, (array) ( $user->roles ?? [] ), true );
        }
        // phpcs:enable

        $results = ['patients' => [], 'notes' => [], 'prescriptions' => []];
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        if ( ( $type === 'all' || $type === 'patient' ) && $this->has_clinic_read( $actorUserId, $trustedClinicId, RolesAndCapabilities::PATIENT_READ ) ) {
            $results['patients'] = array_map(
                fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'mrn' => (string) $row['mrn'],
                    'first_name' => (string) $row['first_name'],
                    'last_name' => (string) $row['last_name'],
                    'mobile' => (string) $row['mobile'],
                    'status' => (string) $row['status'],
                ],
                $this->patients->search( App::scope()->clinicId, $q, 20, App::doctor_patient_scope()->clinician_limit( $actorUserId, App::scope()->clinicId ) )
            );
        }
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        // Clinic-local authority is required in addition to the WP-global doctor
        // role: the WP role never supplies scoped clinical read (membership DENY
        // and Clinic-local presets win).
        if (null === $nid_candidate && $isDoctor && ($type === 'all' || $type === 'note') && $this->has_clinic_read($actorUserId, $trustedClinicId, RolesAndCapabilities::MEDICAL_READ)) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing,Generic.WhiteSpace.ArbitraryParenthesesSpacing,PEAR.Functions.FunctionCallSignature -- Existing legacy camelCase/spacing preserved in this branch.
            $has_private_read = App::authorization_service()->can( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                $trustedClinicId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                RolesAndCapabilities::PRIVATE_NOTE_READ
            ) && App::authorization_service()->can(
                $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                $trustedClinicId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
                RolesAndCapabilities::PRIVATE_NOTE_READ
            );

            $own_clinician_id = $has_private_read ? $this->active_clinician_id_of_user( $actorUserId ) : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $search_visibility = null !== $own_clinician_id ? null : [ 'patient_visible' ];

            $results['notes'] = array_map(
                fn ( array $row ): array => $this->presentSearchHit( $row ),
                $this->notes->search( App::scope()->clinicId, $q, $search_visibility, $from, $to, 20, $own_clinician_id, App::doctor_patient_scope()->clinician_limit( $actorUserId, App::scope()->clinicId ) ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            );
        }
        if (null === $nid_candidate && $isDoctor && ($type === 'all' || $type === 'rx') && $this->has_clinic_read($actorUserId, $trustedClinicId, RolesAndCapabilities::RX_READ)) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing,Generic.WhiteSpace.ArbitraryParenthesesSpacing,PEAR.Functions.FunctionCallSignature -- Existing legacy camelCase/spacing preserved in this branch.
            $results['prescriptions'] = array_map(
                fn (array $rx): array => $this->presentPrescription($rx, $this->prescriptions->itemsFor((int) $rx['id'])),
                $this->prescriptions->searchByDrug( App::scope()->clinicId, $q, $from, $to, 20, App::doctor_patient_scope()->clinician_limit( $actorUserId, App::scope()->clinicId ) ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
            );
        }

        $this->audit->log(
            'SEARCH_EXECUTED',
            $this->actor($actorUserId, $isDoctor ? 'doctor' : 'secretary'),
            'search',
            null,
            null,
            null,
            null,
            [
                // B0-PR1: the submitted term is deliberately NOT recorded — it may
                // be a patient identifier (national ID) and must never reach the
                // hash-chained audit trail. Existing rows are never rewritten.
                'type' => $type,
                'from' => $from,
                'to' => $to,
                'counts' => array_map('count', $results),
            ],
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
            $trustedClinicId
        );

        // B0-PR1: the submitted term is never echoed back in the response body.
        return ['type' => $type, 'results' => $results];
    }

    // ================= Helpers — مجوز و داده =================

    /**
     * @return array<string, mixed>
     */
    /**
     * Three-stage license (design §7.2 items 4–8, final Q-decisions 2026-11-17):
     * every clinical write is an existing-Visit finish-lane write. From T1 onwards
     * the Visit itself must have been opened before T1 and remain active and
     * non-terminal; before T1 it stays ordinary RBAC. Denial reuses the
     * non-enumerating CLINIC_LICENSE_BLOCKED envelope.
     */
    private function assert_visit_writable( array $visit ): void {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert(
            \ClinicCore\Domain\Licensing\LicenseGate::OP_VISIT_FINISH,
            \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit )
        );
        if ( ! $decision->allowed ) {
            \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_VISIT_FINISH, 'reason' => $decision->reason, 'visit_id' => (int) ( $visit['id'] ?? 0 ) ] );
            throw ClinicalException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازه ثبت تغییرات بالینی را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند', 503 );
        }
    }

    /**
     * requireVisit + three-stage license assert for every clinical write lane.
     */
    private function require_visit_for_write( int $visit_id, bool $require_active_clinic = false ): array {
        $visit = $this->requireVisit( $visit_id );
        if ( $require_active_clinic ) {
            $this->assertVisitInActiveClinic( $visit );
        }
        $this->assert_visit_writable( $visit );

        return $visit;
    }

    private function requireVisit(int $visitId): array
    {
        $visit = $this->visits->find($visitId);
        if ($visit === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }

        return $visit;
    }

    /** Hide a linked note when its Visit belongs to a different active Clinic. */
    private function assert_note_visit_in_active_clinic( array $visit ): void {
        if ( (int) $visit['clinic_id'] !== $this->trustedClinicId() ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'یادداشت یافت نشد', 404 );
        }
    }

    /**
     * C6-F: ویزیت باید متعلق به Clinicِ مورد اجازه باشد (Census: مسیرهای
     * خواندنِ بدون predicate؛ همان قاعدهٔ PatientService/ClinicScope).
     */
    private function assertVisitInActiveClinic(array $visit): void
    {
        if ((int) $visit['clinic_id'] !== $this->trustedClinicId()) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
        }
    }

    /**
     * Clinic-local read authority for a search branch. Decided only by the
     * shared AuthorizationService (durable membership + preset/override); the
     * WP-global doctor role never substitutes for it.
     */
    /**
     * Fail-closed read: فقط فایل‌های همان Clinic و همان بیمارِ ویزیت (ردیف ناسازگار قدیمی حذف می‌شود).
     *
     * @param list<array<string, mixed>> $files
     * @param array<string, mixed>       $visit
     * @return list<array<string, mixed>>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing private helper name.
    private function visit_owned_files( array $files, array $visit, int $actor_user_id ): array {
        $clinic_id              = (int) $visit['clinic_id'];
        $patient_id             = (int) $visit['patient_id'];
        $can_read_private_files = $this->canReadPrivateFiles( $actor_user_id, $visit );
        $owned                  = [];
        foreach ( $files as $file ) {
            if (
                (int) $file['clinic_id'] !== $clinic_id
                || (int) $file['patient_id'] !== $patient_id
            ) {
                continue;
            }
            if ( (int) ( $file['visit_id'] ?? 0 ) !== (int) $visit['id'] ) {
                continue;
            }
            if (
                (string) ( $file['visibility'] ?? '' ) === 'doctor_private'
                && ! $can_read_private_files
            ) {
                continue;
            }
            $owned[] = $file;
        }

        return $owned;
    }

    /**
     * Visit-record private-file metadata follows the established file-read and
     * private-note authority: global doctor role, Clinic-scoped FILE_READ and
     * PRIVATE_NOTE_READ, plus the durable active Visit clinician identity.
     * Private-note filtering itself remains unchanged.
     *
     * @param array<string, mixed> $visit
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing service naming convention.
    private function canReadPrivateFiles( int $actor_user_id, array $visit ): bool {
        // Doctor identity is CPMS data, not a WordPress role: the durable
        // clinician profile linked to this user owns the Visit. A Subscriber who
        // is the Visit's clinician is the doctor; a privileged WP role without
        // the clinician identity is not. The scoped capabilities below still
        // decide (explicit DENY wins).
        $user = get_userdata( $actor_user_id );
        if ( false === $user ) {
            return false;
        }

        return $this->owns_visit( $actor_user_id, $visit )
            && $this->has_clinic_read(
                $actor_user_id,
                (int) $visit['clinic_id'],
                RolesAndCapabilities::FILE_READ
            )
            && $this->has_clinic_read(
                $actor_user_id,
                (int) $visit['clinic_id'],
                RolesAndCapabilities::PRIVATE_NOTE_READ
            );
    }

    private function has_clinic_read( int $actor_user_id, int $clinic_id, string $capability ): bool {
        return App::authorization_service()->can( $actor_user_id, $clinic_id, $capability );
    }

    /** Clinic مجازِ جریان (Phase 2) — مبهَم ⇒ Fail‑Closed. */
    private function trustedClinicId(): int
    {
        try {
            return App::scope()->clinicId;
        } catch (ScopeRequiredException $e) {
            throw ClinicalException::of($e->errorCode, $e->getMessage(), $e->httpStatus(), $e->getData());
        }
    }

    /**
     * ماتریس 4.3 — نسخه‌نویسی فقط روی «ویزیت خودش»: clinician متصل به کاربر.
     */
    private function requireOwnVisit(int $actorUserId, array $visit): void
    {
        $clinicianId = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table('cpms_clinicians') . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
            [$actorUserId]
        );
        if ($clinicianId === null || (int) $clinicianId !== (int) $visit['clinician_id']) {
            $this->auditAndThrow(
                $actorUserId,
                'visit',
                (int) $visit['id'],
                (int) $visit['patient_id'],
                'نسخه فقط برای ویزیت خودِ پزشک قابل ثبت است (ماتریس 4.3 — حساب شما به این پزشک/ویزیت متصل نیست)'
            );
        }
    }

    /**
     * Phase 1B B-01 / Blocker 1 — does this actor have authority to read `doctor_private`
     * notes for this Visit?
     *
     * Authority requires THREE conjuncts:
     * 1. The actor durably owns the Visit's persisted clinician (active clinician linked
     *    to this WP user);
     * 2. The actor has the global `cpms_private_note_read` capability;
     * 3. The actor has the scoped `cpms_private_note_read` permission in this Clinic
     *    (an explicit scoped DENY in the Clinic membership revokes access).
     *
     * @param array<string, mixed> $visit Durable Visit row from the repository.
     */
    private function can_read_private_notes( int $actor_user_id, array $visit ): bool {
        // Clinician identity (durable ownership) + scoped capability. The
        // WordPress-global capability is no longer a precondition: a Subscriber
        // doctor holds the same scoped authority, and an explicit scoped DENY
        // still revokes it.
        return $this->owns_visit( $actor_user_id, $visit )
            && App::authorization_service()->can(
                $actor_user_id,
                (int) $visit['clinic_id'],
                RolesAndCapabilities::PRIVATE_NOTE_READ
            );
    }

    /**
     * Phase 1B acceptance Blocker 1 — resolve the active clinician profile for an
     * actor. One profile per user (`u_clinician_user`). Returns null if unlinked
     * or inactive.
     */
    private function active_clinician_id_of_user( int $actor_user_id ): ?int {
        if ( $actor_user_id <= 0 ) {
            return null;
        }

        $clinician_id = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
            [ $actor_user_id ]
        );

        return null !== $clinician_id && (int) $clinician_id > 0 ? (int) $clinician_id : null;
    }

    /**
     * Phase 1B B-01 — does this actor durably own the Visit's persisted clinician?
     *
     * A raw clinician/Visit id is never authorization authority: the Visit's stored
     * `clinician_id` is matched against an ACTIVE clinician row linked to the
     * authenticated WP user (`u_clinician_user` — one profile per user).
     *
     * @param array<string, mixed> $visit Durable Visit row from the repository.
     */
    private function owns_visit( int $actor_user_id, array $visit ): bool {
        $visit_clinician_id = (int) ( $visit['clinician_id'] ?? 0 );
        if ( $actor_user_id <= 0 || $visit_clinician_id <= 0 ) {
            return false;
        }

        return $this->is_active_clinician_of_user( $visit_clinician_id, $actor_user_id );
    }

    /**
     * Shared read-only bridge for services that must use the established
     * clinician-ownership predicate without duplicating its identity rules.
     *
     * @param array<string, mixed> $visit Durable Visit row from the repository.
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Public cross-service adapter over the established predicate.
    public function ownsVisit( int $actor_user_id, array $visit ): bool {
        return $this->owns_visit( $actor_user_id, $visit );
    }

    /**
     * Phase 1B acceptance Blocker 2 — obtain a narrow locking read of the persisted
     * clinician identity row inside an existing transaction mutation boundary.
     *
     * Lock order: prescription row -> clinician identity row.
     *
     * Validates:
     * - clinician row exists;
     * - clinician row is active (`is_active = 1`);
     * - clinician belongs to the prescription's persisted clinician identity (`id = $clinician_id`);
     * - durable `wp_user_id` matches the authenticated actor.
     *
     * Throws non-enumerating 404 (`CLINIC_NOT_FOUND`) on any mismatch with zero
     * mutation, which rolls back the enclosing transaction.
     */
    private function require_own_clinician_for_update( int $actor_user_id, int $clinician_id, string $not_found_message ): void {
        if ( $clinician_id <= 0 || $actor_user_id <= 0 ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', $not_found_message, 404 );
        }

        $clinician = $this->db->fetchRowForUpdate(
            'SELECT id, wp_user_id, is_active FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE id = %d LIMIT 1',
            [ $clinician_id ]
        );

        if ( null === $clinician
            || (int) ( $clinician['id'] ?? 0 ) !== $clinician_id
            || (int) ( $clinician['is_active'] ?? 0 ) !== 1
            || (int) ( $clinician['wp_user_id'] ?? 0 ) !== $actor_user_id
        ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', $not_found_message, 404 );
        }
    }

    /**
     * Server-derived clinician identity: an ACTIVE clinician row whose durable
     * `wp_user_id` link is exactly this authenticated user.
     */
    private function is_active_clinician_of_user( int $clinician_id, int $actor_user_id ): bool {
        if ( $clinician_id <= 0 || $actor_user_id <= 0 ) {
            return false;
        }

        $linked_id = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE id = %d AND wp_user_id = %d AND is_active = 1 LIMIT 1',
            [ $clinician_id, $actor_user_id ]
        );

        return null !== $linked_id && (int) $linked_id === $clinician_id;
    }

    /**
     * C5/C6 reuse Profile authority; adapt only the domain error type.
     *
     * @return array<string, mixed>
     */
    private function selected_visit_patient( int $wp_user_id, ?int $link_id ): array {
        try {
            // Reuse Profile's existing public resolver; no second selector policy.
            return App::patientService()->require_selected_patient( $wp_user_id, $link_id );
        } catch ( BookingException $error ) {
            throw ClinicalException::of( $error->errorCode, $error->getMessage(), $error->httpStatus, $error->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Established domain exception properties.
        }
    }

    /** Legacy C7 resolver; the Prescriptions-list contract is outside this slice. */
    private function requireOwnedPatient(int $wpUserId): int
    {
        $patientId = $this->db->fetchValue(
            'SELECT l.patient_id FROM ' . $this->db->table('cpms_patient_user_links') . ' l' .
            ' JOIN ' . $this->db->table('cpms_patients') . ' p ON p.id = l.patient_id' .
            ' WHERE l.wp_user_id = %d AND p.status = %s' .
            ' ORDER BY l.is_primary DESC, l.id ASC LIMIT 1',
            [$wpUserId, 'active']
        );
        if ($patientId === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'بیماری به این حساب متصل نیست', 404);
        }

        return (int) $patientId;
    }

    /**
     * Business-role/capability precondition (defence layer).
     *
     * Owner policy (WordPress-independent business access): a Clinic membership
     * plus the effective scoped permission of the SAME explicitly established
     * Clinic is sufficient authority. The WordPress-global capability/role stays
     * a valid LEGACY path, but it is no longer required.
     *
     * The scoped path can never widen access:
     *  - it is consulted only when the request already carries an EXPLICIT
     *    trusted scope (ScopeContext::tryGet()); the single-Clinic system
     *    resolution is never used to infer scope here;
     *  - the membership must be ACTIVE in exactly that Clinic;
     *  - the permission resolution remains DENY > GRANT > preset, and the
     *    object-level scoped guards (authorizeScoped / ownership) still run.
     */
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function scoped_membership( int $wp_user_id ): ?array
    {
        $scope = ScopeContext::tryGet();
        if ($scope === null || $scope->clinicId <= 0 || $wp_user_id <= 0) {
            return null;
        }
        $membership = (new MembershipRepository($this->db))->find_active($scope->clinicId, $wp_user_id);
        if ($membership === null) {
            return null;
        }
        return ['clinic_id' => (int) $scope->clinicId, 'membership' => $membership];
    }
    // phpcs:enable


    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function requireCap(int $wpUserId, string $cap, string $scope): void
    {
        // Scoped-first and FINAL: an ACTIVE membership of the trusted Clinic
        // decides (grant or explicit DENY), so a WordPress-global capability can
        // never override a scoped DENY. Only an actor with no membership in that
        // Clinic keeps the legacy global path.
        $scoped = $this->scoped_membership($wpUserId);
        if ($scoped !== null) {
            if (App::authorization_service()->can($wpUserId, (int) $scoped['clinic_id'], $cap)) {
                return;
            }
            throw ClinicalException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, ['scope' => $scope, 'reason' => 'scoped']);
        }
        if (user_can($wpUserId, $cap)) {
            return;
        }
        throw ClinicalException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, ['scope' => $scope]);
    }
    // phpcs:enable


    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function requireRole(int $wpUserId, string $role, string $action): void
    {
        $expected = $role === 'doctor' ? RolesAndCapabilities::ROLE_DOCTOR : RolesAndCapabilities::ROLE_SECRETARY;
        $user     = get_userdata($wpUserId);
        if ($user !== false && $user->roles !== [] && in_array($expected, $user->roles, true)) {
            return;
        }
        // Scoped path: the durable membership of the explicitly established
        // Clinic carries the required business role. A membership with another
        // role keeps failing closed, exactly as before.
        $scoped = $this->scoped_membership($wpUserId);
        if ($scoped !== null && (string) ($scoped['membership']['role_key'] ?? '') === $expected) {
            return;
        }
        // A manager who practises in this Clinic acts as doctor there.
        if ( 'doctor' === $role && null !== $scoped && App::authorization_service()->is_practising_manager( $wpUserId, (int) $scoped['clinic_id'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter naming of this method.
            return;
        }
        throw ClinicalException::of('CLINIC_PERMISSION_DENIED', "فقط {$role} می‌تواند {$action} انجام دهد", 403);
    }
    // phpcs:enable


    /**
     * @return array{wp_user_id: int, role: string}
     */
    private function actor(int $wpUserId, string $role): array
    {
        return ['wp_user_id' => $wpUserId, 'role' => $role];
    }

    /**
     * **Phase 3 Slice 5 — مجوز Clinic-scoped برای عملیات بالینی کارکنان.**
     *
     * سه شرطِ هم‌زمان: بازیگر احرازهویت‌شده + عضویت **فعالِ پایدار** در همان
     * Clinicِ شیء + دقیقاً همان مجوزِ معنایِ عملیات (`cpms_note_create`،
     * `cpms_private_note_update`، `cpms_rx_void`، `cpms_consult_reopen` … —
     * عمداً در یک mega-cap ادغام نشده است). Deny صریحِ عضویت بر grant و preset
     * غالب است؛ نقش سراسریِ وردپرس تنها لایهٔ دفاعی (`requireCap`/`requireRole`
     * که جلوی این می‌مانند) و مدیر نصب بدون عضویت، دسترسی خودکار ندارد.
     *
     * `clinic_id` مرجع **از پایداری** می‌آید (ردیف visit/note یا Clinicِ
     * تأییدشدهٔ مرز)، نه از payload و نه «اولین Clinic».
     *
     * معنای خطا (error model موجود change نمی‌کند):
     *  - نبودِ عضویت فعال / Clinic نامعتبر ⇒ `CLINIC_NOT_FOUND` (۴۰۴) + Audit —
     *    «منبعِ Clinic دیگر» و «منبعِ ناموجود» تفکیک‌ناپذیر می‌مانند؛
     *  - عضوِ فعالِ همان Clinic ولی بدون همین مجوز ⇒ `CLINIC_PERMISSION_DENIED`
     *    (۴۰۳ + نام capability) — همان کلاسِ افشای `requireCap` که امروز هست.
     *
     * این شرط **لازم** است، نه کافی: قواعدِ شیء (ویزیتِ خودش، Visibility
     * یادداشت، چرخهٔ حیات ویزیت، دلیلِ Reopen) سرِ جای خود اعمال می‌شوند.
     *
     * @throws ClinicalException
     */
    private function authorizeScoped(
        int $actorUserId,
        int $durableClinicId,
        string $permission,
        string $resourceType,
        int $resourceId,
        int $patientId = 0
    ): void {
        if ($actorUserId <= 0 || $durableClinicId <= 0) {
            $this->auditAndThrow(
                $actorUserId,
                $resourceType,
                $resourceId,
                $patientId,
                'بازیگر یا Clinic پایدارِ نامعتبر است'
            );
        }

        if (App::authorization_service()->can($actorUserId, $durableClinicId, $permission)) {
            return;
        }

        $activeMembership = (new MembershipRepository($this->db))->find_active($durableClinicId, $actorUserId);
        if ($activeMembership === null) {
            $this->auditAndThrow(
                $actorUserId,
                $resourceType,
                $resourceId,
                $patientId,
                'نبودِ عضویت فعال در Clinicِ این منبع'
            );
        }

        throw ClinicalException::of(
            'CLINIC_PERMISSION_DENIED',
            'دسترسی لازم را ندارید',
            403,
            ['capability' => $permission]
        );
    }

    /**
     * Finishing or reopening another doctor's consultation stays a permission
     * refusal, as the Visit transition guard answers it. Runs before validation,
     * so nothing about the Visit's records is revealed.
     *
     * @param array<string, mixed> $visit Durable Visit row.
     */
    private function require_own_consultation( int $actor_user_id, array $visit ): void {
        if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
            throw ClinicalException::of( 'CLINIC_PERMISSION_DENIED', 'فقط پزشک همین ویزیت می‌تواند آن را تغییر دهد', 403 );
        }
    }

    /**
     * A doctor works on the records of their own Visits; another doctor's Visit
     * is reported as not found and the attempt is audited.
     *
     * @param array<string, mixed> $visit Durable Visit row.
     */
    private function require_own_record( int $actor_user_id, array $visit ): void {
        if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
            $this->auditAndThrow( $actor_user_id, 'visit', (int) $visit['id'], (int) $visit['patient_id'], 'ویزیت یافت نشد' );
        }
    }

    /**
     * IDOR/دسترسی غیرمجاز → Audit + 404 (وجود منبع فاش نمی‌شود).
     */
    private function auditAndThrow(int $wpUserId, string $resourceType, int $resourceId, int $patientId, string $message): void
    {
        $user = get_userdata($wpUserId);
        $this->audit->log(
            'FORBIDDEN_ACCESS_ATTEMPT',
            ['wp_user_id' => $wpUserId, 'role' => ($user->roles[0] ?? 'unknown')],
            $resourceType,
            $resourceId,
            $patientId,
            null,
            null,
            ['reason' => $message]
        );
        throw ClinicalException::of('CLINIC_NOT_FOUND', $message, 404);
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function validateRxItem(array $item): array
    {
        $generic = trim((string) ($item['generic_name'] ?? ''));
        $dose = trim((string) ($item['dose'] ?? ''));
        $frequency = trim((string) ($item['frequency'] ?? ''));
        $form = (string) ($item['form'] ?? 'tablet');
        $route = (string) ($item['route'] ?? 'oral');

        if ($generic === '' || mb_strlen($generic) > 190) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'نام ژنریک دارو الزامی است (حداکثر ۱۹۰ نویسه)', 422);
        }
        if ($dose === '' || mb_strlen($dose) > 64) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'مقدار مصرف (dose) الزامی است', 422, ['generic_name' => $generic]);
        }
        if ($frequency === '' || mb_strlen($frequency) > 64) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'تکرار مصرف (frequency) الزامی است', 422, ['generic_name' => $generic]);
        }
        if (!in_array($form, self::RX_FORMS, true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'فرم دارو نامعتبر است', 422, ['form' => $form]);
        }
        if (!in_array($route, self::RX_ROUTES, true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'مسیر مصرف نامعتبر است', 422, ['route' => $route]);
        }

        $durationDays = isset($item['duration_days']) ? (int) $item['duration_days'] : null;
        if ($durationDays !== null && ($durationDays < 1 || $durationDays > 3650)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'مدت مصرف باید بین ۱ تا ۳۶۵۰ روز باشد', 422);
        }

        $drugRefId = isset($item['drug_ref_id']) ? (int) $item['drug_ref_id'] : null;
        if ($drugRefId !== null) {
            $exists = $this->db->fetchValue(
                'SELECT id FROM ' . $this->db->table('cpms_drug_reference') . ' WHERE id = %d LIMIT 1',
                [$drugRefId]
            );
            if ($exists === null) {
                throw ClinicalException::of('CLINIC_NOT_FOUND', 'داروی مرجع (drug_ref_id) یافت نشد', 404);
            }
        }

        return [
            'drug_ref_id' => $drugRefId,
            'generic_name' => $generic,
            'brand_name' => isset($item['brand_name']) ? mb_substr(trim((string) $item['brand_name']), 0, 190) : null,
            'strength' => isset($item['strength']) ? mb_substr(trim((string) $item['strength']), 0, 64) : null,
            'form' => $form,
            'dose' => $dose,
            'frequency' => $frequency,
            'route' => $route,
            'duration_days' => $durationDays,
            'instructions' => isset($item['instructions']) ? mb_substr(trim((string) $item['instructions']), 0, 500) : null,
            'source' => 'manual',
        ];
    }

    // ================= Helpers — Presentation =================

    /**
     * @param array<string, mixed> $patient
     *
     * @return array<string, mixed>
     */
    private function patientMedicalView(array $patient): array
    {
        return [
            'id' => (int) $patient['id'],
            'mrn' => (string) $patient['mrn'],
            'full_name' => trim($patient['first_name'] . ' ' . $patient['last_name']),
            'gender' => (string) $patient['gender'],
            'birth_date' => $patient['birth_date'],
            'age' => $patient['birth_date'] !== null ? $this->ageFromBirthDate((string) $patient['birth_date']) : null,
            'blood_group' => $patient['blood_group'],
            'allergies' => [
                'medication' => $this->decodeJson($patient['medication_allergies'] ?? null),
                'other' => $this->decodeJson($patient['other_allergies'] ?? null),
            ],
            'chronic_conditions' => $this->decodeJson($patient['chronic_conditions'] ?? null),
            'current_medications' => $this->decodeJson($patient['current_medications'] ?? null),
            'medical_history' => $patient['medical_history'],
            'surgery_history' => $patient['surgery_history'],
        ];
    }

    /**
     * نتیجه جستجوی یادداشت (E18) — Snippet کوتاه، بدون متن کامل (کمترین افشا).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentSearchHit(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'visit_id' => (int) $row['visit_id'],
            'patient_id' => (int) $row['patient_id'],
            'category' => (string) $row['category'],
            'visibility' => (string) $row['visibility'],
            'snippet' => mb_substr((string) $row['content_text'], 0, 120),
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $note
     *
     * @return array<string, mixed>
     */
    private function presentNote(array $note): array
    {
        return [
            'id' => (int) $note['id'],
            'visit_id' => (int) $note['visit_id'],
            'category' => (string) $note['category'],
            'visibility' => (string) $note['visibility'],
            'content_text' => (string) $note['content_text'],
            'version' => (int) $note['version'],
            'change_reason' => $note['change_reason'],
            'created_by_wp_user_id' => (int) $note['created_by_wp_user_id'],
            'updated_by_wp_user_id' => $note['updated_by_wp_user_id'] !== null ? (int) $note['updated_by_wp_user_id'] : null,
            'created_at' => (string) $note['created_at'],
            'updated_at' => (string) $note['updated_at'],
        ];
    }

    /**
     * Location timezone as operational truth for prescription datetimes.
     *
     * @param array<string, mixed> $rx
     */
    private function resolve_location_timezone( array $rx ): string {
        $tz = isset( $rx['location_timezone'] ) ? trim( (string) $rx['location_timezone'] ) : '';
        if ( $tz === '' ) {
            $loc_id = ! empty( $rx['location_id'] ) ? (int) $rx['location_id'] : 0;
            if ( $loc_id <= 0 && ! empty( $rx['visit_id'] ) ) {
                $loc_id = (int) $this->db->fetchValue(
                    'SELECT location_id FROM ' . $this->db->table( 'cpms_visits' ) . ' WHERE id = %d',
                    [ (int) $rx['visit_id'] ]
                );
            }
            if ( $loc_id > 0 ) {
                $tz = trim(
                    (string) $this->db->fetchValue(
                        'SELECT timezone FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d',
                        [ $loc_id ]
                    )
                );
            }
        }

        if ( $tz === '' || ! in_array( $tz, timezone_identifiers_list(), true ) ) {
            throw ClinicalException::of( 'CLINIC_LOCATION_TIMEZONE_INVALID', 'منطقه زمانی معتبر برای شعبه نسخه یافت نشد', 500 );
        }

        return $tz;
    }

    /**
     * Build display-only dates from the already-authorized record items. The
     * item arrays stay unchanged; no additional clinical rows are fetched.
     *
     * @param array<string, mixed> $record Authorized canonical record.
     * @return array<string, array<int, array<string, string>>>
     */
    private function record_date_presentation( array $record, string $location_tz ): array {
        $presentation = [
            'recommendations' => [],
            'follow_ups'      => [],
            'files'           => [],
        ];
		foreach ( $record['recommendations'] as $item ) {
			$rec_created    = (string) $item['created_at'];
			$raw_rec_jalali = $this->format_utc_to_jalali( $rec_created, $location_tz );

			$presentation['recommendations'][ (int) $item['id'] ] = [
				'created_at_jalali' => PersianDigits::digits( $raw_rec_jalali ),
			];
		}
		foreach ( $record['follow_ups'] as $item ) {
			$date = (string) ( $item['suggested_date'] ?? '' );
			try {
				$jalali = '' !== $date ? Jalali::format_display_ymd( $date ) : '';
			} catch ( \DomainException $e ) {
				$jalali = '';
			}
			$presentation['follow_ups'][ (int) $item['id'] ] = [
				'suggested_date_jalali' => $jalali,
			];
		}
		foreach ( $record['files'] as $item ) {
			$file_created    = (string) $item['created_at'];
			$raw_file_jalali = $this->format_utc_to_jalali( $file_created, $location_tz );

			$presentation['files'][ (int) $item['id'] ] = [
				'created_at_jalali' => PersianDigits::digits( $raw_file_jalali ),
			];
		}
        return $presentation;
    }

    /**
     * Convert UTC instant to Location-local datetime first, then format local date as Jalali.
     */
    private function format_utc_to_jalali( string $utc_datetime, string $location_tz ): string {
        if ( $utc_datetime === '' ) {
            return '';
        }
        $tz = new \DateTimeZone( $location_tz );
        $dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s.u', $utc_datetime, new \DateTimeZone( 'UTC' ) );
        if ( $dt === false ) {
            $clean = explode( '.', $utc_datetime )[0];
            $dt    = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $clean, new \DateTimeZone( 'UTC' ) );
        }
        if ( $dt === false ) {
            try {
                $dt = new \DateTimeImmutable( $utc_datetime, new \DateTimeZone( 'UTC' ) );
            } catch ( \Exception $e ) {
                return '';
            }
        }

        $local = $dt->setTimezone( $tz );

        return Jalali::formatYmd( $local->format( 'Y-m-d' ) );
    }

    /**
     * @param array<string, mixed>      $rx
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve existing method name.
    private function presentPrescription( array $rx, array $items ): array {
        $location_tz       = $this->resolve_location_timezone( $rx );
        $created_at_jalali = $this->format_utc_to_jalali( (string) $rx['created_at'], $location_tz );

        return [
            'id'                            => (int) $rx['id'],
            'prescription_number'           => (string) $rx['prescription_number'],
            'visit_id'                      => (int) $rx['visit_id'],
            'status'                        => (string) $rx['status'],
            'is_patient_visible'            => (int) $rx['is_patient_visible'] === 1,
            'void_reason'                   => $rx['void_reason'] ?? null,
            'correction_of_prescription_id' => $rx['correction_of_prescription_id'] !== null ? (int) $rx['correction_of_prescription_id'] : null,
            'finalized_at'                  => $rx['finalized_at'] ?? null,
            'created_at'                    => (string) $rx['created_at'],
            'created_at_jalali'             => $created_at_jalali,
            'items'                         => array_map(
                static fn ( array $i ): array => [
                    'id'            => (int) $i['id'],
                    'drug_ref_id'   => $i['drug_ref_id'] !== null ? (int) $i['drug_ref_id'] : null,
                    'generic_name'  => (string) $i['generic_name'],
                    'brand_name'    => $i['brand_name'],
                    'strength'      => $i['strength'],
                    'form'          => (string) $i['form'],
                    'dose'          => (string) $i['dose'],
                    'frequency'     => (string) $i['frequency'],
                    'route'         => (string) $i['route'],
                    'duration_days' => $i['duration_days'] !== null ? (int) $i['duration_days'] : null,
                    'instructions'  => $i['instructions'],
                ],
                $items
            ),
        ];
    }

    /**
     * @param array<string, mixed> $rec
     *
     * @return array<string, mixed>
     */
    private function presentRecommendation(array $rec): array
    {
        return [
            'id' => (int) $rec['id'],
            'visit_id' => (int) $rec['visit_id'],
            'type' => (string) $rec['type'],
            'text' => (string) $rec['text'],
            'is_patient_visible' => (int) $rec['is_patient_visible'] === 1,
            'created_at' => (string) $rec['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $fu
     *
     * @return array<string, mixed>
     */
    private function presentFollowUp(array $fu): array
    {
        return [
            'id' => (int) $fu['id'],
            'visit_id' => (int) $fu['visit_id'],
            'is_needed' => (int) $fu['is_needed'] === 1,
            'suggested_date' => $fu['suggested_date'],
            'interval_days' => $fu['interval_days'] !== null ? (int) $fu['interval_days'] : null,
            'reason' => $fu['reason'],
            'status' => (string) $fu['status'],
            'created_at' => (string) $fu['created_at'],
        ];
    }

    /**
     * @return list<mixed>|null
     */
    private function decodeJson(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function ageFromBirthDate(string $birthDate): ?int
    {
        $ts = strtotime($birthDate);
        if ($ts === false) {
            return null;
        }

        return max(0, (int) floor((time() - $ts) / (365.2425 * 86400)));
    }

    private function isValidDate(string $date): bool
    {
        $d = \DateTime::createFromFormat('Y-m-d', $date);

        return $d !== false && $d->format('Y-m-d') === $date;
    }
}
