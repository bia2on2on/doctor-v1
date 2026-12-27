<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinical;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\MedicalFileRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Storage\LocalFileStorage;
use ClinicCore\Settings\Settings;
use ClinicCore\Settings\SettingsFactory;
use Closure;

/**
 * سرویس فایل‌های پزشکی (F5) — E16/E17 (کارکنان) + C3/C4 (بیمار).
 *
 * Security Baseline (file-storage.md / FR-13.x):
 *  - **F-3:** اعتبارسنجی MIME واقعی با finfo (نه Extension) + تطابق
 *    Extension↔MIME از Whitelist + سقف حجم (Setting `files.max_upload_bytes`،
 *    پیش‌فرض 20) → عدم انطباق = `CLINIC_FILE_INVALID` بدون ذخیره.
 *  - **F-1:** خروجی فقط از Stream مجوزیافته؛ نام ذخیره تصادفی (F-2).
 *  - **F-4:** هر خواندن doctor_private/lab_result → Audit FILE_READ.
 *  - **F-5:** حذف = Soft Delete (سرویسی؛ Endpoint در قرارداد نیست).
 *  - **P-8:** بیمار فقط فایل‌های خودش (Ownership)؛ منشی فقط patient_visible.
 *  - **C6-F (Tenant):** خواندن/فهرست/نوشتن/حذف توسط کارکنان فقط داخل
 *    Clinic مورد اجازه (context موثق). مسیرهای stream/list در trusted-boundary
 *    skip list هستند (چون به بیمار هم سرویس می‌دهند)، پس predicate پایین
 *    **زیر مرز REST** اعمال می‌شود؛ بودن context غیرمشخص = رد (Fail‑Closed).
 *    رد = همان 404 امن (بدون افشای وجود و بدون هیچ بایت محتوا).
 */
final class MedicalFileService
{
    /** Whitelist MIME ↔ Extension (FR-13.1 — PDF/تصویر/اسکن/سند). */
    private const ALLOWED_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const CATEGORIES = ['lab_result', 'image', 'scan', 'document', 'other'];

    /**
     * فهرستِ امنِ نوع‌ها — تنها منبعِ حقیقت برای «چه نوعی اصلاً مجاز است».
     *
     * `PracticeFileSettingsService` زیرمجموعهٔ انتخابیِ هر مطب را از همین فهرست
     * می‌سازد، پس هیچ تنظیمی نمی‌تواند نوعی بیرون از این چهار مورد را فعال کند.
     *
     * @return array<string, string> MIME => پسوند
     */
    public static function safe_types(): array {
        return self::ALLOWED_TYPES;
    }

    /**
     * @param Closure(int): LocalFileStorage $storageResolver مسیرِ ذخیره از Settingِ
     *        per-Clinic `files.storage_path` می‌آید؛ برای Clinicِ **صریحِ** هر
     *        عملیات صدا زده می‌شود، نه در زمانِ ساخت (الگوی SmsService). ساختِ این
     *        سرویس در `rest_api_init` انجام می‌شود — پیش از برقراری هر Scope‌ای.
     */
    public function __construct(
        private readonly MedicalFileRepository $files,
        private readonly Closure $storageResolver,
        private readonly SettingsFactory $settingsFactory,
        private readonly AuditLogger $audit,
        private readonly PracticeFileSettingsService $file_settings
    ) {
    }

    /**
     * تنظیماتِ فایلِ همین مطب — سقفِ حجمِ مؤثر و نوع‌های مجازِ انتخابی.
     *
     * وابستگی صریح است (تنها جای ساخت، `App::medicalFileService()` است) تا این
     * کلاس هیچ‌گاه تنظیمات را از Clinicِ محیطی نخواند.
     */
    private function file_settings(): PracticeFileSettingsService {
        return $this->file_settings;
    }

    /**
     * ذخیره‌سازِ یک Clinicِ **صریح و معتبر** — در زمانِ عملیات حل می‌شود.
     *
     * مسیرِ ذخیره از Settingِ per-Clinic `files.storage_path` می‌آید، پس باید از
     * Clinicِ **مالکِ همان عملیات** خوانده شود (ردیفِ پایدارِ فایل / بیمار که
     * چند خط بالاتر در برابر Clinicِ معتبر سنجیده شده) — نه از یک Clinicِ محیطی.
     */
    private function storageFor(int $clinicId): LocalFileStorage
    {
        return ($this->storageResolver)($clinicId);
    }

    /**
     * پیکربندیِ یک Clinicِ **صریح و معتبر** (همان منبعِ storageFor).
     */
    private function settingsFor(int $clinicId): Settings
    {
        return $this->settingsFactory->forClinic($clinicId);
    }

    // ================= E16 — آپلود کارکنان =================

    /**
     * آپلود کارکنان (منشی/پزشک — cap `cpms_file_upload`).
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file از $_FILES
     * @return array<string, mixed>
     */
    public function upload(
        int $actorUserId,
        array $file,
        int $patientId,
        ?int $visitId = null,
        string $category = 'other',
        string $visibility = 'patient_visible'
    ): array {
        // Scoped authority (ACTIVE membership + cpms_file_upload in the durable
        // Clinic of the target) is established inside store(); no WordPress-global
        // capability is required here.
        $clinic = $this->patientClinicId( $patientId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
        if ( $clinic > 0 ) {
            $this->assert_own_record( $actorUserId, $clinic, $patientId, $visitId, 'patient', $patientId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
        }

        return $this->store($actorUserId, 'staff', $file, $patientId, $visitId, $category, $visibility);
    }

    // ================= C3 — آپلود بیمار (Ownership) =================

    /**
     * آپلود بیمار (C3) — Phase 9 Slice 7: انتخاب رکورد با همان سیاستِ
     * `PatientService::require_selected_patient` (پروفایل/ویزیت/نسخه):
     * ۰ رکورد فعال ⇒ 404 کانونیک؛ ۱ رکورد ⇒ حل خودکار؛ N>1 بدون `link_id` ⇒
     * 422 `CLINIC_SELECTION_REQUIRED`؛ `link_id` خارجی/غیرفعال/ناموجود ⇒ 404
     * غیرقابل‌شمارش؛ هرگز fallback به رکورد اصلی/اول. `patient_id` مسیر فقط
     * هویتِ شیء است و باید با رکوردِ حل‌شدهٔ سروری بخواند — هیچ‌وقت مجوز نیست.
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- نام عمومی تثبیت‌شدهٔ C3 (قرارداد پیش از Slice 7؛ بدنه و امضا سبک وردپرس).
    public function patientUpload( int $wp_user_id, array $file, int $patient_id, string $category = 'other', ?int $link_id = null ): array {
        $selected = $this->selected_patient( $wp_user_id, $link_id );
        $this->require_selected_path_patient( $selected, $patient_id );

        // آپلود بیمار همیشه patient_visible (بازبینی پزشک بعدی)
        return $this->store( $wp_user_id, 'patient', $file, $patient_id, null, $category, 'patient_visible', $selected );
    }

    // ================= C4/E7 — فهرست =================

    /**
     * فهرست برای بیمار (C4 — Ownership + فقط patient_visible) — Phase 9 Slice 7:
     * همان قرارداد انتخابِ C3 (بالا). نمایشِ جلالی فقط وقتی مسیرِ موثقِ
     * `visit_id → Visit → Location → IANA timezone` برقرار باشد (fail-closed).
     *
     * @return list<array<string, mixed>>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- نام عمومی تثبیت‌شدهٔ C4 (قرارداد پیش از Slice 7؛ بدنه و امضا سبک وردپرس).
    public function patientFiles( int $wp_user_id, int $patient_id, ?int $link_id = null ): array {
        $selected = $this->selected_patient( $wp_user_id, $link_id );
        $this->require_selected_path_patient( $selected, $patient_id );

        $rows   = $this->files->forPatient( $patient_id, true );
        $jalali = $this->jalali_display_map( $rows );

        return array_map(
            fn ( array $row ) => $this->presentFile( $row, $jalali[ (int) $row['id'] ] ?? null ),
            $rows
        );
    }

    /**
     * فهرست برای کارکنان (E7/داشبورد) — منشی: patient_visible؛ پزشک: همه.
     *
     * @return list<array<string, mixed>>
     */
    public function staffFiles(int $actorUserId, int $patientId): array
    {
        // Scoped authority is established below on the durable Clinic of the patient.
        // C6-F: فهرست هم Tenant‑aware است (بیمار Clinic دیگر فهرست نمی‌شود)
        $durableClinicId = $this->patientClinicId($patientId);
        $this->assertStaffClinic($actorUserId, $durableClinicId, 'patient', $patientId);
        // Phase 3 Slice 5 — فهرست هم با مجوز Clinic-scoped روی Clinicِ پایدار
        $this->authorizeScoped(
            $actorUserId,
            $durableClinicId,
            RolesAndCapabilities::FILE_READ,
            'patient',
            $patientId
        );
        $this->assert_own_record( $actorUserId, $durableClinicId, $patientId, null, 'patient', $patientId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
            // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        $onlyVisible = ! $this->can_see_private( $actorUserId, $durableClinicId );
            // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host parameters.
        $rows = $this->files->forPatient( $patientId, $onlyVisible );
        $rows = array_values(
            array_filter(
                $rows,
                function ( array $row ) use ( $actorUserId, $durableClinicId ): bool {
                    if ( (int) ( $row['clinic_id'] ?? 0 ) !== $durableClinicId ) {
                        return false;
                    }
                    if ( ! $this->owns_record( $actorUserId, $durableClinicId, (int) $row['patient_id'], (int) ( $row['visit_id'] ?? 0 ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
                        return false;
                    }
                    if ( (string) ( $row['visibility'] ?? '' ) === 'doctor_private' ) {
                        return $this->ownsPrivateFile( $actorUserId, $row );
                    }

                    return true;
                }
            )
        );

        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

        return array_map( [ $this, 'presentFile' ], $rows );
    }

    // ================= E17 — Stream مجوزیافته =================

    /**
     * خواندن مجاز فایل — کنترل سه‌لایه: Capability + Data-Access + Visibility.
     *
     * @return array{content: string, mime_type: string, size: int, original_filename: string}
     */
    public function stream(int $actorUserId, int $fileId): array
    {
        $row = $this->files->find($fileId);
        if ($row === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'فایل یافت نشد', 404);
        }

        // Role and ownership come from DURABLE data, not a WordPress role: the
        // membership of this file's Clinic classifies a Subscriber exactly like
        // the equivalent staff member, and the clinician identity (not a WP
        // role) decides who is a doctor. Capability, visibility and scope checks
        // below are unchanged and still decide.
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- established camelCase host variables; security, SQL, i18n and escaping sniffs stay active
        $user = get_userdata($actorUserId);
        $roles = $user === false ? [] : (array) $user->roles;
        $membership = ( new MembershipRepository( App::db() ) )->find_active( (int) $row['clinic_id'], $actorUserId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        $role_key = (string) ( $membership['role_key'] ?? '' );
        $linked_clinician = null !== App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table name + prepared placeholder.
            [ $actorUserId ]
        );
        $isDoctor = RolesAndCapabilities::ROLE_DOCTOR === $role_key || $linked_clinician;
        $isSecretary = RolesAndCapabilities::ROLE_SECRETARY === $role_key;
        $isPatient = RolesAndCapabilities::ROLE_PATIENT === $role_key
            || in_array(RolesAndCapabilities::ROLE_PATIENT, $roles, true);

    // phpcs:enable
        if ($isPatient) {
            // P-8 + Phase 9 Slice 7 — مجوز بر پایهٔ **عضویت پایدار + دو اثبات**: فایل باید
            // patient_visible و بدون حذف باشد و patient_id آن به رکوردِ بیمارِ
            // فعالی تعلق داشته باشد که با لینک بالینی identity-aware و اثبات جلسهٔ
            // دو-فاکتوره به کاربرِ جاری متصل است.
            $patient_id = (int) $row['patient_id'];
            $clinic_id  = (int) $row['clinic_id'];
            $membership = $this->patient_record_linked_to_user( $actorUserId, $patient_id, $clinic_id ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- پارامتر قدیمیِ متدِ میزبان.
                && \ClinicCore\Application\Auth\PatientAccess::LEVEL_FULL === App::patient_access()->level( $actorUserId, $patient_id, $clinic_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- پارامتر قدیمیِ متدِ میزبان.
            if ( (string) $row['visibility'] !== 'patient_visible' || ! $membership ) {
                $this->auditAndThrow($actorUserId, 'file', $fileId, 'دسترسی به این فایل مجاز نیست', 'فایل یافت نشد');
            }
        } elseif ($isDoctor) {
            // The final decider is assertStaffFileReadable (scoped cpms_file_read on
            // the durable Clinic of the file, before any disk read).
            // پزشک: هر Visibility (ماتریس 4.3) — اما فقط داخل Clinic context
            $this->assertStaffFileReadable($actorUserId, $row, $fileId);
        } elseif ($isSecretary) {
            // Scoped cpms_file_read is established by assertStaffFileReadable below.
            // منشی: فقط patient_visible (ماتریس 4.2 — Doctor Private ❌). این قاعدهٔ
            // Visibility **مستقل از مجوز** است؛ grant صریحِ FILE_READ هرگز
            // doctor_private را باز نمی‌کند (Phase 3 Slice 5 — لازم، نه کافی).
            if ((string) $row['visibility'] !== 'patient_visible') {
                $this->auditAndThrow($actorUserId, 'file', $fileId, 'دسترسی به این فایل مجاز نیست', 'فایل یافت نشد');
            }
            $this->assertStaffFileReadable($actorUserId, $row, $fileId);
        } else {
            $this->auditAndThrow($actorUserId, 'file', $fileId, 'دسترسی به این فایل مجاز نیست', 'فایل یافت نشد');
        }

        // Clinicِ فایل (ردیفِ پایدار) — که در بالا در برابر Clinicِ معتبر سنجیده شد.
        // شکستِ زیرساختِ ذخیره‌سازی (مثل CLINIC_STORAGE_NOT_WRITABLE): یک ردیفِ
        // Operational Log با Contextِ اسکالر + پاسخِ فارسیِ قابلِ اقدام (500)؛
        // مسیرِ فایل‌سیستم فقط در لاگ می‌ماند و Fail-Closed دست‌نخورده است.
        // فراخوانیِ legacy بدونِ تغییرِ معنایی است؛ فقط داخلِ try نشسته.
        try {
            $content = $this->storageFor( (int) $row['clinic_id'] )
                ->read( (string) $row['storage_path'] );
        } catch ( \Throwable $e ) {
            $context = FileStorageFailure::op_context( 'files', $e );
            App::op()->error( FileStorageFailure::OP_EVENT, $context );
            throw FileStorageFailure::client_exception( 'باز کردن فایل انجام نشد' );
        }
        if ($content === null) {
            // Metadata هست ولی فایل فیزیکی گم شده — نباید URL خطا را فاش کند
            error_log('[CPMS][MedicalFileService] physical file missing for attachment ' . $fileId);
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'فایل یافت نشد', 404);
        }

        // F-4: Audit هر خواندن حساس (doctor_private یا lab_result)
        if ((string) $row['visibility'] === 'doctor_private' || (string) $row['category'] === 'lab_result') {
            $this->audit->log(
                'FILE_READ',
                $this->actor($actorUserId),
                'file',
                $fileId,
                (int) $row['patient_id'],
                null,
                null,
                ['visibility' => (string) $row['visibility'], 'category' => (string) $row['category']],
                (int) $row['clinic_id']
            );
        }

        return [
            'content' => $content,
            'mime_type' => (string) $row['mime_type'],
            'size' => (int) $row['file_size'],
            'original_filename' => (string) $row['original_filename'],
        ];
    }

    /**
     * Three-stage license seam for uploads (design §7.3 clinical-file-upload row).
     * The decision uses a server-derived VisitLicenseContext; a missing visit row
     * yields an unopened context (fail-closed at/after T0).
     */
    private function assert_upload_allowed( ?int $visit_id ): void {
        $license_context = [ 'visit_id' => (int) ( $visit_id ?? 0 ) ];
        if ( $visit_id !== null && $visit_id > 0 ) {
            $visit = \ClinicCore\Bootstrap\App::db()->fetchRow(
                'SELECT * FROM ' . \ClinicCore\Bootstrap\App::db()->table( 'cpms_visits' ) . ' WHERE id = %d LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                [ $visit_id ]
            );
            if ( is_array( $visit ) ) {
                $license_context = \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit );
            }
        }
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_FILE_UPLOAD, $license_context );
        if ( ! $decision->allowed ) {
            throw ClinicalException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازه آپلود فایل را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند', 503 );
        }
    }

    // ================= Soft Delete (سرویسی — F-5) =================

    public function softDelete(int $actorUserId, int $fileId): void
    {
        // Scoped authority (cpms_file_upload on the durable Clinic of the file) is
        // established below, before any write.
        $row = $this->files->find($fileId);
        if ($row === null) {
            throw ClinicalException::of('CLINIC_NOT_FOUND', 'فایل یافت نشد', 404);
        }
        // C6-F: حذف (موتیشن) هم فقط داخل Clinic context موثق
        $durableClinicId = (int) $row['clinic_id'];
        $this->assertStaffClinic($actorUserId, $durableClinicId, 'file', $fileId);
        // Phase 3 Slice 5 — مجوز Clinic-scoped پیش از هر نوشتن روی ردیف
        $this->authorizeScoped(
            $actorUserId,
            $durableClinicId,
            RolesAndCapabilities::FILE_UPLOAD,
            'file',
            $fileId
        );
        $this->assert_own_record( $actorUserId, $durableClinicId, (int) $row['patient_id'], isset( $row['visit_id'] ) ? (int) $row['visit_id'] : null, 'file', $fileId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host parameters.
        if (
            (string) ( $row['visibility'] ?? '' ) === 'doctor_private'
            && ! $this->ownsPrivateFile( $actorUserId, $row )
        ) {
            $this->auditAndThrow(
                $actorUserId,
                'file',
                $fileId,
                'actor does not own the private-file Visit',
                'فایل یافت نشد'
            );
        }
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        // D6 audit atomicity: the soft-delete marker and its mandatory audit
        // commit/roll back together — no un-audited deletion can survive.
        $actor_user_id = (int) func_get_arg( 0 );
        $file_id       = (int) func_get_arg( 1 );

        App::db()->transactional(
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local imported into the boundary.
            function () use ( $file_id, $actor_user_id, $row, $durableClinicId ): void {
                $this->files->softDelete( $file_id );
                $this->audit->log(
                    'FILE_SOFT_DELETED',
                    $this->actor( $actor_user_id ),
                    'file',
                    $file_id,
                    (int) $row['patient_id'],
                    [ 'deleted_at' => null ],
                    [ 'deleted_at' => 'now' ],
                    [ 'original_filename' => (string) $row['original_filename'] ],
                    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
                    $durableClinicId
                );
            }
        );
    }

    // ================= Helpers — Validation و ذخیره =================

    /**
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     *
     * @return array<string, mixed>
     */
    private function store(
        int $actorUserId,
        string $via,
        array $file,
        int $patientId,
        ?int $visitId,
        string $category,
        string $visibility,
        ?array $selected_patient = null
    ): array {
        // Three-stage license (design §7.3 clinical-file-upload row; Decision 3):
        // Stage 2 preserves existing upload behavior; Stage 3 requires an
        // already-opened Visit (created_at < T1, active, non-terminal) — the
        // safe-finish lane above — and denies uploads otherwise. Records stay readable.
        $this->assert_upload_allowed( $visitId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing camelCase local
        if (!in_array($category, self::CATEGORIES, true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'دسته‌بندی فایل نامعتبر است', 422, ['category' => $category]);
        }
        if (!in_array($visibility, ['patient_visible', 'doctor_private'], true)) {
            throw ClinicalException::of('CLINIC_VALIDATION_FAILED', 'سطح دسترسی فایل نامعتبر است', 422, ['visibility' => $visibility]);
        }
        // FIX 2 — Subscriber Doctor private upload: the premature WordPress-global
        // `ROLE_DOCTOR` check is removed. `doctor_private` authority is instead
        // established via explicit trusted Clinic scope, active clinician identity
        // in the correct Organization/Clinic, and effective scoped `FILE_UPLOAD` +
        // `PRIVATE_NOTE_CREATE` (plus clinical privacy/audit) inside
        // `assertPrivateFileUploadAuthority()` below — Subscriber Doctors with an
        // ACTIVE clinic membership and clinician row now succeed; non-clinicians
        // still fail via Visit-ownership.

        // Private attachment authority is resolved before even validating/opening
        // the presented temp path: the Visit and active clinician identity are the
        // durable source of ownership, never the uploader id.
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase store parameters.
        $patientClinicId = 0;
        if ( $visibility === 'doctor_private' ) {
            $patientClinicId = $this->patientClinicId( $patientId );
            if ( $patientClinicId === 0 ) {
                throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
            }
            $this->assertPrivateFileUploadAuthority(
                $actorUserId,
                $patientClinicId,
                $patientId,
                $visitId
            );
        }
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

        // P2-028: خطای خودِ PHP برای حجم ( UPLOAD_ERR_INI_SIZE / UPLOAD_ERR_FORM_SIZE )
        // باید **پیش از** بررسیِ tmp_name تشخیص داده شود: وقتی PHP آپلود را به‌خاطر
        // upload_max_filesize رد می‌کند، tmp_name خالی است و تا امروز همان‌جا پیامِ
        // گمراه‌کنندهٔ «فایلی برای ذخیره دریافت نشد» ساخته می‌شد (یافتهٔ ثبت‌شده در
        // docs/v1.1-backlog.md). خودِ خطا اینجا نگه داشته می‌شود و پس از روشن‌شدنِ
        // Clinic — که سقف، تنظیمِ per-Clinic است — با نامِ سقفِ واقعی گزارش می‌شود.
        $upload_error      = (int) ( $file['error'] ?? 0 );
        $php_size_rejected = UPLOAD_ERR_INI_SIZE === $upload_error || UPLOAD_ERR_FORM_SIZE === $upload_error;
        $tmp               = (string) ( $file['tmp_name'] ?? '' );
        $tmp_usable        = '' !== $tmp && ( is_uploaded_file( $tmp ) || is_file( $tmp ) );
        if ( ! $tmp_usable && ! $php_size_rejected ) {
            throw ClinicalException::of( 'CLINIC_FILE_INVALID', 'فایلی برای ذخیره دریافت نشد', 400 );
        }
        if ( UPLOAD_ERR_OK !== $upload_error && ! $php_size_rejected ) {
            throw ClinicalException::of( 'CLINIC_FILE_INVALID', 'آپلود فایل با خطا مواجه شد', 400 );
        }

        // Clinicِ فایل = Clinicِ بیمار (relation). این lookup اینجا لازم است چون
        // سقفِ حجم یک Settingِ per-Clinic است و باید از Clinicِ مالکِ همین عملیات
        // خوانده شود؛ در نبودِ بیمار، درخواست با 404 رد می‌شود.
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase store parameters.
        if ( $patientClinicId === 0 ) {
            $patientClinicId = $this->patientClinicId( $patientId );
            if ( $patientClinicId === 0 ) {
                throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
            }
        }
        // aliasِ snake_case برای مرزِ ذخیره‌سازیِ پایین‌تر: همان مقداری که اینجا
        // محاسبه و با ۴۰۴ حراست شده است؛ خواندنِ متغیرِ camelCase در همین ناحیهٔ
        // سرکوبِ تثبیت‌شده می‌ماند تا نه lookupِ دومی لازم باشد نه ignoreِ تازه‌ای.
        $patient_clinic_id = (int) $patientClinicId;
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

        // P2-028: حالا که Clinicِ مالک روشن است، خطای حجمِ PHP با نامِ سقفِ واقعی گزارش می‌شود.
        // کد (CLINIC_FILE_INVALID) و وضعیت (۴۰۰) دقیقاً همان‌های پیشین‌اند.
        if ( $php_size_rejected ) {
            $ini_limit = $this->file_settings()->effective_max_bytes( $patient_clinic_id );
            throw ClinicalException::of(
                'CLINIC_FILE_INVALID',
                PracticeFileSettingsService::limit_message( $ini_limit ),
                400,
                [
                    'max_mb'       => (int) ( $ini_limit['bytes'] / 1048576 ),
                    'max_bytes'    => $ini_limit['bytes'],
                    'limited_by'   => $ini_limit['limited_by'],
                    'upload_error' => $upload_error,
                ]
            );
        }

        // F-3: حجم (سقف از Settingِ Clinicِ مالک)
        // P2-028: «سقفِ آپلود = کوچک‌ترِ مقدارِ مطب و سقفِ میزبان؛ پیام، سقفِ واقعی را
        // نام می‌برد.» پیش از این، مقدارِ مطب بدونِ سنجش با upload_max_filesize خوانده
        // می‌شد و فایلِ بزرگ‌تر از سقفِ PHP با پیامِ گمراه‌کنندهٔ «دریافت نشد» رد می‌شد.
        $effective_limit = $this->file_settings()->effective_max_bytes( $patient_clinic_id );
        $max_bytes       = (int) $effective_limit['bytes'];
        $size            = (int) ( $file['size'] ?? 0 );
        if ( $size <= 0 || $size > $max_bytes ) {
            throw ClinicalException::of(
                'CLINIC_FILE_INVALID',
                PracticeFileSettingsService::limit_message( $effective_limit ),
                400,
                [
                    'max_mb'     => (int) ( $max_bytes / 1048576 ),
                    'max_bytes'  => $max_bytes,
                    'limited_by' => $effective_limit['limited_by'],
                ]
            );
        }

        $content = file_get_contents($tmp);
        if ($content === false) {
            throw ClinicalException::of('CLINIC_FILE_INVALID', 'خواندن فایل ممکن نشد', 400);
        }

        // F-3: MIME واقعی با finfo + تطابق Extension
        $mime = $this->sniffMime($content);
        // P2-028: مطب می‌تواند از فهرستِ امن، زیرمجموعه‌ای را انتخاب کند. انتخاب،
        // هرگز فهرست را بازتر نمی‌کند ( normalize_type_selection همیشه اشتراک با
        // ALLOWED_TYPES است ) و همین‌جا، سمتِ سرور، اعمال می‌شود.
        $allowed_types = $this->file_settings()->allowed_types( $patient_clinic_id );
        if ( null !== $mime && ! isset( $allowed_types[ strtolower( $mime ) ] ) ) {
            throw ClinicalException::of(
                'CLINIC_FILE_INVALID',
                'نوع فایل مجاز نیست (' . implode( '/', array_values( $allowed_types ) ) . ')',
                400,
                [
                    'detected_mime' => $mime,
                    'allowed_types' => array_values( $allowed_types ),
                ]
            );
        }
        if ($mime === null || !isset(self::ALLOWED_TYPES[$mime])) {
            throw ClinicalException::of('CLINIC_FILE_INVALID', 'نوع فایل مجاز نیست (PDF/JPG/PNG/WEBP)', 400, ['detected_mime' => $mime]);
        }
        $extension = self::ALLOWED_TYPES[$mime];
        $declaredName = (string) ($file['name'] ?? 'file');
        if (!preg_match('/\.' . $extension . '$/i', $declaredName)) {
            throw ClinicalException::of(
                'CLINIC_FILE_INVALID',
                'پسوند فایل با محتوای آن نمی‌خواند',
                400,
                ['expected_extension' => $extension, 'filename' => mb_substr($declaredName, 0, 100)]
            );
        }

        // C6: کلینیک فایل = کلینیک بیمار (relation) — بیمار در بالا verify شد.
        // C6-F: نوشتن هم Relation‑based — بیمار باید داخل Clinic مورد اجازه
        // باشد؛ این بررسی پیش از هر نوشتن روی دیسک انجام می‌شود.
        if ($via === 'staff') {
            $this->assertStaffClinic($actorUserId, $patientClinicId, 'patient', $patientId);
            // Phase 3 Slice 5 — نوشتن هم با مجوز Clinic-scoped روی Clinicِ
            // پایدارِ بیمار، **پیش از** storage->store() (رد ⇒ هیچ بایتی روی
            // دیسک و هیچ ردیفی در cpms_medical_attachments نمی‌نشیند).
            $this->authorizeScoped(
                $actorUserId,
                $patientClinicId,
                RolesAndCapabilities::FILE_UPLOAD,
                'patient',
                $patientId
            );
            // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
            // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
            // doctor_private = سطح Private (P-6): ثبت آن علاوه بر نقش سراسری پزشک،
            // به اختیار Clinic-scoped «ایجاد یادداشت خصوصی» نیاز دارد.
            if ( $visibility === 'doctor_private' ) {
                // doctor_private is a DOCTOR surface: the durable clinician profile
                // is required in addition to the scoped private-note capability, so
                // a non-doctor holding an explicit GRANT can never create private
                // doctor files. Round-4: no WordPress role is consulted either way.
                $clinician_id = App::db()->fetchValue(
                    'SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table name + prepared placeholder.
                    [ $actorUserId ]
                );
                if ( null === $clinician_id || (int) $clinician_id <= 0 ) {
                    throw ClinicalException::of( 'CLINIC_PERMISSION_DENIED', 'فایل خصوصی پزشک فقط توسط پزشک قابل ثبت است', 403 );
                }
                if ( ! App::authorization_service()->can( $actorUserId, $patientClinicId, RolesAndCapabilities::PRIVATE_NOTE_CREATE ) ) {
                    throw ClinicalException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403 );
                }
            }
            // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        } else {
            // مسیر بیمار (Phase 9 Slice 7): رکوردِ هدف همین حالا از طریقِ
            // `PatientService::require_selected_patient` حل و تأیید شده — پس
            // مالکیت، سرور-مشتق است (لینک پایدار فعال)، نه حدسِ «اولین/اصلی».
            // اینجا فقط همان حقیقتِ سروری دوباره در برابرِ مقصدِ ذخیره چک می‌شود.
            $resolved_id        = is_array( $selected_patient ) ? (int) ( $selected_patient['id'] ?? 0 ) : 0;
            $resolved_clinic_id = is_array( $selected_patient ) ? (int) ( $selected_patient['clinic_id'] ?? 0 ) : 0;
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- پارامترهای قدیمیِ متدِ میزبان.
            if ( $resolved_id !== $patientId || $resolved_clinic_id !== $patientClinicId ) {
                $this->auditAndThrow( $actorUserId, 'patient', $patientId, 'دسترسی به این فایل مجاز نیست' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- پارامترهای قدیمیِ متدِ میزبان.
            }
        }
        // C-V: visit_id باید به همان Clinic و همان بیمار تعلق داشته باشد. رد ⇒ پیش از
        // هر نوشتن (نه بایت، نه ردیف متادیتا)؛ پاسخ مشابه «یافت نشد».
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        if ( $visitId !== null ) {
            $this->assert_visit_of_patient( $visitId, $patientClinicId, $patientId );
        }
        if ( $visibility === 'doctor_private' ) {
            // Recheck ownership after content validation but immediately before any
            // protected write, in addition to the pre-read authorization above.
            $this->assertPrivateFileUploadVisitOwner(
                $actorUserId,
                $patientClinicId,
                $patientId,
                $visitId
            );
        }
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        // شکستِ زیرساختِ ذخیره‌سازی به دامنهٔ بالینی تبدیل نمی‌شود: یک ردیفِ
        // OpLog با Contextِ اسکالر (کد/ریشه/دلیلِ کوتاه‌شده) ثبت می‌شود و
        // کلاینت پیامِ فارسیِ قابلِ اقدامِ 500 می‌گیرد — بدونِ افشای مسیر.
        // هر دو فراخوانیِ ذخیره‌سازی بدونِ تغییرِ معنایی در try نشسته‌اند؛ دو
        // رویتِ camelCase (آرگومانِ upload و مقدارِ ۴۰۴-حراست‌شدهٔ آن) پیش از
        // مرز، داخلِ ناحیهٔ سرکوبِ بالا حل شده‌اند تا مرز بدونِ ignore کار کند.
        try {
            // Clinicِ بیمار از aliasِ snake_caseِ بیرونِ همین مرز می‌آید (بالای
            // بلوک، درون ناحیهٔ سرکوبِ تثبیت‌شده): یک بار محاسبه و با ۴۰۴ حراست
            // شده — نه lookupِ دومی اینجا هست که شکستِ DB به‌اشتباه «شکستِ
            // ذخیره‌سازی» دسته‌بندی شود، نه ignore/سرکوبِ تازه‌ای اضافه شده.
            $storage      = $this->storageFor( $patient_clinic_id );
            $storage_path = $storage->store( $content, $patient_clinic_id, $extension );
        } catch ( \Throwable $e ) {
            $context = FileStorageFailure::op_context( 'files', $e );
            App::op()->error( FileStorageFailure::OP_EVENT, $context );
            throw FileStorageFailure::client_exception( 'ثبت فایل انجام نشد' );
        }

        // D6 audit atomicity: the attachment metadata row and its mandatory
        // audit commit/roll back together. The physical object was already
        // written to LocalFileStorage before this boundary; a rolled-back
        // metadata row leaves an unreferenced storage object (same orphan class
        // as any disk-write-then-DB-failure path; no metadata/audit divergence).
        $actor_user_id     = (int) func_get_arg( 0 );
        $patient_id        = (int) func_get_arg( 3 );
        $visit_id          = func_get_arg( 4 );
        $patient_clinic_id = (int) $patientClinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host local.
        $declared_name     = (string) $declaredName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host local.
        // $storage_path از بالای بلوکِ try آمده (بدونِ لمسِ متغیر camelCase).

        try {
            $file_id = App::db()->transactional(
                function () use ( $patient_clinic_id, $patient_id, $visit_id, $category, $declared_name, $storage_path, $mime, $size, $visibility, $actor_user_id, $via ): int {
                    $file_id = $this->files->insert(
                        $patient_clinic_id,
                        [
                            'patient_id'             => $patient_id,
                            'visit_id'               => $visit_id,
                            'category'               => $category,
                            'original_filename'      => mb_substr( $declared_name, 0, 255 ),
                            'stored_filename'        => basename( $storage_path ),
                            'mime_type'              => $mime,
                            'file_size'              => $size,
                            'storage_path'           => $storage_path,
                            'visibility'             => $visibility,
                            'uploaded_by_wp_user_id' => $actor_user_id,
                        ]
                    );

                    $this->audit->log(
                        'FILE_UPLOADED',
                        $this->actor( $actor_user_id ),
                        'file',
                        $file_id,
                        $patient_id,
                        null,
                        [ 'category' => $category, 'visibility' => $visibility, 'size' => $size, 'mime' => $mime ],
                        [ 'via' => $via, 'visit_id' => $visit_id ],
                        $patient_clinic_id
                    );

                    return $file_id;
                }
            );
        } catch ( \Throwable $e ) {
            // The metadata/audit boundary has rolled back. The physical object
            // was written before the boundary opened, so it would otherwise leak
            // as an unreferenced orphan. Remove exactly this one object — the
            // path came from our own store() call and LocalFileStorage enforces
            // its root guard, so no unrelated file can ever be touched. A failed
            // unlink is ignored: it must not mask the original failure.
            $this->storageFor( $patient_clinic_id )->delete( $storage_path );

            throw $e;
        }

        return $this->presentFile( $this->files->find( $file_id ) ?? [ 'id' => $file_id ] );
    }

    /**
     * MIME واقعی از محتوا (finfo) — نه Header/Extension قابل جعل.
     */
    private function sniffMime(string $content): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }
        $mime = finfo_buffer($finfo, $content);
        finfo_close($finfo);

        return is_string($mime) && $mime !== '' ? $mime : null;
    }

    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
    /**
     * doctor_private فقط با هر دو: نقش سراسری پزشک (سیاست قبلی) و اختیار Clinic-scoped
     * «خواندن یادداشت خصوصی» در Clinicِ همین فایل. عضویتِ منشی با FILE_READ به‌تنهایی کافی نیست.
     */
    private function can_see_private( int $actorUserId, int $durableClinicId ): bool {
        if ( $durableClinicId <= 0 ) {
            return false;
        }
        // Doctor identity is the durable clinician profile, never a WordPress role.
        $clinician_id = App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- constant table name + prepared placeholder.
            [ $actorUserId ]
        );
        if ( null === $clinician_id || (int) $clinician_id <= 0 ) {
            return false;
        }

        // The scoped engine is the authority: FILE_READ and PRIVATE_NOTE_READ in
        // this Clinic, with explicit DENY winning.
        return App::authorization_service()->can( $actorUserId, $durableClinicId, RolesAndCapabilities::FILE_READ )
            && App::authorization_service()->can( $actorUserId, $durableClinicId, RolesAndCapabilities::PRIVATE_NOTE_READ );
    }

    /**
     * Resolve only a persisted Visit that matches the attachment's Clinic and Patient.
     * Legacy/malformed rows with a missing or inconsistent link return null.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>|null
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing camelCase service convention.
    private function privateFileVisit( array $file ): ?array {
        $clinicId  = (int) ( $file['clinic_id'] ?? 0 );
        $patientId = (int) ( $file['patient_id'] ?? 0 );
        $visitId   = (int) ( $file['visit_id'] ?? 0 );
        if ( $clinicId <= 0 || $patientId <= 0 || $visitId <= 0 ) {
            return null;
        }

        $visits   = App::db()->table( 'cpms_visits' );
        $patients = App::db()->table( 'cpms_patients' );
        $sql      = 'SELECT v.id, v.clinic_id, v.patient_id, v.clinician_id FROM ' . $visits . ' v'
            . ' INNER JOIN ' . $patients . ' p ON p.id = v.patient_id AND p.clinic_id = v.clinic_id'
            . ' WHERE v.id = %d AND v.clinic_id = %d AND v.patient_id = %d LIMIT 1';

        return App::db()->fetchRow( $sql, [ $visitId, $clinicId, $patientId ] );
    }

    /**
     * Private-file owner check backed by the same active clinician/Visit predicate
     * used by ClinicalService private notes.
     *
     * @param array<string, mixed> $file
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing camelCase service convention.
    private function ownsPrivateFile( int $actorUserId, array $file ): bool {
        $visit = $this->privateFileVisit( $file );

        return $visit !== null && App::clinicalService()->ownsVisit( $actorUserId, $visit );
    }

    /**
     * Clinic authority and both existing scoped upload capabilities are necessary,
     * then the file must be attached to a same-Clinic/same-Patient Visit owned by
     * the authenticated user's active clinician identity. Called before file reads.
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing camelCase service convention.
    private function assertPrivateFileUploadAuthority(
        int $actorUserId,
        int $clinicId,
        int $patientId,
        ?int $visitId
    ): void {
        $this->assertStaffClinic( $actorUserId, $clinicId, 'patient', $patientId );
        $this->authorizeScoped(
            $actorUserId,
            $clinicId,
            RolesAndCapabilities::FILE_UPLOAD,
            'patient',
            $patientId
        );
        if ( ! App::authorization_service()->can( $actorUserId, $clinicId, RolesAndCapabilities::PRIVATE_NOTE_CREATE ) ) {
            throw ClinicalException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403 );
        }
        $this->assertPrivateFileUploadVisitOwner(
            $actorUserId,
            $clinicId,
            $patientId,
            $visitId
        );
    }

    /**
     * Fail closed for visitless, foreign, cross-Patient, or non-owned Visits.
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Existing camelCase service convention.
    private function assertPrivateFileUploadVisitOwner(
        int $actorUserId,
        int $clinicId,
        int $patientId,
        ?int $visitId
    ): void {
        if ( $visitId === null ) {
            $this->auditAndThrow(
                $actorUserId,
                'patient',
                $patientId,
                'doctor_private requires a persisted Visit',
                'فایل یافت نشد'
            );
        }

        $visit = $this->privateFileVisit(
            [
                'clinic_id'  => $clinicId,
                'patient_id' => $patientId,
                'visit_id'   => $visitId,
            ]
        );
        if ( $visit === null || ! App::clinicalService()->ownsVisit( $actorUserId, $visit ) ) {
            $this->auditAndThrow(
                $actorUserId,
                'visit',
                $visitId,
                'actor does not own the private-file Visit',
                'فایل یافت نشد'
            );
        }
    }

    /**
     * visit_id فقط وقتی معتبر است که ردیف ویزیت در همان Clinic و همان بیمار باشد.
     */
    private function assert_visit_of_patient( int $visitId, int $patientClinicId, int $patientId ): void {
        $table = App::db()->table( 'cpms_visits' );
        $sql   = 'SELECT clinic_id, patient_id FROM ' . $table . ' WHERE id = %d LIMIT 1';
        $visit = App::db()->fetchRow( $sql, [ $visitId ] );

        $clinic_ok  = null !== $visit && (int) $visit['clinic_id'] === $patientClinicId;
        $patient_ok = null !== $visit && (int) $visit['patient_id'] === $patientId;
        if ( ! $clinic_ok || ! $patient_ok ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
        }
    }
    // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

    /**
     * **Phase 9 Slice 7 — سیاستِ واحدِ انتخاب رکورد بیمار برای C3/C4.**
     *
     * عیناً همان سیاستِ پروفایل/ویزیت/نسخه (`PatientService::require_selected_patient`)
     * — بدون هیچ سیاست دوم و بدون هیچ fallback اصلی/اول:
     *  - ۰ رکورد فعال ⇒ 404 کانونیک؛
     *  - ۱ رکورد فعال ⇒ حل خودکار؛
     *  - N>1 بدون `link_id` ⇒ 422 `CLINIC_SELECTION_REQUIRED`;
     *  - `link_id` خارجی/غیرفعال/ناموجود ⇒ 404 کانونیک غیرقابل‌شمارش.
     * فقط نوع خطای دامنه (Booking → Clinical) سازگار می‌شود؛ کوچک‌ترین تغییر رفتار نه.
     *
     * @return array<string, mixed> ردیف بیمارِ حل‌شده (id/clinic_id/…)
     */
    private function selected_patient( int $wp_user_id, ?int $link_id ): array {
        try {
            return App::patientService()->require_selected_patient( $wp_user_id, $link_id );
        } catch ( BookingException $error ) {
            throw ClinicalException::of( $error->errorCode, $error->getMessage(), $error->httpStatus, $error->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Established domain exception properties.
        }
    }

    /**
     * `patient_id` مسیر فقط هویتِ شیء است، نه مجوز: باید دقیقاً با رکوردِ
     * حل‌شدهٔ سروری بخواند. عدم تطابق ⇒ همان 404 کانونیکِ «یافت نشد»
     * (اثر انگشت یکسان با سلکتورهای نامعتبر — بدون افشای وجود).
     *
     * @param array<string, mixed> $selected
     */
    private function require_selected_path_patient( array $selected, int $path_patient_id ): void {
        if ( (int) ( $selected['id'] ?? 0 ) !== $path_patient_id ) {
            throw ClinicalException::of( 'CLINIC_NOT_FOUND', 'بیماری به این حساب متصل نیست', 404 );
        }
    }

    /**
     * مالکیت بالینی برای مجوز stream بیمار: کاربرِ جاری باید لینکِ فعال و
     * Clinic-consistent به همان Patient داشته باشد و برای رکوردهای identity-backed
     * نیز لینک صریح همان Organization Identity را حمل کند. لینک subject رزروِ
     * فرد وابسته به‌تنهایی پیش از هر خواندن از دیسک رد می‌شود.
     */
    private function patient_record_linked_to_user( int $wp_user_id, int $patient_id, int $clinic_id ): bool {
        return ( new PatientRepository( App::db() ) )->user_has_clinical_access_to_patient(
            $wp_user_id,
            $patient_id,
            $clinic_id
        );
    }

    /**
     * **Jalali fail-closed (Slice 7):** جفت‌سازی `created_at_jalali` فقط وقتی مسیرِ
     * موثقِ `file.visit_id → Visit → Location → IANA timezone` برقرار باشد.
     * آپلودِ بدون ویزیت یا رابطهٔ خراب/نامعتبر ⇒ حذف تاریخ نمایشی (نه حدسِ
     * Clinic/WordPress/PHP/مرورگر و نه ساختِ Location). `created_at` خام هرگز
     * تغییر نمی‌کند. یک کوئریِ کران‌دار برای همهٔ ویزیت‌های صفحه (بدون N+1).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, string> fileId => Jalali `Y/m/d`
     */
    private function jalali_display_map( array $rows ): array {
        $visit_ids = [];
        foreach ( $rows as $row ) {
            if ( $row['visit_id'] !== null ) {
                $visit_ids[ (int) $row['visit_id'] ] = true;
            }
        }
        if ( $visit_ids === [] ) {
            return [];
        }

        global $wpdb;
        $ids          = array_keys( $visit_ids );
        $placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        $pairs        = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT v.id AS visit_id, l.timezone FROM ' . $wpdb->prefix . 'cpms_visits v' .
                ' JOIN ' . $wpdb->prefix . 'cpms_locations l ON l.id = v.location_id' .
                ' WHERE v.id IN (' . $placeholders . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IN-list از %dهای ساخته‌شده با array_fill می‌آید (الگوی استاندارد وردپرس).
                $ids
            )
        );

        $valid_timezones   = \DateTimeZone::listIdentifiers();
        $timezone_by_visit = [];
        foreach ( (array) $pairs as $pair ) {
            $timezone = (string) ( $pair->timezone ?? '' );
            if ( $timezone !== '' && in_array( $timezone, $valid_timezones, true ) ) {
                $timezone_by_visit[ (int) $pair->visit_id ] = $timezone;
            }
        }
        if ( $timezone_by_visit === [] ) {
            return [];
        }

        $map = [];
        foreach ( $rows as $row ) {
            if ( $row['visit_id'] === null ) {
                continue;
            }
            $timezone = $timezone_by_visit[ (int) $row['visit_id'] ] ?? null;
            if ( $timezone === null ) {
                continue; // رابطهٔ visit/location نامعتبر ⇒ حذف تاریخ، نه جایگزینی.
            }
            $created_at = (string) $row['created_at'];
            $utc        = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s.u', $created_at, new \DateTimeZone( 'UTC' ) );
            if ( $utc === false ) {
                $utc = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $created_at, new \DateTimeZone( 'UTC' ) );
            }
            if ( $utc === false ) {
                continue;
            }
            try {
                $map[ (int) $row['id'] ] = Jalali::format_display_ymd(
                    $utc->setTimezone( new \DateTimeZone( $timezone ) )->format( 'Y-m-d' )
                );
            } catch ( \DomainException ) {
                continue; // تاریخ نامعتبر ⇒ حذف نمایشی (fail-closed).
            }
        }

        return $map;
    }

    /**
     * Clinic مورد اجازه برای مسیرهای کارکنان — Phase 2 (C6-F):
     *  ۱) Scope صریحِ درخواست (مرز Trusted Clinic آن را از «هدر/پارامتر +
     *     Membership فعال» تأیید و bind می‌کند)؛
     *  ۲) Resolution سیستمی «تنها Clinic» (SystemClinicResolver) برای نصب
     *     تک‌Clinic؛
     *  ۳) مسیرهای skip-listed (`/files/{id}/stream`، `/patients/{id}/files`) که
     *     به بیمار هم سرویس می‌دهند Scope bind نمی‌کنند ⇒ استقرار از Membership
     *     فعالِ **یکتای** کاربر (TrustedClinicEstablisher — بدون SystemResolver).
     * هیچ fallback «اولین Clinic» وجود ندارد؛ مبهم ⇒ `CLINIC_SCOPE_REQUIRED` (400).
     * مسیر بیمار هرگز از اینجا نمی‌گذرد (Ownership‑محور است).
     */
    private function trustedClinicId(int $actorUserId): int
    {
        $explicit = ScopeContext::tryGet();
        if ($explicit !== null) {
            return $explicit->clinicId;
        }

        try {
            return App::scope()->clinicId;
        } catch (ScopeRequiredException $first) {
            // مسیر skip-listed (stream/list) هیچ Scope‌ای bind نمی‌کند؛ تنها
            // جایگزینِ امن، استقرار از Membership فعالِ یکتاست (نه اولین Clinic).
            try {
                return (new TrustedClinicEstablisher(App::db(), new MembershipRepository(App::db())))
                    ->establish($actorUserId, null)
                    ->clinicId;
            } catch (ScopeRequiredException) {
                throw ClinicalException::of(
                    $first->errorCode,
                    $first->getMessage(),
                    $first->httpStatus(),
                    $first->getData()
                );
            }
        }
    }

    /**
     * فایل/بیمار هدف باید متعلق به همان Clinic مورد اجازه باشد. خلاف ⇒ رفتار
     * دقیقاً مانند «یافت نشد» (عدم افشای وجود) + Audit — بدون دسترسی به
     * محتوای دیسک، چون این guard پیش از storage->read()/store() است.
     */
    private function assertStaffClinic(int $actorUserId, int $targetClinicId, string $resourceType, int $resourceId): void
    {
        if ($targetClinicId !== $this->trustedClinicId($actorUserId)) {
            $this->auditAndThrow(
                $actorUserId,
                $resourceType,
                $resourceId,
                'دسترسی به این فایل مجاز نیست',
                $resourceType === 'file' ? 'فایل یافت نشد' : 'بیمار یافت نشد'
            );
        }
    }

    /** @return int Clinic بیمار (۰ = ناموجود) */
    private function patientClinicId(int $patientId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT clinic_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $patientId
        ));
    }

    /**
     * Legacy capability gate — scoped-first and final when a trusted Clinic is
     * established (an explicit membership DENY outranks a WordPress-global
     * capability); the WordPress-global path only answers for an actor with no
     * membership in that Clinic. Staff file paths no longer call this: their
     * authority is authorizeScoped() on the durable Clinic of the row.
     */
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- legacy host API; security, SQL, i18n and escaping sniffs stay active
    private function requireCap(int $wpUserId, string $cap): void
    {
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && (int) $scope->clinicId > 0 ) {
            $decision = App::authorization_service()->scoped_decision( $wpUserId, (int) $scope->clinicId, $cap );
            if ( true === $decision ) {
                return;
            }
            if ( false === $decision ) {
                throw ClinicalException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
            }
        }
        if (!user_can($wpUserId, $cap)) {
            throw ClinicalException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
        }
    }
    // phpcs:enable

    /**
     * @return array{wp_user_id: int, role: string}
     */
    private function actor(int $wpUserId): array
    {
        $user = get_userdata($wpUserId);

        return ['wp_user_id' => $wpUserId, 'role' => $user->roles[0] ?? 'unknown'];
    }

    /**
     * **Phase 3 Slice 5 — مجوز Clinic-scoped برای مسیرهای کارکنان (فایل).**
     *
     * تصمیم‌گیرندهٔ نهایی سه شرطِ هم‌زمان است: بازیگر احرازهویت‌شده + عضویت
     * **فعالِ پایدار** در **همان** Clinicِ شیء + دقیقاً همان مجوزِ معنای عملیات
     * (`cpms_file_read` برای خواندن/فهرست، `cpms_file_upload` برای نوشتن/حذف) —
     * deny صریحِ عضویت بر grant و preset غالب است. نقش/ Capability سراسریِ
     * وردپرس (`requireCap`) تنها به‌عنوان لایهٔ دفاعی جلوی این می‌ماند و هرگز
     * Authority تولید نمی‌کند؛ مدیر نصب بدون عضویت، دسترسی خودکار ندارد.
     *
     * Clinicِ مرجع، `clinic_id`ِ **ردیفِ پایدار** است (نه payload و نه «Clinic
     * اول»). رد = همان «یافت نشد» امن (قرارداد C6‑F: فایلِ غیرمجاز و فایلِ
     * ناموجود تفکیک‌ناپذیرند) + Audit — و همیشه **پیش از** `storage->read()` یا
     * `storage->store()`.
     *
     * @throws ClinicalException
     */
    private function authorizeScoped(
        int $actorUserId,
        int $durableClinicId,
        string $permission,
        string $resourceType,
        int $resourceId
    ): void {
        if ($actorUserId <= 0 || $durableClinicId <= 0) {
            // بازیگر یا Clinicِ پایدارِ نامعتبر ⇒ Fail-Closed (بدون حدس).
            $this->auditAndThrow(
                $actorUserId,
                $resourceType,
                $resourceId,
                'بازیگر یا Clinic پایدارِ نامعتبر است',
                $resourceType === 'file' ? 'فایل یافت نشد' : 'بیمار یافت نشد'
            );
        }

        if (App::authorization_service()->can($actorUserId, $durableClinicId, $permission)) {
            return;
        }

        $this->auditAndThrow(
            $actorUserId,
            $resourceType,
            $resourceId,
            'نبودِ مجوز Clinic-scoped «' . $permission . '» در Clinic ' . $durableClinicId,
            $resourceType === 'file' ? 'فایل یافت نشد' : 'بیمار یافت نشد'
        );
    }

    /**
     * Clinic موثق برای stream کارکنان — با **کاندیدِ** Clinicِ پایدارِ فایل.
     *
     * `/files/{id}/stream` در skip-list مرز Trusted Clinic است (به بیمار هم
     * سرویس می‌دهد) ⇒ هیچ Scope‌ای bind نمی‌شود. سه مرحلهٔ قبلی دست‌نخورده است
     * (Scope صریح → «تنها Clinic» نصب → Membership فعالِ یکتا) و فقط در حالتِ
     * مبهم یک گامِ **افزوده** دارد: تأییدِ کاندیدِ پایدار توسط
     * `TrustedClinicEstablisher` (عضویت فعال + Clinic/Organization فعال).
     * «اولین Clinic» هرگز انتخاب نمی‌شود؛ اگر کاندید تأیید نشود، خطای اصلیِ
     * Scope بی‌تغییر باقی می‌ماند. تأییدِ کاندید به‌خودی‌خود اجازهٔ خواندن
     * نیست — `authorizeScoped` پس از آن تصمیم می‌گیرد.
     */
    private function trustedClinicIdForFile(int $actorUserId, int $candidateClinicId): int
    {
        $explicit = ScopeContext::tryGet();
        if ($explicit !== null) {
            return $explicit->clinicId;
        }

        try {
            return App::scope()->clinicId;
        } catch (ScopeRequiredException $first) {
            $establisher = new TrustedClinicEstablisher(App::db(), new MembershipRepository(App::db()));
            try {
                return $establisher->establish($actorUserId, null)->clinicId;
            } catch (ScopeRequiredException) {
                // کاربر چند عضویت فعال دارد ⇒ کاندیدِ ردیفِ پایدار سنجیده می‌شود.
            }

            if ($candidateClinicId > 0) {
                try {
                    return $establisher->establish($actorUserId, $candidateClinicId)->clinicId;
                } catch (ScopeRequiredException) {
                    // کاندید رد شد ⇒ خطای اصلی Scope (بدون افشای علتِ رد).
                }
            }

            throw ClinicalException::of(
                $first->errorCode,
                $first->getMessage(),
                $first->httpStatus(),
                $first->getData()
            );
        }
    }

    /**
     * خواندن فایل توسط کارکنان: Clinicِ پایدارِ فایل باید با context موثق
     * بخواند **و** مجوز Clinic-scopedِ `cpms_file_read` برای همان Clinic اثبات
     * شود — همه پیش از `storage->read()`.
     *
     * @param array<string, mixed> $row ردیفِ پایدارِ ضمیمه
     */
    private function assertStaffFileReadable(int $actorUserId, array $row, int $fileId): void
    {
        $durableClinicId = (int) $row['clinic_id'];
        if ($durableClinicId !== $this->trustedClinicIdForFile($actorUserId, $durableClinicId)) {
            $this->auditAndThrow($actorUserId, 'file', $fileId, 'دسترسی به این فایل مجاز نیست', 'فایل یافت نشد');
        }

        $this->authorizeScoped(
            $actorUserId,
            $durableClinicId,
            RolesAndCapabilities::FILE_READ,
            'file',
            $fileId
        );
        $this->assert_own_record( $actorUserId, $durableClinicId, (int) $row['patient_id'], isset( $row['visit_id'] ) ? (int) $row['visit_id'] : null, 'file', $fileId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.

        // doctor_private: اختیار خصوصی Clinic-scoped لازم است (نقش سراسری کافی نیست).
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase host variables
        $visibility = (string) ( $row['visibility'] ?? '' );
        if ( 'doctor_private' === $visibility ) {
            if ( ! $this->can_see_private( $actorUserId, $durableClinicId ) ) {
                $this->auditAndThrow(
                    $actorUserId,
                    'file',
                    $fileId,
                    'دسترسی به این فایل مجاز نیست',
                    'فایل یافت نشد'
                );
            }
            if ( ! $this->ownsPrivateFile( $actorUserId, $row ) ) {
                $this->auditAndThrow(
                    $actorUserId,
                    'file',
                    $fileId,
                    'actor does not own the private-file Visit',
                    'فایل یافت نشد'
                );
            }
        }
        // phpcs:enable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
    }

    /**
     * A file on a Visit belongs to that Visit's clinician; a file with no Visit
     * follows the patient.
     */
    private function owns_record( int $actor_user_id, int $clinic_id, int $patient_id, int $visit_id ): bool {
        $scope = App::doctor_patient_scope();
        $limit = $scope->clinician_limit( $actor_user_id, $clinic_id );
        if ( null === $limit ) {
            return true;
        }
        if ( $visit_id <= 0 ) {
            return $scope->allows_patient( $actor_user_id, $clinic_id, $patient_id );
        }

        $owner = App::db()->fetchValue( 'SELECT clinician_id FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d AND clinic_id = %d', [ $visit_id, $clinic_id ] );

        return $limit > 0 && (int) $owner === $limit;
    }

    private function assert_own_record( int $actor_user_id, int $clinic_id, int $patient_id, ?int $visit_id, string $resource_type, int $resource_id ): void {
        if ( ! $this->owns_record( $actor_user_id, $clinic_id, $patient_id, (int) $visit_id ) ) {
            $this->auditAndThrow( $actor_user_id, $resource_type, $resource_id, 'record of another doctor', 'فایل یافت نشد' );
        }
    }

    /**
     * IDOR → Audit + 404.
     */
    private function auditAndThrow(
        int $wpUserId,
        string $resourceType,
        int $resourceId,
        string $message,
        ?string $publicMessage = null
    ): void
    {
        $user = get_userdata($wpUserId);
        $this->audit->log(
            'FORBIDDEN_ACCESS_ATTEMPT',
            ['wp_user_id' => $wpUserId, 'role' => ($user->roles[0] ?? 'unknown')],
            $resourceType,
            $resourceId,
            null,
            null,
            null,
            ['reason' => $message]
        );
        // Envelope بیرونی باید **عیناً** مثل «یافت نشد» باشد تا وجودِ ردیفِ
        // Clinic/Organization دیگر قابل تمایز نباشد؛ دلیلِ رد فقط در Audit می‌ماند.
        throw ClinicalException::of('CLINIC_NOT_FOUND', $publicMessage ?? $message, 404);
    }

    /**
     * @param array<string, mixed> $row
     * @param string|null          $created_at_jalali تاریخ جلالی نمایشی فقط وقتی مسیرِ
     *        موثقِ Location برقرار باشد (Slice 7)؛ در غیر این صورت کلید اصلاً
     *        منتشر نمی‌شود (حذف به‌جای حدس).
     *
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- نام عمومی تثبیت‌شده (قرارداد پیش از Slice 7؛ بدنه و امضا سبک وردپرس).
    private function presentFile( array $row, ?string $created_at_jalali = null ): array {
        $presented = [
            'id'                => (int) ( $row['id'] ?? 0 ),
            'patient_id'        => (int) ( $row['patient_id'] ?? 0 ),
            'visit_id'          => ( $row['visit_id'] ?? null ) !== null ? (int) $row['visit_id'] : null,
            'category'          => (string) ( $row['category'] ?? 'other' ),
            'original_filename' => (string) ( $row['original_filename'] ?? '' ),
            'mime_type'         => (string) ( $row['mime_type'] ?? '' ),
            'file_size'         => (int) ( $row['file_size'] ?? 0 ),
            'visibility'        => (string) ( $row['visibility'] ?? '' ),
            'created_at'        => (string) ( $row['created_at'] ?? '' ),
        ];
        if ( $created_at_jalali !== null ) {
            $presented['created_at_jalali'] = $created_at_jalali;
        }

        return $presented;
    }
}
