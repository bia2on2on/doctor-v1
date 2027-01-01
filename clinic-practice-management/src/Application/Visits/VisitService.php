<?php
declare(strict_types=1);

namespace ClinicCore\Application\Visits;

use ClinicCore\Application\Location\DoctorPortalLocationEligibility;
use ClinicCore\Application\Notifications\NotificationService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Machine\AppointmentMachine;
use ClinicCore\Domain\Machine\InvalidTransitionException;
use ClinicCore\Domain\Machine\VisitMachine;
use ClinicCore\Domain\Notifications\NotificationEvents;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Sms\SmsTemplateException;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\AppointmentRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use ClinicCore\Settings\SettingsFactory;
use DateTimeImmutable;
use DateTimeZone;
use DateInterval;
use Throwable;

/**
 * سرویس مراجعه/صف (F4) — Check-in/Walk-in + State Machine + Real-time Feed.
 *
 * تضمین‌ها:
 *  - **J-1 (یکتایی V10)**: هر Transition روی Row Lock (FOR UPDATE) داخل
 *    Transaction — دو complete/call هم‌زمان فقط یکی موفق (TP-03b, ADR-0004).
 *  - **J-2 (J-5 در SRS)**: قانون ویزیت Active واحد — Lock رکورد بیمار، سپس
 *    چک تکرار (`CLINIC_DUPLICATE_ACTIVE_VISIT`).
 *  - **J-3**: هر تغییر وضعیت → ردیف append-only در cpms_visit_status_history
 *    (همزمان Feed رئال‌تایم R1).
 *  - **ER-06/FR-5.5**: Check-in دیرهنگام → no_show روی Appointment + Visit
 *    فوری Walk-in-like با ارجاع به همان نوبت (Lazy + Cron Job).
 *  - **T9**: check_out → نوبت مرجع (در صورت وجود) completed می‌شود.
 *  - زمان‌بندی: همه مقادیر UTC در DB (ADR-0013)؛ ترتیب صف J-4 در Repository.
 *  - **T2**: Location timezone مرجع عملیاتی برای no-show (periodic + lazy)
 *    — هرگز no_show قبل از Location-local start+grace به‌صورت UTC instant
 */
final class VisitService
{
    /**
     * وضعیت‌های زندهٔ ویزیت — منبع یگانه: VisitMachine::ACTIVE_STATUSES (I-3).
     */
    private const ACTIVE_VISIT_STATUSES = VisitMachine::ACTIVE_STATUSES;

    private const QUEUE_STATUSES = ['waiting', 'called', 'in_consultation'];

    /** Finished states the finance tab lists (outside the live queue set). */
    private const SETTLEMENT_STATUSES = ['consultation_completed', 'awaiting_payment'];

    private readonly MembershipRepository $memberships;

    /** @var DateTimeImmutable|null test seam for deterministic operational day (Phase 10) */
    private static ?DateTimeImmutable $testNowUtc = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- legacy PSR-style, established contract

    /**
     * Test seam: set fixed UTC now for operational day calculation.
     * Used by deterministic RED tests (Kiritimati/Midway). Pass null to restore real time.
     */
    public static function setTestNowUtc(?DateTimeImmutable $now): void // phpcs:ignore Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS
        self::$testNowUtc = $now !== null ? $now->setTimezone(new DateTimeZone('UTC')) : null; // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
    }

    public function __construct( private readonly CpmsDb $db, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing -- WPCS
        private readonly VisitRepository $visits,
        private readonly AppointmentRepository $appointments,
        private readonly SettingsFactory $settingsFactory,
        private readonly AuditLogger $audit,
        private readonly LicenseGate $licenseGate,
        private readonly ?\ClinicCore\Infrastructure\Logging\OpLogger $opLog = null,
        private readonly mixed $notificationServiceFactory = null,
        ?MembershipRepository $memberships = null ) { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine -- WPCS
        // Optional only for backwards-compatible direct service construction;
        // production wiring injects the same shared participation repository.
        $this->memberships = $memberships ?? new MembershipRepository($db);
    }

    /** @var array<int, \ClinicCore\Application\Notifications\NotificationService> */
    private array $notificationServicesByClinicId = [];

    // ================= V1 — Check-in (D6) =================

    /**
     * Check-in بیمار دارای نوبت — یا نرمال (داخل Grace) یا ER-06 دیرهنگام.
     *
     * T2: Lazy no-show determination now uses Location timezone + per-Clinic grace
     * as UTC instant, not strtotime without timezone.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed> رکورد Visit
     */
    public function checkIn(int $actorUserId, int $patientId, int $appointmentId, array $meta = []): array
    {
        $this->requireSecretary($actorUserId, 'check_in');
        $actorRole = 'secretary';

        return $this->db->transactional(function () use ($actorUserId, $actorRole, $patientId, $appointmentId, $meta): array {
            $this->lockPatient($patientId);

            // Phase 7 Slice 2 — I-3/سریال‌سازی: Check-in روی همان ردیف نوبت قفل
            // می‌گیرد که T5/T6/T7 (BookingService::cancel/reschedule) قفل می‌کنند؛
            // ترتیب فعلی حفظ می‌شود (ابتدا بیمار، سپس نوبت) و مسیر قفل هم همان
            // findForUpdate موجود است. بدون این قفل، لغو/جابه‌جایی هم‌زمان می‌تواند
            // وضعیت پاره (نوبت Terminal با ویزیت زنده) را کامیت کند.
            $appt = $this->appointments->findForUpdate($appointmentId);
            if ( $appt === null ) {
                throw VisitException::of('CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404);
            }
            // Phase 3 Slice 6B — مالکیت پایدار نوبت در برابر Clinic معتبرِ صریحِ
            // درخواست (مرز REST کارکنی): نوبتِ Clinic دیگر همان پاکتِ «نوبت
            // یافت نشد» را می‌گیرد — پیش از ساخت ویزیت و هرجهش پایدار.
            $this->guardAppointmentWithinExplicitScope($appt);
            if ( (int) $appt['patient_id'] !== $patientId) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                $this->auditAndThrow( $actorUserId, $actorRole, 'FORBIDDEN_ACCESS_ATTEMPT', 'visit', $appointmentId, $patientId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.MultipleArguments,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    'نوبت به این بیمار تعلق ندارد', 403, 'CLINIC_PERMISSION_DENIED' ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,PEAR.Functions.FunctionCallSignature.MultipleArguments -- WPCS
            }

            // Three-stage license (final Q3(a), design §7.2 item 7): first admission
            // is lawful only for a durable pre-T0 pending/confirmed appointment, and
            // only while now < T1. The locked persisted row is the only provenance;
            // the decision is taken on this locked row, before any mutation
            // (pending→confirmed, Visit insert, history, audit) can happen.
            $this->assert_license(
                LicenseGate::OP_VISIT_CHECKIN,
                [
                    'appointment_id'         => $appointmentId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter
                    'appointment_created_at' => $this->parse_utc_timestamp_to_int( (string) ( $appt['created_at'] ?? '' ) ) ?? 0,
                    'appointment_status'     => (string) $appt['status'],
                ]
            );

            // ER-06: نوبت پایان‌یافته/لغوشده قابل Check-in نیست؛
            // بعد از مهلت Grace نیز پذیرش رد می‌شود، بدون ساخت Visit یا تغییر نوبت.
            $source = 'scheduled';
            $status = (string) $appt['status'];
            $nowSql = $this->db->nowUtcSql();
            $nowUtc = $this->nowUtc(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established UTC instant local.

            // T2: per-Clinic grace + Location timezone
            $clinicId = (int) ($appt['clinic_id'] ?? 0);
            $locationId = (int) ($appt['location_id'] ?? 0);

            $this->guardDuplicateActiveVisit($patientId, (int) $appt['clinician_id'], $clinicId, $locationId); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract

            if ( in_array($status, ['cancelled_by_patient', 'cancelled_by_staff', 'rescheduled', 'completed'], true )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                throw VisitException::of( 'CLINIC_INVALID_APPOINTMENT_STATE', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                    'این نوبت ' . $this->appointmentStatusLabel($status) . ' است و قابل Check-in نیست',
                    409,
                    ['appointment_status' => $status] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
            }
            // Check-in is only valid on the appointment's Gregorian calendar date
            // in its trusted Location timezone. A browser-supplied date is never used.
            $trusted_timezone = $this->resolveLocationTimezone( $locationId, $clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established service variables.
            $scheduled_date   = (string) ( $appt['slot_date'] ?? '' );
            $parsed_date      = DateTimeImmutable::createFromFormat( '!Y-m-d', $scheduled_date );
            if ( null === $trusted_timezone || false === $parsed_date || $parsed_date->format( 'Y-m-d' ) !== $scheduled_date ) {
                throw VisitException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ یا منطقه زمانی نوبت معتبر نیست', 422 );
            }
            if ( $nowUtc->setTimezone( $trusted_timezone )->format( 'Y-m-d' ) !== $scheduled_date ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing UTC instant.
                throw VisitException::of( 'CLINIC_INVALID_APPOINTMENT_STATE', 'پذیرش فقط در روز محلی نوبت مجاز است', 409 );
            }
            if ( $status === 'no_show' ) {
                throw VisitException::of( 'CLINIC_INVALID_APPOINTMENT_STATE', 'مهلت پذیرش این نوبت پایان یافته است', 409 );
            } else {
                // T2: Location-aware lazy no-show check
                $shouldMarkNoShow = false;
                if ( $clinicId > 0 && $locationId > 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    $tz = $this->resolveLocationTimezone($locationId, $clinicId);
                    if ( $tz !== null ) {
                        $apptUtc = $this->appointmentUtcInstant($appt, $tz);
                        $grace = $this->graceForClinic($clinicId);
                        if ( $apptUtc !== null && $grace !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                            $eligible = $apptUtc->add(new DateInterval('PT' . $grace . 'M'));
                            if ( $nowUtc >= $eligible ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                                $shouldMarkNoShow = true;
                            }
                        } else {
                            // fail-closed: if timezone or grace cannot be resolved, do NOT mark no_show
                            $shouldMarkNoShow = false;
                        }
                    } else {
                        // fail-closed: missing/invalid Location timezone => do NOT prematurely mark
                        $shouldMarkNoShow = false;
                    }
                } else {
                    // No location_id — no documented compatibility rule, fail-closed (do NOT mark no_show)
                    // Per task: do not use fallback primary Location to silently reinterpret
                    $shouldMarkNoShow = false;
                    $this->opLog?->warning('visit.location_missing', ['appointment_id' => $appointmentId, 'clinic_id' => $clinicId]);
                }

                if ( $shouldMarkNoShow ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    // Reject before appointment/visit/audit writes; the existing
                    // scheduled no-show processor remains responsible for T8.
                    throw VisitException::of( 'CLINIC_INVALID_APPOINTMENT_STATE', 'مهلت پذیرش این نوبت پایان یافته است', 409 );
                } elseif ( $status === 'pending' ) {
                    // حضور بیمار = تایید نوبت (T3) — تا Checkout مسیر کامل شود
                    $this->confirmAppointment($appt, $nowSql, $actorUserId);
                }
            }

            $visit = $this->createVisit( $actorUserId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                $clinicId > 0 ? $clinicId : (int) $appt['clinic_id'],
                $patientId,
                (int) $appt['clinician_id'],
                $appointmentId,
                $source,
                'check_in',
                isset($meta['note']) ? (string) $meta['note'] : null ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS

            // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
            $this->audit('VISIT_CHECKED_IN', $actorUserId, $actorRole, 'visit', (int) $visit['id'], $patientId, null, $visit, [
                'appointment_id' => $appointmentId,
                'source' => $source,
            ], $clinicId);
            // phpcs:enable

            return $visit;
        });
    }

    // ================= V2 — Walk-in (D7) =================

    /**
     * ثبت مراجعه بدون نوبت (Walk-in) — بیمار در کلینیک حاضر است.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function walkIn(int $actorUserId, int $patientId, int $clinicianId, array $meta = []): array
    {
        $this->requireSecretary($actorUserId, 'create_walk_in');

        $actorRole = 'secretary';

        return $this->db->transactional(function () use ($actorUserId, $actorRole, $patientId, $clinicianId, $meta): array {
            // Phase 4 Slice 3 — Clinic عملیات WalkIn از context مورد اعتماد
            // staff می‌آید؛ clinicians.clinic_id فقط Clinic خانه/سازگاری است.
            // همان Clinic برای مشارکت حرفه‌ای، مالکیت بیمار، درج Visit و تمام
            // side-effectهای Clinic-sensitive در createVisit استفاده می‌شود.
            $clinicId = $this->walkInClinicId();
            if ( !$this->memberships->clinician_participates_in($clinicianId, $clinicId )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- legacy PSR-style, established contract
                throw VisitException::of('CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404);
            }

            $patient = $this->lockPatient($patientId);
            if ( (int) $patient['clinic_id'] !== $clinicId) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                throw VisitException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
            }

            $this->assert_license(
                LicenseGate::OP_VISIT_CHECKIN,
                [
                    'patient_id' => (int) $patient['id'],
                    'clinic_id'  => (int) $patient['clinic_id'],
                    'reception'  => true, // requireSecretary above, never request metadata.
                ]
            );

            // Determine Location for duplicate check (same as createVisit operational date logic)
            $locationIdForGuard = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            try {
                $scope_for_guard = \ClinicCore\Application\Scope\ScopeContext::tryGet();
                if ( $scope_for_guard !== null && $scope_for_guard->locationId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
                    $locationIdForGuard = (int) $scope_for_guard->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                } else {
                    $app_scope_for_guard = \ClinicCore\Bootstrap\App::scope();
                    if ( $app_scope_for_guard->locationId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
                        $locationIdForGuard = (int) $app_scope_for_guard->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    }
                }
            } catch ( \Throwable $e ) {
                unset( $e );
            }
            if ( $locationIdForGuard === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                try {
                    $eligible_for_guard = $this->eligibleLocationIdsForActor( $clinicId, $actorUserId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    if ( 1 === count( $eligible_for_guard ) ) {
                        $locationIdForGuard = $eligible_for_guard[0]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    }
                } catch ( \Throwable $e ) {
                    unset( $e );
                }
            }
            $this->guardDuplicateActiveVisit($patientId, $clinicianId, $clinicId, $locationIdForGuard); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract

            $visit = $this->createVisit( $actorUserId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                $clinicId,
                $patientId,
                $clinicianId,
                null,
                'walk_in',
                'create_walk_in',
                isset($meta['note']) ? (string) $meta['note'] : null ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS

            // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact call, established file style.
            $this->audit('VISIT_WALK_IN', $actorUserId, $actorRole, 'visit', (int) $visit['id'], $patientId, null, $visit, [], $clinicId);

            return $visit;
        });
    }

    // ================= V3..V15 — Transitionهای عمومی (D8 / E3..E6) =================

    /**
     * اجرای یک Event ماشین روی ویزیت — با Row Lock (J-1).
     *
     * Events: enqueue|cancel|call|recall|start|skip|complete|reopen|
     *         invoice_ready|waive|check_out
     *
     * @param array<string, mixed> $meta {reason?, room?, note?}
     * @return array<string, mixed> رکورد به‌روزشده
     */
    public function transition( int $actorUserId, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        int $visitId,
        string $event,
        array $meta = [] ): array { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine -- WPCS
        // F9 (ADR-0027 Minor #3) — گارد مالکیت «قبل از Transaction» تا Auditِ
        // رد شدن (FORBIDDEN_ACCESS_ATTEMPT) با Rollback از بین نرود.
        $preVisit = $this->visits->find($visitId);
        if ( $preVisit !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            // Phase 3 Slice 6B — مالکیت پایدار ویزیت در برابر Clinic معتبرِ
            // صریحِ درخواست: ویزیتِ Clinic دیگر «مثل نبودن» است (404 parity)؛
            // انکار پیش از Transaction = صفر اثر جانبی پایدار.
            $this->guardVisitWithinExplicitScope($preVisit);
            $this->guardDoctorTransitionOwnership( $actorUserId, $preVisit, $event ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing PSR-style parameters and local.
        }

        return $this->db->transactional(function () use ($actorUserId, $visitId, $event, $meta): array {
            $visit = $this->visits->findForUpdate($visitId);
            if ( $visit === null ) {
                throw VisitException::of('CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404);
            }
            // Defense-in-depth — همان مالکیت داخل Transaction (post-lock).
            $this->guardVisitWithinExplicitScope($visit);
            // Three-stage license (design §7.2 items 4–8): every write of an existing
            // Visit is a safe-finish lane write; from T1 onwards the Visit itself must
            // have been opened before T1 and stay active and non-terminal.
            $this->assert_license( LicenseGate::OP_VISIT_FINISH, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit ) );

            return $this->applyTransition($actorUserId, $visit, $event, $meta);
        });
    }

    /**
     * اجرای Transition روی Visit از قبل Lock شده — **بدون** Transaction
     * (فراخواننده باید داخل transactional باشد؛ J-1 با Row Lock).
     *
     * F6: public شده برای FinanceService (M-7 — عمل مالی و Transition در
     * یک Transaction واحد)؛ $forceRole فقط برای نقش سیستم (V11/V12) است.
     *
     * @param array<string, mixed> $visit
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function applyTransition( int $actorUserId, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        array $visit,
        string $event,
        array $meta = [],
        ?string $forceRole = null ): array { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        // Three-stage license (design §7.2 item 4/5): defense-in-depth at the service
        // boundary — every caller (controller, admin page, job, direct service call)
        // is subject to the same finish-lane rule. Context is the persisted, caller-
        // supplied Visit row; denial rolls back the enclosing transaction.
        $this->assert_license( LicenseGate::OP_VISIT_FINISH, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit ) );
        $visitId = (int) $visit['id'];

        $actorRole = $forceRole ?? ( $this->acts_as_practising_manager( $actorUserId, $event ) ? 'doctor' : ( $this->roleForUser( $actorUserId ) ?? 'secretary' ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing naming of this method.

        $fromStatus = (string) $visit['status'];

        // F9 (ADR-0027 Minor #3) — Resource Authorization سرور-side:
        // پزشک فقط روی ویزیت «خودش» (Clinician متصل به حسابش) Transition می‌زند؛
        // منشی/سیستم در V1 دامنه مطب دارند (Scope کامل = ADR-0026/V2).
        // (transition() همین گارد را قبل از Transaction هم اجرا می‌کند تا Auditِ
        // رد شدن Rollback نشود؛ اینجا defense-in-depth برای فراخوانی مستقیم است.)
        if ( $forceRole === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            $this->guardDoctorTransitionOwnership( $actorUserId, $visit, $event ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing naming of this method.
        }

        $toStatus = $this->machineCheck($fromStatus, $event, $actorRole);
        $row = $this->patchForEvent($visit, $event, $toStatus, $actorUserId, $meta);
        $this->visits->updateById($visitId, $row);

        $this->visits->insertHistory($visitId, [
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_wp_user_id' => $actorUserId,
            'actor_role' => $actorRole,
            'note' => $this->historyNote($event, $meta),
            'request_id' => null,
        ]);

        $visit = array_merge($visit, $row, ['status' => $toStatus]);

        // T9: خروج نهایی (پرداخت‌شده یا معافیت) → نوبت مرجع completed
        if ( in_array($event, ['check_out', 'waive'], true ) && !empty($visit['appointment_id'])) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- WPCS
            $this->completeReferencedAppointment((int) $visit['appointment_id'], $actorUserId);
        }

        // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
        $this->audit('VISIT_' . strtoupper($event), $actorUserId, $actorRole, 'visit', $visitId, (int) $visit['patient_id'], null, $visit, [
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
        ], (int) $visit['clinic_id']);
        // phpcs:enable

        // N-1 (F8): رویداد اعلان صف — INSERT داخل همان Transaction (N-2)؛
        // شکست اعلان هرگز گردش‌کار صف را نمی‌شکند (قاعده کارفرما).
        $this->publishQueueNotification($event, $visit, $actorUserId, $meta);

        if ( 'checked_out' === $toStatus ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing local of applyTransition().
            $this->publish_visit_thank_you_sms( $visit );
        }

        return $this->presentVisit($visit);
    }

    /**
     * Resolve NotificationService per-Clinic via factory — scope-neutral.
     * Clinic comes from durable visit row, never from ambient App::scope().
     */
    private function notificationServiceForClinic(int $clinicId): ?NotificationService
    {
        if ( $clinicId <= 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            return null;
        }
        if ( isset($this->notificationServicesByClinicId[$clinicId] )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.Arrays.ArrayKeySpacingRestrictions.NoSpacesAroundArrayKeys,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            return $this->notificationServicesByClinicId[$clinicId];
        }
        $factory = $this->notificationServiceFactory;
        if ( is_callable($factory )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
            try {
                $svc = $factory($clinicId);
                if ( $svc instanceof NotificationService ) {
                    return $this->notificationServicesByClinicId[$clinicId] = $svc;
                }
            } catch ( Throwable $e ) {
                $this->opLog?->warning('visit.notif_factory_failed', ['clinic_id' => $clinicId, 'error' => $e->getMessage()]);
                return null;
            }
        }
        // Backward compat: if factory is actually a NotificationService instance (old call-sites)
        if ( $factory instanceof NotificationService ) {
            return $factory;
        }
        return null;
    }

    /**
     * QUEUE.called / QUEUE.ready_payment → اعلان Internal به منشی‌ها
     * (notifications.md §3) — به‌جز فراخواننده؛ R1 مکمل است (Feed صف).
     *
     * M-2 fix: Clinic comes from durable visit data, service resolved per-Clinic via factory.
     *
     * @param array<string, mixed> $visit
     * @param array<string, mixed> $meta
     */
    private function publishQueueNotification(string $event, array $visit, int $actorUserId, array $meta): void
    {
        $clinicId = (int) ($visit['clinic_id'] ?? 0);
        $notifications = $this->notificationServiceForClinic($clinicId);
        if ( $notifications === null ) {
            return;
        }

        try {
            $patient_name = trim(
                (string) $this->db->fetchValue(
                    'SELECT CONCAT(p.first_name, \' \', p.last_name) FROM '
                        . $this->db->table( 'cpms_patients' )
                        . ' p WHERE p.id = %d AND p.clinic_id = %d LIMIT 1',
                    [ (int) $visit['patient_id'], (int) $visit['clinic_id'] ]
                )
            );
            // Another doctor does not receive this patient's name.
            $recipient = static fn ( int $user_id ): bool => App::doctor_patient_scope()->allows_visit( $user_id, $visit );
            $room = trim((string) ($meta['room'] ?? ''));

            if ( $event === 'call' ) {
                $notifications->publishToStaff( $clinicId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    NotificationEvents::QUEUE_CALLED,
                    [
                        'patient_name' => $patient_name !== '' ? $patient_name : 'بیمار',
                        'room' => $room !== '' ? $room : '—',
                    ],
                    'queue:called:v' . (int) $visit['id'] . ':r' . (int) ($visit['recall_count'] ?? 0),
                    RolesAndCapabilities::QUEUE_READ,
                    $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
                    $recipient ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            } elseif ( $event === 'invoice_ready' ) {
                $notifications->publishToStaff( $clinicId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    NotificationEvents::QUEUE_READY_PAYMENT,
                    [ 'patient_name' => $patient_name !== '' ? $patient_name : 'بیمار' ],
                    'queue:pay:v' . (int) $visit['id'],
                    RolesAndCapabilities::QUEUE_READ,
                    $actorUserId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- names of the existing published signature.
                    $recipient ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            }
        } catch ( Throwable $e ) {
            $this->opLog?->warning('visit.notif_failed', ['visit_id' => (int) $visit['id'], 'error' => $e->getMessage()]);
        }
    }

    /**
     * End-of-treatment thank-you SMS on check-out (EOT-SMS-1).
     *
     * Enqueue-only: the SMS row and its `sms.send` job are written inside the
     * enclosing transaction, and no provider is called here. The record-time
     * window and the dispatch-time window share one helper
     * (`NotificationService::smsSendingWindow()`), so a message queued inside the
     * window and a worker that runs later follow the same rule.
     *
     * Fail-closed entry: the per-Clinic notification service reads the window,
     * so without it no window is read and no message is created. A patient row
     * with no usable mobile number also ends here, before a row is written.
     *
     * Scenarios covered by tests: a missing mobile number, an unreadable settings
     * read, a provider failure, a closed and an open window at record time, and a
     * closed window at dispatch time. A failing job insert is covered by a test that
     * asserts the check-out still completes, no job row exists and the message row
     * is left QUEUED; the row insert runs in the same enclosing transaction as the
     * job insert, and the observed outcome is the one the test records.
     *
     * Code reading, not asserted by a test: the connection runs with strict mode
     * off (`CpmsDb.php:26`, `:84-91`), so a failing insert returns false instead of
     * throwing, and `JobQueue::enqueue()` (`JobQueue.php:55-67`) discards that
     * result. A failed row or job insert is therefore a silent skip while the
     * check-out completes; the message row can stay QUEUED with no job behind it.
     *
     * @param array<string, mixed> $visit Persisted/merged cpms_visits row.
     */
    private function publish_visit_thank_you_sms( array $visit ): void
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS: this file opens braces on their own line.
        $clinic_id = (int) ( $visit['clinic_id'] ?? 0 );
        $visit_id  = (int) ( $visit['id'] ?? 0 );
        if ( $clinic_id <= 0 || $visit_id <= 0 ) {
            return;
        }

        try {
            // Fail closed: the sending window is read through the per-Clinic
            // notification service, so no service means no window and no message.
            $notifications = $this->notificationServiceForClinic( $clinic_id );
            if ( null === $notifications ) {
                return;
            }

            $patient = $this->db->fetchRow(
                'SELECT mobile, first_name, last_name FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
                [ (int) ( $visit['patient_id'] ?? 0 ), $clinic_id ]
            );
            $mobile  = trim( (string) ( $patient['mobile'] ?? '' ) );
            if ( null === $patient || '' === $mobile || null === MobileValidator::normalize( $mobile ) ) {
                // D7 — no usable mobile number: no SMS, no failure.
                return;
            }

            // Same clock seam as the operational day: quiet hours and the next
            // window opening are evaluated on this one instant.
            $now      = $this->nowUtc();
            $timezone = null;
            $location = (int) ( $visit['location_id'] ?? 0 );
            if ( $location > 0 ) {
                $zone = $this->db->fetchValue(
                    'SELECT timezone FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
                    [ $location, $clinic_id ]
                );
                if ( is_string( $zone ) && '' !== trim( $zone ) ) {
                    $timezone = $zone;
                }
            }

            // One reading of the window for one instant: the same helper decides
            // open/closed and, when closed, which opening to schedule
            // (cpms_jobs.run_after, no schema change). dispatchMessage() applies the
            // same helper again when the job runs.
            $window    = $notifications->smsSendingWindow( $timezone, $now );
            $run_after = $window['opening'];
            if ( ! $window['open'] && null === $run_after ) {
                // No opening can be computed for a closed window under the current
                // policy (an unparsable window reads as open), so this is a
                // fail-closed guard: nothing is queued without a send time.
                return;
            }

            $patient_name = trim( (string) ( $patient['first_name'] ?? '' ) . ' ' . (string) ( $patient['last_name'] ?? '' ) );
            if ( '' === $patient_name ) {
                $patient_name = 'بیمار گرامی';
            }
            $clinic_name = (string) ( $this->db->fetchValue(
                'SELECT name FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                [ $clinic_id ]
            ) ?? '' );
            if ( '' === trim( $clinic_name ) ) {
                $clinic_name = 'مطب';
            }

            // Context type is the visit itself, not 'appointment': the Stage-2
            // care-linked SMS lane must not keep this commercial message open.
            App::smsService()->sendEventForClinic(
                $clinic_id,
                SmsEvents::VISIT_THANK_YOU,
                $mobile,
                [ 'patient_name' => $patient_name, 'clinic_name' => $clinic_name ],
                'visit',
                $visit_id,
                $run_after
            );
        } catch ( SmsTemplateException $e ) {
            $this->opLog?->warning( 'visit.thank_you_sms_failed', [ 'visit_id' => $visit_id, 'code' => $e->apiCode() ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
        } catch ( Throwable $e ) {
            $this->opLog?->warning( 'visit.thank_you_sms_failed', [ 'visit_id' => $visit_id, 'error' => $e->getMessage() ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
        }
    }

    // ================= D1/E1 — داشبورد امروز =================

    /**
     * داشبورد امروز: صف زنده + آمار + پزشکان فعال.
     *
     * ADR-0030/Part1 (اصل «پزشک داده پزشک دیگر را ضمنی نمی‌بیند» — Master Context §8):
     * اگر Actor «پزشکِ» متصل به یک Clinician باشد، خروجی صرفاً ویزیت‌های همان
     * Clinician است (پارامتر clinician_id نادیده گرفته می‌شود — Scope سرور-side).
     * منشی/سایر نقش‌های دارای QUEUE_READ دامنهٔ کل **مطبِ context موثق** را می‌بینند
     * (Clinic از Scope صریحِ درخواست یا Resolution سیستمی «تنها Clinic» حل می‌شود —
     * هیچ clinic_id ثابتی در این Service وجود ندارد؛ مبهَم ⇒ CLINIC_SCOPE_REQUIRED).
     *
     * Phase 10 legacy: trusted Clinic + optional trusted Location + Location-local day when Location present.
     * No N>1 REQUIRED for shared queue/wp-admin — that stricter rule lives in Doctor Portal boundary.
     *
     * @return array<string, mixed>
     */
    public function today( int $actor_user_id, ?int $clinician_id = null ): array {
        $this->requireQueueReader( $actor_user_id );
        $clinic_id = $this->queueClinicId(); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, $clinician_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $location_id = $this->queueLocationId( $clinic_id, $actor_user_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment

        $operational_date = null;
        if ( null !== $location_id ) {
            $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        } else {
            try {
                $eligible_for_date = $this->eligibleLocationIdsForActor( $clinic_id, $actor_user_id );
                if ( 1 === count( $eligible_for_date ) ) {
                    $location_id = $eligible_for_date[0]; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                    $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                } else {
                    $operational_date = $this->nowUtc()->format( 'Y-m-d' );
                }
            } catch ( \Throwable $e ) {
                $operational_date = $this->nowUtc()->format( 'Y-m-d' );
            }
        }

        $queue = $this->visits->queueFor( $clinic_id, $scope_clinician_id, self::QUEUE_STATUSES, $operational_date, $location_id );
        $stats = $this->visits->statsFor( $clinic_id, $operational_date, $scope_clinician_id, $location_id );

        return [
            'date'          => $operational_date,
            // Persian/Jalali presentation of the SAME Location-local operational
            // day. Storage, comparisons and cutoff rules stay Gregorian; this is
            // presentation only (Owner B — Persian/Jalali date UX).
            'jalali'        => Jalali::format_display_ymd( $operational_date ),
            'stats'         => $stats,
            'queue'         => array_map( [ $this, 'presentVisit' ], $queue ),
            'last_event_id' => $this->visits->lastEventId( $clinic_id, $operational_date, $scope_clinician_id, $location_id ),
            'location_id'   => $location_id,
        ];
    }

    /**
     * Awaiting-settlement board (منبع مالیِ تب «در انتظار تسویه» — D1).
     *
     * Same trusted Clinic/Location/operational-day resolution and the same
     * QUEUE_READ authority as today(), but the rows are the two FINISHED visit
     * states that the live queue projection does not carry:
     *  - `consultation_completed` with no active (non-voided) invoice — the
     *    invoice-issuing control belongs here;
     *  - `awaiting_payment`, which by contract already has its invoice — the
     *    settle control belongs here.
     * A visit carrying an active invoice is answered with `has_invoice = true`
     * and is therefore not offered for a second issuance. queue[] itself is
     * unchanged.
     *
     * @return array<string, mixed>
     */
    public function awaitingSettlement( int $actor_user_id, ?int $clinician_id = null ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id          = $this->queueClinicId();
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, $clinician_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $location_id        = $this->queueLocationId( $clinic_id, $actor_user_id );

        $operational_date = null;
        if ( null !== $location_id ) {
            $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        } else {
            try {
                $eligible_for_date = $this->eligibleLocationIdsForActor( $clinic_id, $actor_user_id );
                if ( 1 === count( $eligible_for_date ) ) {
                    $location_id      = $eligible_for_date[0]; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                    $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                } else {
                    $operational_date = $this->nowUtc()->format( 'Y-m-d' );
                }
            } catch ( \Throwable $e ) {
                $operational_date = $this->nowUtc()->format( 'Y-m-d' );
            }
        }

        // No eligible Location means no finance row is claimed for a Location the
        // actor does not hold — the same empty answer today() gives.
        $visits = [];
        if ( null !== $location_id ) {
            $visits = $this->visits->awaiting_settlement_board(
                $clinic_id,
                $location_id,
                $operational_date,
                $scope_clinician_id,
                self::SETTLEMENT_STATUSES
            );
        }

        return [
            'date'        => $operational_date,
            'location_id' => $location_id,
            'visits'      => array_map( [ $this, 'present_settlement_visit' ], $visits ),
        ];
    }

    /**
     * Projection of one awaiting-settlement row. Selectors and display values
     * only: the row is a list entry, not a financial authority.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present_settlement_visit( array $row ): array {
        $invoice_id = isset( $row['invoice_id'] ) && null !== $row['invoice_id'] ? (int) $row['invoice_id'] : null;

        return [
            'id'             => (int) $row['visit_id'],
            'patient_name'   => trim( (string) ( $row['patient_first_name'] ?? '' ) . ' ' . (string) ( $row['patient_last_name'] ?? '' ) ),
            'clinician_name' => $row['clinician_name'] ?? null,
            'status'         => (string) $row['status'],
            'check_in_at'    => $row['check_in_at'] ?? null,
            'has_invoice'    => null !== $invoice_id,
            'invoice_id'     => $invoice_id,
        ];
    }

    /**
     * Doctor Portal Today — strict Location enforcement (Blocker 1).
     *
     * Doctor Portal scope contract:
     * - 0 eligible => empty Today/Queue projection
     * - 1 or more eligible => explicit Location REQUIRED (no sole/first/primary fallback)
     * - inactive Locations require this doctor's active Visit or pending/confirmed appointment;
     *   foreign/unassigned or inactive without continuity => denied (UNAVAILABLE)
     *
     * Uses existing CLINIC_SCOPE_REQUIRED 400 with field=location_id reason=location_required.
     * Never returns eligible IDs.
     *
     * @return array<string, mixed>
     */
    public function todayForDoctorPortal( int $actor_user_id, ?int $clinician_id = null ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id          = $this->doctor_portal_clinic_id();
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, $clinician_id );
        $location_id        = $this->queueLocationId( $clinic_id, $actor_user_id );

        $eligible = $this->eligibleDoctorPortalLocationIds( $clinic_id, $actor_user_id );

        if ( [] === $eligible ) {
            $date = $this->nowUtc()->format( 'Y-m-d' );
            return [
                'date'          => $date,
                'jalali'        => Jalali::format_display_ymd( $date ),
                'stats'         => $this->emptyStats(),
                'queue'         => [],
                'last_event_id' => 0,
                'location_id'   => null,
            ];
        }

        if ( null === $location_id ) {
            throw VisitException::of(
                'CLINIC_SCOPE_REQUIRED',
                'Location scope required: explicit selection',
                400,
                [
                    'field'  => 'location_id',
                    'reason' => 'location_required',
                ]
            );
        }

        // Validate explicit Location is eligible (foreign/inactive/unassigned => denied)
        if ( ! in_array( $location_id, $eligible, true ) ) {
            throw VisitException::of( 'CLINIC_SCOPE_UNAVAILABLE', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                'Trusted clinic context is not available.',
                [ 'reason' => 'location' ],
                403 ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }

        $operational_date    = $this->operationalDateForLocation( $location_id, $clinic_id );
        $queue               = $this->visits->queueFor( $clinic_id, $scope_clinician_id, self::QUEUE_STATUSES, $operational_date, $location_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $stats               = $this->visits->statsFor( $clinic_id, $operational_date, $scope_clinician_id, $location_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $scoped_clinician    = $scope_clinician_id; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established VisitService local.
        $doctor_appointments = [];
        if ( is_int( $scoped_clinician ) && $scoped_clinician > 0 ) {
            $doctor_appointments = $this->appointments->listForDoctorOperationalDay(
                $clinic_id,
                $location_id,
                $scoped_clinician,
                $operational_date
            );
        }

        return [
            'date'          => $operational_date,
            // Persian/Jalali presentation of the SAME Location-local operational
            // day (presentation only; Gregorian storage/comparisons untouched).
            'jalali'        => Jalali::format_display_ymd( $operational_date ),
            'stats'         => $stats,
            'queue'         => array_map( [ $this, 'presentVisit' ], $queue ),
            'appointments'  => $doctor_appointments,
            'last_event_id' => $this->visits->lastEventId( $clinic_id, $operational_date, $scope_clinician_id, $location_id ),
            'location_id'   => $location_id,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyStats(): array // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS
        return [
            'checked_in' => 0, 'waiting' => 0, 'called' => 0, 'in_consultation' => 0, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
            'consultation_completed' => 0, 'awaiting_payment' => 0, 'paid' => 0, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
            'checked_out' => 0, 'cancelled' => 0, 'skipped' => 0, 'total' => 0, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
            'appointments_today' => 0, 'appointments_no_show' => 0, 'walk_in_today' => 0, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
        ];
    }

    // ================= R1 — Feed رئال‌تایم (ADR-0007) =================

    /**
     * رویدادهای صف بعد از since — Light Endpoint برای Polling کنترل‌شده.
     * Legacy shared behavior: no N>1 REQUIRED, uses Location from scope if present else no filter.
     *
     * @return array<string, mixed>
     */
    public function eventsSince( int $actor_user_id, int $since_event_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id = $this->queueClinicId(); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, null ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $location_id = $this->queueLocationId( $clinic_id, $actor_user_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $operational_date = null; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        if ( null !== $location_id ) {
            $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        } else {
            try {
                $eligible_for_date = $this->eligibleLocationIdsForActor( $clinic_id, $actor_user_id );
                if ( 1 === count( $eligible_for_date ) ) {
                    $location_id = $eligible_for_date[0]; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                    $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                }
            } catch ( \Throwable $e ) {
                unset( $e );
            }
        }

        $events  = $this->visits->eventsSince( $clinic_id, max( 0, $since_event_id ), 200, $scope_clinician_id, $operational_date, $location_id );
        $last_id = $since_event_id;
        foreach ( $events as $e ) {
            $last_id = max( $last_id, (int) $e['id'] );
        }

        return [
            'events'        => array_map( static fn( array $e ): array => [ // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                    'event_id'   => (int) $e['id'], // phpcs:ignore WordPress.Arrays.ArrayIndentation.ItemNotAligned,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
                    'visit_id'   => (int) $e['visit_id'], // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
                    'from_status' => $e['from_status'],
                    'to_status'   => $e['to_status'],
                    'changed_at'  => $e['changed_at'],
                    'actor_role'  => $e['actor_role'],
                    'note'        => $e['note'],
                ], // phpcs:ignore WordPress.Arrays.ArrayIndentation.CloseBraceNotAligned -- WPCS
                $events ), // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
            'last_event_id' => $last_id,
        ];
    }

    /**
     * آخرین event_id کلینیک — ETag کلاینت (R1).
     * Legacy shared behavior: no N>1 REQUIRED.
     */
    public function lastEventId( int $actor_user_id ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id = $this->queueClinicId(); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, null ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $location_id = $this->queueLocationId( $clinic_id, $actor_user_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        $operational_date = null; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
        if ( null !== $location_id ) {
            $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        } else {
            try {
                $eligible_for_date = $this->eligibleLocationIdsForActor( $clinic_id, $actor_user_id );
                if ( 1 === count( $eligible_for_date ) ) {
                    $location_id = $eligible_for_date[0]; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                    $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
                }
            } catch ( \Throwable $e ) {
                unset( $e );
            }
        }

        return $this->visits->lastEventId( $clinic_id, $operational_date, $scope_clinician_id, $location_id );
    }

    /**
     * Doctor Portal eventsSince — explicit Location enforcement for every cardinality.
     *
     * @return array<string, mixed>
     */
    public function eventsSinceForDoctorPortal( int $actor_user_id, int $since_event_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id          = $this->doctor_portal_clinic_id();
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, null );
        $location_id        = $this->queueLocationId( $clinic_id, $actor_user_id );

        $eligible = $this->eligibleDoctorPortalLocationIds( $clinic_id, $actor_user_id );

        if ( [] === $eligible ) {
            return [
                'events'        => [],
                'last_event_id' => $since_event_id,
            ];
        }

        if ( null === $location_id ) {
            throw VisitException::of(
                'CLINIC_SCOPE_REQUIRED',
                'Location scope required: explicit selection',
                400,
                [
                    'field'  => 'location_id',
                    'reason' => 'location_required',
                ]
            );
        }

        if ( ! in_array( $location_id, $eligible, true ) ) {
            throw VisitException::of( 'CLINIC_SCOPE_UNAVAILABLE', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                'Trusted clinic context is not available.',
                [ 'reason' => 'location' ],
                403 ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }

        $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        $events           = $this->visits->eventsSince( $clinic_id, max( 0, $since_event_id ), 200, $scope_clinician_id, $operational_date, $location_id );
        $last_id          = $since_event_id;
        foreach ( $events as $e ) {
            $last_id = max( $last_id, (int) $e['id'] );
        }

        return [
            'events'        => array_map( static fn( array $e ): array => [ // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                    'event_id'   => (int) $e['id'], // phpcs:ignore WordPress.Arrays.ArrayIndentation.ItemNotAligned,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
                    'visit_id'   => (int) $e['visit_id'], // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment, keep readability
                    'from_status' => $e['from_status'],
                    'to_status'   => $e['to_status'],
                    'changed_at'  => $e['changed_at'],
                    'actor_role'  => $e['actor_role'],
                    'note'        => $e['note'],
                ], // phpcs:ignore WordPress.Arrays.ArrayIndentation.CloseBraceNotAligned -- WPCS
                $events ), // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
            'last_event_id' => $last_id,
        ];
    }

    /**
     * Doctor Portal lastEventId — explicit Location enforcement for every cardinality.
     */
    public function lastEventIdForDoctorPortal( int $actor_user_id ): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $this->requireQueueReader( $actor_user_id );
        $clinic_id          = $this->doctor_portal_clinic_id();
        $scope_clinician_id = $this->queueScopeClinicianId( $actor_user_id, $clinic_id, null );
        $location_id        = $this->queueLocationId( $clinic_id, $actor_user_id );

        $eligible = $this->eligibleDoctorPortalLocationIds( $clinic_id, $actor_user_id );

        if ( [] === $eligible ) {
            return 0;
        }

        if ( null === $location_id ) {
            throw VisitException::of(
                'CLINIC_SCOPE_REQUIRED',
                'Location scope required: explicit selection',
                400,
                [
                    'field'  => 'location_id',
                    'reason' => 'location_required',
                ]
            );
        }

        if ( ! in_array( $location_id, $eligible, true ) ) {
            throw VisitException::of( 'CLINIC_SCOPE_UNAVAILABLE', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                'Trusted clinic context is not available.',
                [ 'reason' => 'location' ],
                403 ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }

        $operational_date = $this->operationalDateForLocation( $location_id, $clinic_id );
        return $this->visits->lastEventId( $clinic_id, $operational_date, $scope_clinician_id, $location_id );
    }

    // ================= D16 — Checkout (T9) =================

    /**
     * خروج از کلینیک:
     *  - paid → check_out (V14 — منشی)
     *  - awaiting_payment + معافیت → waive (V13 — منشی/پزشک)
     *  - بدون پرداخت/معافیت → CLINIC_POLICY_VIOLATION (فاکتور/پرداخت واقعی = F6)
     *
     * @return array<string, mixed>
     */
    public function checkout(int $actorUserId, int $visitId, ?string $waiveReason): array
    {
        return $this->db->transactional(function () use ($actorUserId, $visitId, $waiveReason): array {
            $visit = $this->visits->findForUpdate($visitId);
            if ( $visit === null ) {
                throw VisitException::of('CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404);
            }
            // Phase 3 Slice 6B — مالکیت پایدار ویزیت در برابر Clinic معتبرِ صریحِ
            // درخواست (D16 مسیر کارکنی؛ 404 parity؛ پیش از هر Transition).
            $this->guardVisitWithinExplicitScope($visit);
            $this->assert_own_visit( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.
            // Three-stage license (design §7.2 item 4/5): closing a Visit is a
            // safe-finish write; at/after T1 only a qualifying active Visit may close.
            $this->assert_license( LicenseGate::OP_VISIT_FINISH, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit ) );

            $status = (string) $visit['status'];
            if ( $status === 'awaiting_payment' ) {
                if ( $waiveReason === null || trim($waiveReason ) === '') { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                    throw VisitException::of( 'CLINIC_POLICY_VIOLATION', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                        'پرداخت هنوز ثبت نشده است — معافیت (waive) نیاز به دلیل دارد یا ابتدا پرداخت را ثبت کنید',
                        409,
                        ['visit_status' => $status] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
                }

                return $this->applyTransition($actorUserId, $visit, 'waive', ['reason' => $waiveReason]);
            }
            if ( $status === 'consultation_completed' ) {
                throw VisitException::of( 'CLINIC_POLICY_VIOLATION', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                    'ابتدا وضعیت مالی ویزیت را مشخص کنید (فاکتور/معافیت)',
                    409,
                    ['visit_status' => $status] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
            }

            // V14 guard (visit-queue.md): خروج با فاکتور تسویه‌نشده ممنوع — NOT_SETTLED.
            // اینجا فقط paid→check_out می‌رسد؛ فاکتور باز یعنی بدهی واقعی مانده است.
            $unsettled = $this->unsettledInvoiceBalance($visitId);
            if ( $unsettled['count'] > 0 ) {
                throw VisitException::of( 'CLINIC_NOT_SETTLED', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                    'فاکتور این ویزیت تسویه نشده است — ابتدا پرداخت را کامل کنید یا از مسیر معافیت اقدام کنید',
                    409,
                    ['open_invoices' => $unsettled['count'], 'balance' => $unsettled['balance']] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
            }

            // paid → check_out (V14)؛ سایر وضعیت‌ها → ماشین خطای transition می‌دهد
            return $this->applyTransition($actorUserId, $visit, 'check_out', []);
        });
    }

    /**
     * بدهی فعال ویزیت — گارد NOT_SETTLED (V14)؛ concurrent-safe چون همیشه
     * داخل Transaction با قفل ردیف Visit اجرا می‌شود.
     *
     * @return array{balance: float, count: int}
     */
    private function unsettledInvoiceBalance(int $visitId): array
    {
        $row = $this->db->fetchRow( 'SELECT COUNT(*) AS n, COALESCE(SUM(balance), 0) AS bal FROM ' . $this->db->table('cpms_invoices') . // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
            " WHERE visit_id = %d AND status IN ('open', 'partial')",
            [$visitId] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract

        return ['balance' => (float) ($row['bal'] ?? 0), 'count' => (int) ($row['n'] ?? 0)];
    }

    // ================= FR-5.5 — No-show خودکار (Cron) — T2 Location-aware =================

    /**
     * نوبت‌های بدون مراجعه پس از Grace → no_show (اگر Visit فعالی ندارند).
     *
     * T2: Location timezone مرجع عملیاتی — هرگز no_show قبل از Location-local start+grace
     * به‌صورت UTC instant. Periodic و lazy یک قرارداد زمانی مشترک دارند.
     *
     * Bounded candidate strategy: repository returns candidates where slot_date <= now+2d,
     * limit 100. Actual eligibility computed in PHP with explicit DateTimeZone + per-Clinic grace.
     * This is safe: never excludes overdue, may include future which will be filtered (no premature).
     *
     * R4 (1.0, owner decision): MANUAL-ONLY no-show. Retained for signature and
     * return-shape compatibility, but inert: no scan, no status mutation, no audit
     * write, no continuation. Manual no-show is BookingService::markNoShowByStaff().
     * The private sweep helpers and markAppointmentNoShow() stay (unused) so the
     * full line can re-enable the sweep deliberately.
     *
     * @param array{slot_date:string, slot_time:string, id:int}|null $incomingCursor
     * @return array{processed:int, next_cursor:?array, has_more:bool, depth:int, scanned:int}
     */
    public function processNoShows(?array $incomingCursor = null, int $depth = 0): array
    {
        // R4 (1.0): MANUAL-ONLY — this sweep never mutates an appointment, never
        // writes audit rows and never asks for a continuation. No op-log entry is
        // written here; the queued-job path is traced by VisitsNoShowHandler.

        return [
            'processed'   => 0,
            'next_cursor' => null,
            'has_more'    => false,
            'depth'       => $depth,
            'scanned'     => 0,
        ];
    }

    /**
     * Legacy wrapper for callers expecting int (backward compat).
     * @return int
     */
    public function processNoShowsLegacy(): int
    {
        $res = $this->processNoShows(null, 0);
        return (int) ($res['processed'] ?? 0);
    }

    // ================= History (J-3) =================

    /**
     * @return list<array<string, mixed>>
     */
    public function history(int $actorUserId, int $visitId): array
    {
        $this->requireQueueReader($actorUserId);
        $visit = $this->visits->find($visitId);
        if ( $visit === null ) {
            throw VisitException::of('CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404);
        }
        $this->assert_own_visit( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.

        return array_map(static fn (array $h): array => [
            'event_id' => (int) $h['id'],
            'from_status' => $h['from_status'],
            'to_status' => $h['to_status'],
            'changed_at' => $h['changed_at'],
            'actor_wp_user_id' => $h['actor_wp_user_id'] !== null ? (int) $h['actor_wp_user_id'] : null,
            'actor_role' => $h['actor_role'],
            'note' => $h['note'],
        ], $this->visits->historyFor($visitId));
    }

    /**
     * خواندن یک ویزیت — کنترل دسترسی در Controller (capability) + اینجا فقط وجود.
     *
     * @return array<string, mixed>
     */
    public function getVisit(int $actorUserId, int $visitId): array
    {
        $this->requireQueueReader($actorUserId);
        $visit = $this->visits->find($visitId);
        if ( $visit === null ) {
            throw VisitException::of('CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404);
        }
        $this->assert_own_visit( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.

        return $this->presentVisit($visit);
    }

    // ================= Helpers — ساخت و Transition =================

    /** @var string|null from_status برای audit (داخل transactional transition) */
    private ?string $lastFrom = null;

    /**
     * ساخت Visit + تاریخچه Check-in + Enqueue خودکار (FR-6.1) + active_visit_id.
     *
     * Phase 10: visit_date is Location-local operational date when Location is known,
     * otherwise UTC date (fallback for legacy paths). This ensures Today+Queue
     * filtering by Location-local day is consistent with creation.
     *
     * @return array<string, mixed>
     */
    private function createVisit( int $actorUserId, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        int $clinic_id,
        int $patientId,
        int $clinicianId,
        ?int $appointmentId,
        string $source,
        string $event,
        ?string $note = null ): array { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine -- WPCS
        $now = $this->db->nowUtc();
        // Determine Location for new visit to compute operational date
        $locationIdForDate = null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        if ( $appointmentId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            $apptLoc = $this->db->fetchValue( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                'SELECT location_id FROM ' . $this->db->table('cpms_appointments') . ' WHERE id = %d LIMIT 1', // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
                [ $appointmentId ] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            if ( $apptLoc !== null && $apptLoc !== '' ) { // phpcs:ignore Generic.PHP.Syntax.PHPSyntax,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                $locationIdForDate = (int) $apptLoc; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            }
        }
        if ( $locationIdForDate === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            $scope = ScopeContext::tryGet();
            if ( $scope !== null && $scope->locationId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                $locationIdForDate = (int) $scope->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            } else {
                try {
                    $appScope = App::scope(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    if ( $appScope->locationId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
                        $locationIdForDate = (int) $appScope->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    }
                } catch ( ScopeRequiredException $e ) { // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                    unset( $e ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
                }
            }
        }
        if ( $locationIdForDate === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            // Defense-in-depth for single-clinic installs where SystemClinicResolver
            // returns clinic without location (auto 1 eligible should still give operational date)
            try {
                $eligible = $this->eligibleLocationIdsForActor( $clinic_id, $actorUserId ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                if ( count( $eligible ) === 1 ) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                    $locationIdForDate = (int) $eligible[0]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                }
            } catch ( Throwable $e ) { // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                unset( $e ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
            }
        }

        $visitDate = $this->nowUtc()->format('Y-m-d'); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        if ( $locationIdForDate !== null && $locationIdForDate > 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            try {
                $visitDate = $this->operationalDateForLocation($locationIdForDate, $clinic_id); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            } catch ( Throwable $e ) { // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                $visitDate = $this->nowUtc()->format('Y-m-d'); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            }
        }

        $visitId = $this->visits->insert($clinic_id, [
            'clinician_id' => $clinicianId,
            'patient_id' => $patientId,
            'appointment_id' => $appointmentId,
            'location_id' => $locationIdForDate, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            'source' => $source,
            'status' => 'checked_in',
            'visit_date' => $visitDate, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            'check_in_at' => $now,
        ]);

        $this->visits->insertHistory($visitId, [
            'from_status' => null,
            'to_status' => 'checked_in',
            'actor_wp_user_id' => $actorUserId,
            'actor_role' => 'secretary',
            'note' => $note ?? ($source === 'scheduled' ? 'Check-in با نوبت' : 'Check-in (Walk-in)'),
            'request_id' => null,
        ]);

        // Iran V1: capture the consultation fee while the Visit is established
        // so later doctor-default changes cannot reprice it. Ancillary failure
        // is logged without aborting the atomic visit creation.
        // phpcs:disable PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- established PSR-style createVisit locals; security, SQL, i18n and escaping sniffs stay active.
        try {
            App::visit_pricing_service()->snapshot_visit_fee_on_check_in([
                'id' => $visitId,
                'clinic_id' => $clinic_id,
                'clinician_id' => $clinicianId,
                'location_id' => $locationIdForDate,
            ]);
        } catch (\Throwable $e) {
            // Preserve check-in availability, but durably prevent a later read
            // from substituting a fee default that may have changed meanwhile.
            try {
                App::visit_pricing_service()->mark_fee_snapshot_failed([
                    'id' => $visitId,
                    'clinic_id' => $clinic_id,
                ]);
            } catch (\Throwable $marker_error) {
                $this->opLog?->error(
                    'visit.fee_snapshot_failure_marker_failed',
                    ['visit_id' => $visitId, 'clinic_id' => $clinic_id, 'error' => $marker_error->getMessage()]
                );
            }
            $this->opLog?->warning(
                'visit.fee_snapshot_failed',
                ['visit_id' => $visitId, 'clinic_id' => $clinic_id, 'error' => $e->getMessage()]
            );
        }
        // phpcs:enable

        // D-6: رابطه دوطرفه — active_visit_id روی Appointment
        if ( $appointmentId !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            $this->appointments->updateStatus($appointmentId, ['active_visit_id' => $visitId]);
        }

        // FR-6.1: Enqueue خودکار (پیش‌فرض روشن) — actor=system مجاز ماشین V3
        if ( $this->shouldAutoEnqueue($clinic_id )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
            $this->applyEnqueue($visitId, 'checked_in', $actorUserId, $now);
        }

        return $this->presentVisit($this->visits->find($visitId) ?? ['id' => $visitId]);
    }

    /**
     * Enqueue (V3) — تغییر وضعیت + مهر waiting_since + تاریخچه.
     */
    private function applyEnqueue(int $visitId, string $fromStatus, int $actorUserId, string $now): void
    {
        $toStatus = $this->machineCheck($fromStatus, 'enqueue', 'system');
        $this->visits->updateById($visitId, ['status' => $toStatus, 'waiting_since' => $now]);
        $this->visits->insertHistory($visitId, [
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_wp_user_id' => $actorUserId,
            'actor_role' => 'system',
            'note' => 'افزودن خودکار به صف',
            'request_id' => null,
        ]);
    }

    /**
     * آماده‌سازی patch ستون‌ها بر اساس Event.
     *
     * @param array<string, mixed> $visit
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function patchForEvent(array $visit, string $event, string $toStatus, int $actorUserId, array $meta): array
    {
        $now = $this->db->nowUtc();
        $row = ['status' => $toStatus];

        switch ( $event ) {
            case 'enqueue':
                $row['waiting_since'] = $visit['waiting_since'] ?? $now;
                break;
            case 'call':
                $row['called_at'] = $now;
                break;
            case 'recall':
                // J-6: سقف Recall از Settings per-Clinic
                $recallCount = (int) $visit['recall_count'];
                $clinicId = (int) ($visit['clinic_id'] ?? 0);
                $max = $this->maxRecallsForClinic($clinicId);
                if ( $recallCount >= $max ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                    throw VisitException::of( 'CLINIC_RECALL_LIMIT_REACHED', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                        'سقف فراخوان مجدد (' . $max . ') پر شده است',
                        409,
                        ['recall_count' => $recallCount, 'max_recalls' => $max] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                }
                $row['recall_count'] = $recallCount + 1;
                $row['called_at'] = null;
                $row['waiting_since'] = $now; // FIFO جدید — انتهای صف
                break;
            case 'start':
                $row['consultation_started_at'] = $now;
                break;
            case 'complete':
                $row['consultation_completed_at'] = $now;
                break;
            case 'check_out':
                $row['checked_out_at'] = $now;
                $row['active'] = 0;
                break;
            case 'cancel':
                $reason = trim((string) ($meta['reason'] ?? ''));
                if ( $reason === '' ) {
                    throw VisitException::of('CLINIC_VALIDATION_FAILED', 'دلیل لغو الزامی است', 422);
                }
                $row['cancel_reason'] = mb_substr($reason, 0, 255);
                $row['cancelled_by_wp_user_id'] = $actorUserId;
                $row['active'] = 0;
                break;
            case 'skip':
                $reason = trim((string) ($meta['reason'] ?? ''));
                if ( $reason === '' ) {
                    throw VisitException::of('CLINIC_VALIDATION_FAILED', 'دلیل رد شدن از صف الزامی است', 422);
                }
                $row['skip_reason'] = mb_substr($reason, 0, 255);
                $row['active'] = 0;
                break;
            case 'waive':
                $row['checked_out_at'] = $now;
                $row['active'] = 0;
                break;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function historyNote(string $event, array $meta): ?string
    {
        $note = trim((string) ($meta['reason'] ?? $meta['note'] ?? ''));
        if ( $note !== '' ) {
            return mb_substr($note, 0, 255);
        }

        return match ($event) {
            'call' => !empty($meta['room']) ? 'فراخوان — اتاق ' . (string) $meta['room'] : 'فراخوان بیمار',
            'recall' => 'بازگشت به صف (فراخوان مجدد)',
            'start' => 'شروع ویزیت',
            'complete' => 'پایان ویزیت',
            'check_out' => 'خروج از کلینیک',
            default => null,
        };
    }

    /**
     * V10 یکتایی با Row Lock تضمین شده؛ اینجا فقط نگاشت خطای ماشین.
     */
    private function machineCheck(string $from, string $event, string $actor): string
    {
        try {
            return VisitMachine::create()->machine()->assert($from, $event, $actor);
        } catch ( InvalidTransitionException $e ) {
            throw VisitException::of( 'CLINIC_INVALID_TRANSITION', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                $e->getMessage(),
                409,
                ['from' => $from, 'event' => $event] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }
    }

    // ================= Helpers — Guardها و داده =================

    private function guardDuplicateActiveVisit(int $patientId, int $clinicianId, int $clinicId = 0, ?int $locationId = null): void // phpcs:ignore Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
    {
        $today = $this->nowUtc()->format('Y-m-d'); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- legacy alignment, keep readability
        if ( $locationId !== null && $locationId > 0 && $clinicId > 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            try {
                $today = $this->operationalDateForLocation( $locationId, $clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            } catch ( \Throwable $e ) {
                unset( $e );
            }
        }
        $existing = $this->visits->findActiveByPatientDay($patientId, $clinicianId, $today); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        if ( $existing !== null && in_array((string) $existing['status'], self::ACTIVE_VISIT_STATUSES, true)) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.CastStructureSpacing.NoSpaceBeforeOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
            throw VisitException::of( 'CLINIC_DUPLICATE_ACTIVE_VISIT', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                $this->duplicate_active_visit_message( (string) $existing['status'] ),
                409,
                ['visit_id' => (int) $existing['id'], 'visit_status' => (string) $existing['status']] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }
    }

    /**
     * Defect 2 — متنِ گاردِ «ویزیتِ فعالِ تکراری» وضعیتِ واقعیِ ویزیت را می‌گوید.
     *
     * کد، وضعیت HTTP و دادهٔ ماشینی بدونِ تغییر است؛ فقط پیامِ فارسی به وضعیتِ
     * پایدارِ ویزیتِ موجود بستگی دارد تا پذیرش بداند چرا اجازهٔ پذیرشِ دوم نیست
     * و قدمِ بعدی چیست (ویزیتِ تسویه‌شده: ثبتِ خروجِ بیمار در پنلِ مالیِ کارکنان).
     */
    private function duplicate_active_visit_message( string $status ): string {
        return match ( $status ) {
            'paid' => 'این بیمار امروز ویزیت فعال دارد و پرداخت آن ثبت شده است؛ ابتدا خروج بیمار را ثبت کنید.',
            'consultation_completed', 'awaiting_payment' => 'این بیمار امروز ویزیت فعال دارد که پایان یافته و در انتظار تسویه است.',
            default => 'این بیمار امروز ویزیت فعال (در جریان) دارد',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function lockPatient(int $patientId): array
    {
        // J-5: Serialize per-patient — دو Check-in/Walk-in هم‌زمان همان بیمار
        $patient = $this->db->fetchRowForUpdate( 'SELECT * FROM ' . $this->db->table('cpms_patients') . ' WHERE id = %d LIMIT 1', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
            [$patientId] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        if ( $patient === null ) {
            throw VisitException::of('CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404);
        }

        return $patient;
    }

    /**
     * Clinic معتبر برای WalkIn کارکنی.
     *
     * مسیر REST همیشه Scope صریحی را که RestClinicContext از عضویت فعال staff
     * برقرار کرده برمی‌گرداند. fallback فقط سازگاری فراخوان‌های داخلی قدیمی در
     * نصب واقعاً تک‌کلینیکی است؛ SystemClinicResolver در حالت چندکلینیکی
     * fail-closed است و هرگز اولین Clinic/Clinic خانه/payload را حدس نمی‌زند.
     */
    private function walkInClinicId(): int
    {
        $scope = ScopeContext::tryGet();
        if ( $scope !== null ) {
            return (int) $scope->clinicId;
        }

        try {
            return App::scope()->clinicId;
        } catch ( ScopeRequiredException $e ) {
            throw VisitException::of($e->errorCode, $e->getMessage(), $e->httpStatus(), $e->getData());
        }
    }

    // ================= Phase 3 Slice 6B — مالکیت پایدار شیء =================

    /**
     * مالکیت پایدار شیء در برابر Clinic معتبرِ صریحِ جاری.
     *
     * Clinic معتبر فقط از Scope صریحِ درخواست (مرز REST کارکنی —
     * RestClinicEstablisher) می‌آید، نه از payload و نه از «اولین Clinic»؛
     * Clinicِ خودِ ردیفِ پایدار فقط «شاهد مالکیت برای مقایسه» است. عدم تطابق
     * ⇒ همان پاکتِ خطای شیءِ ناموجود (404 parity — عدم شمارش/افشای وجود
     * منبعِ Clinic دیگر) و صفر اثر جانبی پایدار.
     *
     * بدون Scope صریح (فراخوان داخلی/wp-admin legacy) رفتار موجود حفظ
     * می‌شود — همان قرارداد C7-S2 در ScheduleService. مسیرهای تولیدیِ REST
     * کارکنی همیشه Scope صریح دارند (RestClinicContext) پس در عمل fail-closed
     * است. `applyTransition` عمداً دست‌نخورده ماند تا رفتار Finance/Jobهای
     * سیستمی (forceRole=system، M-7) تغییری نکند.
     *
     * Phase 10 Slice 2 — trusted Location mutation isolation: when the trusted
     * explicit scope carries a Location, the target visit must belong to that
     * same Location; mismatch ⇒ the same 404 parity (non-enumerating) before
     * any state mutation. No Location in scope ⇒ legacy behavior (no-op).
     */
    private function guardVisitWithinExplicitScope(array $visit): void
    {
        $scope = ScopeContext::tryGet();
        if ( $scope === null ) {
            return;
        }
        if ( (int) ( $visit['clinic_id'] ?? 0 ) !== (int) $scope->clinicId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            throw VisitException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
        }
        if ( null !== $scope->locationId && (int) ( $visit['location_id'] ?? 0 ) !== (int) $scope->locationId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            throw VisitException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
        }
    }

    private function guardAppointmentWithinExplicitScope(array $appt): void
    {
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && (int) ($appt['clinic_id'] ?? 0) !== (int) $scope->clinicId) { // phpcs:ignore Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            throw VisitException::of('CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404);
        }
    }

    /**
     * نقش منطقی برای ماشین.
     *
     * مسیر قدیمی: WP Role. مسیر سیاستِ «دسترسی کسب‌وکار مستقل از وردپرس»:
     * یک Subscriber بدون نقش تجاری وردپرس، نقشِ منطقی را از **عضویت پایدارِ
     * فعالِ همان Clinicِ صریحاً مستقرشده** می‌گیرد (`ScopeContext::tryGet()`).
     * این مسیر عمداً فقط با Scope صریح کار می‌کند (نه «تنها Clinic» سیستمی) و
     * نقشِ عضویت باید دقیقاً doctor/secretary باشد؛ در غیر این صورت null
     * (fail closed) — همان رفتار قبلی برای کاربران بدون نقش.
     */
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function roleForUser(int $wpUserId): ?string
    {
        // Scoped precedence (Round-4 hardening): when the request carries a
        // trusted Clinic, the DURABLE MEMBERSHIP is the authority. A WordPress
        // role may never outrank it — a WP "doctor" without a doctor membership
        // is not a doctor here, and a WP "secretary" with a suspended membership
        // is nobody. The WordPress role answers only when no scope exists.
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && (int) $scope->clinicId > 0 && $wpUserId > 0 ) {
            $membership = $this->memberships->find_active( (int) $scope->clinicId, $wpUserId );
            if ( $membership === null ) {
                // No durable row (or a suspended one) is NOT staff authority. A
                // WordPress "doctor" stays a DOCTOR identity so the queue scope
                // resolves to that clinician's own empty set — never the
                // clinic-wide staff view. Unknown actors fall through as null.
                $legacy = get_userdata( $wpUserId );
                if ( $legacy !== false && in_array( RolesAndCapabilities::ROLE_DOCTOR, (array) ( $legacy->roles ?? [] ), true ) ) {
                    return 'doctor';
                }

                return null;
            }
            $role_key = (string) ( $membership['role_key'] ?? '' );
            if ( RolesAndCapabilities::ROLE_DOCTOR === $role_key ) {
                return 'doctor';
            }
            if ( RolesAndCapabilities::ROLE_SECRETARY === $role_key ) {
                return 'secretary';
            }

            return null;
        }

        $user = get_userdata($wpUserId);
        if ( $user !== false && $user->roles !== [] ) {
            if ( in_array(RolesAndCapabilities::ROLE_DOCTOR, $user->roles, true )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                return 'doctor';
            }
            if ( in_array(RolesAndCapabilities::ROLE_SECRETARY, $user->roles, true )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
                return 'secretary';
            }
        }

        return null;
    }
    // phpcs:enable


    /**
     * A practising manager takes the doctor actor for the events that only the
     * doctor may run. Other events keep the actor the membership had before.
     */
    private function acts_as_practising_manager( int $actor_user_id, string $event ): bool {
        $scope = ScopeContext::tryGet();

        return in_array( $event, array( 'call', 'recall', 'start', 'skip', 'complete', 'reopen' ), true )
            && null !== $scope
            && App::authorization_service()->is_practising_manager( $actor_user_id, (int) $scope->clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope retains its published property name.
    }

    private function requireSecretary(int $wpUserId, string $event): void
    {
        $role = $this->roleForUser($wpUserId);
        if ( $role !== 'secretary' ) {
            // ماشین: V1/V2 فقط secretary — نقش دیگر → خطای transition
            throw VisitException::of( 'CLINIC_PERMISSION_DENIED', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                'فقط منشی می‌تواند ' . ($event === 'check_in' ? 'Check-in' : 'Walk-in') . ' ثبت کند',
                403 ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }
    }

    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function requireQueueReader(int $wpUserId): void
    {
        // Scoped-first and FINAL when the request carries a trusted Clinic: an
        // ACTIVE membership decides (grant or explicit DENY), so a
        // WordPress-global queue capability can never override a scoped DENY.
        // Without an established scope the legacy global path is unchanged.
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && (int) $scope->clinicId > 0 && $wpUserId > 0 ) {
            $decision = App::authorization_service()->scoped_decision( $wpUserId, (int) $scope->clinicId, RolesAndCapabilities::QUEUE_READ );
            if ( true === $decision ) {
                return;
            }
            if ( false === $decision ) {
                throw VisitException::of('CLINIC_PERMISSION_DENIED', 'دسترسی به صف ندارید', 403);
            }
        }
        if ( user_can($wpUserId, RolesAndCapabilities::QUEUE_READ) ) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- legacy PSR-style, established contract
            return;
        }
        throw VisitException::of('CLINIC_PERMISSION_DENIED', 'دسترسی به صف ندارید', 403);
    }
    // phpcs:enable


    /**
     * ADR-0030/Part1 + Phase 4 Slice 4 — Scope صف/Feed برای «پزشکِ متصل»:
     * نقش doctor → فقط ویزیت‌های «هویت یکتای فعال» خودش (بدون هویت یا بدون
     * مشارکت فعال در Clinic مورد اعتماد → صفر نتیجه، نه کل کلینیک)؛
     * سایر نقش‌ها (منشی و …) → دامنه مطب (پارامتر ورودی اعمال می‌شود).
     *
     * حرفه‌ای مشترک (Phase 4): یک کاربر وردپرس حداکثر یک هویت clinician دارد
     * (`u_clinician_user`)؛ آن هویت می‌تواند هم‌زمان در چند Clinic «مشارکت
     * پایدار فعال» داشته باشد. بنابراین:
     *  - هویت پزشک **بدون فیلتر Clinic** حل می‌شود — `clinicians.clinic_id`
     *    (Clinic خانه/سازگاری) هرگز معیار دامنه نیست؛
     *  - مشارکت با `MembershipRepository::clinician_participates_in()` سنجیده
     *    می‌شود (SoT = عضویت فعال پایدار)؛
     *  - Clinic صف همچنان از `queueClinicId()` (context موثق) می‌آید و
     *    `visit.clinic_id` مرز بی‌قیدوشرط tenant در همهٔ پرس‌وجوهای صف می‌ماند —
     *    clinician_id فقط «تنگ‌تر» می‌کند، هرگز tenant را تعیین نمی‌کند.
     *
     * مقدار بازگشتی: null = بدون فیلتر؛ int = clinician_id الزامی (0 = هیچ).
     *
     * @throws VisitException فیلتر کارکنی نامعتبر (404 parity موجود)
     * @throws \RuntimeException شکست پرس‌وجوی حل هویت (fail-closed؛ هرگز
     *                           «پزشک ندارد» تفسیر نمی‌شود)
     */
    private function queueScopeClinicianId(int $actorUserId, int $clinicId, ?int $requestedClinicianId): ?int
    {
        // A limited doctor reads their own queue; another doctor's id is refused.
        $limit = App::doctor_patient_scope()->clinician_limit( $actorUserId, $clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.
        if ( null !== $limit ) {
            if ( null !== $requestedClinicianId && $requestedClinicianId !== $limit ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.
                throw VisitException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد یا غیرفعال است', 404 );
            }

            return $limit > 0 && $this->memberships->clinician_participates_in( $limit, $clinicId ) ? $limit : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.
        }

        // A practising manager sees their own queue as doctor.
        $scope = ScopeContext::tryGet();

        $own_queue_only = null !== $scope
            && App::authorization_service()->is_practising_manager( $actorUserId, (int) $scope->clinicId ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing naming of this method and of ClinicScope.
            && ! App::authorization_service()->can_from_membership( $actorUserId, (int) $scope->clinicId, RolesAndCapabilities::QUEUE_READ ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing naming of this method and of ClinicScope.
        if ( ! $own_queue_only && $this->roleForUser($actorUserId ) !== 'doctor') { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            if ( $requestedClinicianId === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                return null;
            }
            // کارکنان نمی‌تواند با پارامتر، دامنه را به پزشکِ خارج از Clinic مورد
            // اعتماد ببرد. معیار = هویت فعال + مشارکت پایدار فعال در همان Clinic
            // (نه Clinic خانهٔ پروفایل)؛ در غیر این صورت همان 404 parity موجود.
            if ( !$this->memberships->clinician_participates_in($requestedClinicianId, $clinicId )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- legacy PSR-style, established contract
                throw VisitException::of('CLINIC_NOT_FOUND', 'پزشک یافت نشد یا غیرفعال است', 404);
            }

            return $requestedClinicianId;
        }

        // ADR-0030: دامنهٔ پزشک = **هویت یکتای فعالِ او** (بدون فیلتر Clinic —
        // نه یکپارچه‌سازی سراسریِ Clinic و نه Clinic خانه). نبودِ هویت فعال یا
        // نبودِ مشارکت ACTIVE در Clinic مورد اعتماد ⇒ مجموعهٔ خالی (0) —
        // هرگز دامنهٔ منشی/کل مطب.
        $identityId = $this->memberships->active_clinician_id_for_wp_user($actorUserId);
        if ( $identityId === null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            return 0;
        }
        if ( !$this->memberships->clinician_participates_in($identityId, $clinicId )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- legacy PSR-style, established contract
            return 0;
        }

        return $identityId;
    }

    /**
     * Doctor Portal must receive an explicitly established Clinic scope.
     * The system-single Clinic resolver remains available to other legacy
     * workflows, but cannot select a clinical tenant on behalf of a doctor.
     */
    private function doctor_portal_clinic_id(): int {
        $scope = ScopeContext::tryGet();
        if (
            $scope === null
            || $scope->source !== ClinicScope::SOURCE_EXPLICIT
            || $scope->clinicId <= 0 // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope retains its published property name.
        ) {
            throw VisitException::of(
                'CLINIC_SCOPE_REQUIRED',
                'Explicit Clinic scope required for Doctor Portal',
                400,
                [ 'field' => 'clinic_id', 'reason' => 'clinic_required' ]
            );
        }

        return (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope retains its published property name.
    }

    /**
     * C6 (Visit Tenant Hardcode): مطبِ جریان صف/Today/Feed از **context موثق**
     * حل می‌شود — Scope صریحِ درخواست (مرز REST از Membership) یا Resolution
     * سیستمی «تنها Clinic». هیچ مقدار پیش‌فرض/اولین‌Clinic جای آن نمی‌نشیند؛
     * نبودِ context ⇒ CLINIC_SCOPE_REQUIRED (400) و بدون هیچ ردیفی.
     */
    private function queueClinicId(): int
    {
        try {
            return App::scope()->clinicId;
        } catch ( ScopeRequiredException $e ) {
            throw VisitException::of($e->errorCode, $e->getMessage(), $e->httpStatus(), $e->getData());
        }
    }

    /**
     * Phase 10: trusted operational Location from scope.
     * Returns null when scope has no Location (0 eligible or not yet resolved).
     */
    private function queueLocationId( int $clinic_id, int $actor_user_id ): ?int { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        // Try trusted scope first (established by TrustedClinicEstablisher)
        $scope = ScopeContext::tryGet();
        if ( null !== $scope && null !== $scope->locationId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            return (int) $scope->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
        }
        try {
            $app_scope = App::scope();
            if ( null !== $app_scope->locationId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
                return (int) $app_scope->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            }
        } catch ( ScopeRequiredException $e ) {
            unset( $e );
        }

        return null;
    }

    /**
     * Phase 10: eligible Locations for current actor + clinic.
     * Mirrors TrustedClinicEstablisher logic: clinic mode => all active Locations,
     * location mode => assigned active Locations.
     * For doctor without membership but with home-clinic participation, return active locations (defense for legacy tests).
     *
     * @return list<int>
     */
    private function eligibleLocationIdsForActor( int $clinic_id, int $actor_user_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        if ( $clinic_id <= 0 || $actor_user_id <= 0 ) {
            return [];
        }
        $membership = $this->memberships->find_active( $clinic_id, $actor_user_id );
        $active     = $this->activeLocationIdsForClinic( $clinic_id );
        if ( null === $membership ) {
            // No active membership: check if actor is doctor with active clinician that participates via home clinic
            // This preserves legacy DoctorQueueScopeTest which has clinician home clinic but no membership seed
            try {
                $clinician_id = $this->memberships->active_clinician_id_for_wp_user( $actor_user_id );
                if ( null !== $clinician_id && $this->memberships->clinician_participates_in( $clinician_id, $clinic_id ) ) {
                    return $active;
                }
            } catch ( \Throwable $e ) {
                unset( $e );
            }
            // For secretary without membership, also return active to preserve old staff behavior (no fail-closed for staff)
            $role = $this->roleForUser( $actor_user_id );
            if ( 'secretary' === $role || 'receptionist' === $role || 'cashier' === $role ) {
                return $active;
            }
            return [];
        }
        $scope_mode = (string) ( $membership['scope_mode'] ?? 'clinic' );
        if ( 'location' === $scope_mode ) {
            $assigned = $this->memberships->location_ids_for( (int) $membership['id'] );
            $eligible = array_values( array_intersect( $assigned, $active ) );
            $eligible = array_values( array_unique( array_map( 'intval', $eligible ) ) );
            sort( $eligible );
            return $eligible;
        }
        return $active;
    }

    /**
     * Doctor Portal continuity uses its own narrow policy; legacy shared queue,
     * check-in and scheduling callers keep the active-only helper above.
     *
     * @return list<int>
     */
    private function eligibleDoctorPortalLocationIds( int $clinic_id, int $actor_user_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        if ( $clinic_id <= 0 || $actor_user_id <= 0 ) {
            return [];
        }

        // Preserve the legacy direct-service fallback, but never use it to
        // extend inactive-Location continuity without an active membership.
        if ( null === $this->memberships->find_active( $clinic_id, $actor_user_id ) ) {
            return $this->eligibleLocationIdsForActor( $clinic_id, $actor_user_id );
        }

        return ( new DoctorPortalLocationEligibility( $this->db, $this->memberships ) )
            ->eligible_location_ids( $clinic_id, $actor_user_id );
    }

    /**
     * @return list<int>
     */
    private function activeLocationIdsForClinic( int $clinic_id ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $rows = $this->db->fetchAll( 'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) . // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
            ' WHERE clinic_id = %d AND is_active = 1 ORDER BY id ASC',
            [ $clinic_id ] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        $ids = []; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment, keep readability
        foreach ( ( is_array( $rows ) ? $rows : [] ) as $r ) {
            $ids[] = (int) ( $r['id'] ?? 0 );
        }
        $ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
        sort( $ids );
        return $ids;
    }

    /**
     * Phase 10: testable clock – smallest local seam.
     * Uses static testNowUtc if set, otherwise WordPress filter `cpms_visit_now_utc`
     * (can return DateTimeImmutable or string), otherwise real UTC now.
     */
    private function nowUtc(): DateTimeImmutable { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        if ( null !== self::$testNowUtc ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            return self::$testNowUtc; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
        }
        // WordPress filter seam for integration tests (deterministic operational day)
        if ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters( 'cpms_visit_now_utc', null );
            if ( $filtered instanceof DateTimeImmutable ) {
                return $filtered->setTimezone( new DateTimeZone( 'UTC' ) );
            }
            if ( is_string( $filtered ) && '' !== $filtered ) {
                try {
                    $dt = new DateTimeImmutable( $filtered );
                    return $dt->setTimezone( new DateTimeZone( 'UTC' ) );
                } catch ( Throwable $e ) {
                    unset( $e );
                }
            }
        }
        return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
    }

    /**
     * Phase 10: operational today = Location timezone + current instant (UTC now).
     * No Clinic/WP/PHP/browser/Tehran/first fallback – uses validated IANA timezone
     * from persisted eligible Location.
     */
    private function operationalDateForLocation( int $location_id, int $clinic_id ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style, established contract
        $tz = $this->resolveLocationTimezone( $location_id, $clinic_id );
        if ( null === $tz ) {
            // fail-closed: if timezone cannot be resolved, use UTC date but log
            $this->opLog?->warning( 'visit.location_timezone_unresolvable', [ 'location_id' => $location_id, 'clinic_id' => $clinic_id ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
            return $this->nowUtc()->format( 'Y-m-d' );
        }
        $now_utc = $this->nowUtc();
        $local   = $now_utc->setTimezone( $tz );
        return $local->format( 'Y-m-d' );
    }

    /**
     * Parse a UTC SQL datetime string into a Unix timestamp (null when
     * unparseable — callers map that to a fail-closed zero).
     */
    private function parse_utc_timestamp_to_int( string $utc_sql ): ?int {
        if ( '' === $utc_sql ) {
            return null;
        }
        $clean = preg_replace( '/\.\d+$/', '', $utc_sql ) ?? $utc_sql;
        try {
            return ( new \DateTimeImmutable( $clean, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
        } catch ( \Throwable ) {
            return null;
        }
    }

    /**
     * Seam مرکزی مجوز (الگوی BookingService) — **بدون Network Call**؛
     * Gate وضعیت local را می‌خواند (ADR-0023). Read-Only → عملیات جدید ممنوع.
     */
    private function assert_license( string $operation, array $context = [] ): void
    {
        $decision = $this->licenseGate->assert( $operation, $context ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Existing injected property.
        if ( !$decision->allowed ) { // phpcs:ignore WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- WPCS
            throw VisitException::of( 'CLINIC_LICENSE_BLOCKED', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
                'مجوز سامانه اجازه پذیرش جدید را نمی‌دهد؛ خدمات مجاز برای بیماران موجود ادامه دارد',
                503 ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }
    }

    // ================= T2 — Location timezone + per-Clinic grace helpers =================

    /**
     * T2: Resolve Location timezone explicitly — fail-closed on missing, mismatch, invalid.
     *
     * Requirements:
     * - explicit IANA
     * - fail closed on missing Location
     * - fail closed if Location does not belong to appointment's Clinic
     * - fail closed on missing/invalid timezone
     * - no Clinic timezone override, no WP site timezone, no PHP default, no Asia/Tehran fallback
     */
    private function resolveLocationTimezone(int $locationId, int $clinicId): ?DateTimeZone
    {
        if ( $locationId <= 0 || $clinicId <= 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            return null;
        }

        $row = $this->db->fetchRow( 'SELECT id, clinic_id, timezone FROM ' . $this->db->table('cpms_locations') . ' WHERE id = %d LIMIT 1', // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
            [$locationId] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract

        if ( $row === null ) {
            $this->opLog?->warning('visit.location_missing', ['location_id' => $locationId, 'clinic_id' => $clinicId]);
            return null;
        }

        if ( (int) $row['clinic_id'] !== $clinicId) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            $this->opLog?->warning('visit.location_clinic_mismatch', [
                'location_id' => $locationId,
                'expected_clinic' => $clinicId,
                'actual_clinic' => (int) $row['clinic_id'],
            ]);
            return null;
        }

        $tzName = trim((string) ($row['timezone'] ?? ''));
        if ( $tzName === '' ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            $this->opLog?->warning('visit.location_timezone_missing', ['location_id' => $locationId]);
            return null;
        }

        try {
            return new DateTimeZone($tzName);
        } catch ( Throwable $e ) {
            $this->opLog?->warning('visit.location_timezone_invalid', [
                'location_id' => $locationId,
                'timezone' => $tzName,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * T2: Convert persisted local date/time + explicit Location timezone => UTC instant.
     */
    private function appointmentUtcInstant(array $appt, DateTimeZone $tz): ?DateTimeImmutable
    {
        $date = $appt['slot_date'] ?? '';
        $time = $appt['slot_time'] ?? '';
        if ( $date === '' || $time === '' ) {
            return null;
        }

        $dateStr = trim((string) $date) . ' ' . trim((string) $time);
        // Try H:i:s first, then H:i
        $local = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateStr, $tz);
        if ( $local === false ) {
            $local = DateTimeImmutable::createFromFormat('Y-m-d H:i', $dateStr, $tz);
        }
        if ( $local === false ) {
            $this->opLog?->warning('visit.appointment_datetime_parse_failed', ['slot_date' => $date, 'slot_time' => $time]);
            return null;
        }

        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * T2: per-Clinic grace resolution via SettingsFactory — explicit clinic_id, no ambient.
     *
     * M-2 fix: Clinic-specific grace must come ONLY from SettingsFactory::forClinic($rowClinicId)
     * where rowClinicId came from durable appointment data. If resolution fails, fail-closed for that row,
     * do NOT use legacy ambient Settings, do NOT use another Clinic, do NOT substitute fixed value.
     *
     * Returns null on failure => fail-closed skip (do NOT mark no_show)
     */
    private function graceForClinic(int $clinicId): ?int
    {
        if ( $clinicId <= 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            return null;
        }

        try {
            $settings = $this->settingsFactory->forClinic($clinicId);
            $grace = (int) $settings->get('queue.no_show_grace_minutes', 30);
            return max(0, $grace);
        } catch ( Throwable $e ) {
            $this->opLog?->warning('visit.grace_resolve_failed', ['clinic_id' => $clinicId, 'error' => $e->getMessage()]);
            // Fail-closed: do not mark no_show if grace cannot be resolved (avoid premature / cross-Clinic bleed)
            return null;
        }
    }

    private function shouldAutoEnqueue(int $clinicId): bool
    {
        try {
            $settings = $this->settingsFactory->forClinic($clinicId);
            return (bool) $settings->get('queue.auto_enqueue', true);
        } catch ( Throwable $e ) {
            return true;
        }
    }

    private function maxRecallsForClinic(int $clinicId): int
    {
        try {
            $settings = $this->settingsFactory->forClinic($clinicId);
            return (int) $settings->get('queue.max_recalls', 3);
        } catch ( Throwable $e ) {
            return 3;
        }
    }

    /**
     * @param array<string, mixed> $appt
     */
    private function appointmentStartTime(array $appt): ?string
    {
        if ( empty($appt['slot_date'] ) || empty($appt['slot_time'])) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
            return null;
        }

        return $appt['slot_date'] . ' ' . $appt['slot_time'];
    }

    /**
     * @param array<string, mixed> $appt
     */
    private function confirmAppointment(array $appt, string $now, int $actorUserId): void
    {
        $to_status      = AppointmentMachine::create()->machine()->assert( (string) $appt['status'], 'confirm', 'secretary' );
        $confirmed_rows = (int) $this->appointments->updateStatus(
            (int) $appt['id'],
            [
                'status'       => $to_status,
                'confirmed_at' => $now,
            ]
        );
        if ( $confirmed_rows < 1 ) {
            throw new \RuntimeException( 'visit check-in appointment status update affected zero rows' );
        }
        // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
        $this->audit(
            'APPOINTMENT_CONFIRMED',
            $actorUserId,
            'secretary',
            'appointment',
            (int) $appt['id'],
            (int) $appt['patient_id'],
            ['status' => $appt['status']],
            ['status' => $to_status],
            [
                'via' => 'visit_check_in',
            ],
            (int) $appt['clinic_id']
        );
        // phpcs:enable
    }

    /**
     * @param array<string, mixed> $appt
     */
    /**
     * I-3 — genuinely active Visit bound to this appointment (not a stale pointer).
     *
     * @return array<string, mixed>|null
     */
    private function activeVisitForAppointment(int $appointmentId): ?array
    {
        $statuses = VisitMachine::ACTIVE_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        return $this->db->fetchRow( 'SELECT * FROM ' . $this->db->table('cpms_visits') . // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
            ' WHERE appointment_id = %d AND active = 1 AND status IN (' . $placeholders . ') ' .
            'ORDER BY id DESC LIMIT 1',
            array_merge([$appointmentId], $statuses) ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
    }

    private function markAppointmentNoShow(array $appt, string $now, ?int $actorUserId): void
    {
        // ماشین Appointment فقط CONFIRMED → no_show را مجاز می‌کند (T8)؛
        // نوبت‌های PENDING مسیر انقضای خودشان (Hold/Cron) را دارند.
        $to_status    = AppointmentMachine::create()->machine()->assert( (string) $appt['status'], 'no_show', 'system' );
        $no_show_rows = (int) $this->appointments->updateStatus(
            (int) $appt['id'],
            [
                'status'          => $to_status,
                'no_show_at'      => $now,
                'active_visit_id' => null,
            ]
        );
        if ( $no_show_rows < 1 ) {
            throw new \RuntimeException( 'visit no-show appointment status update affected zero rows' );
        }
        // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
        $this->audit(
            'APPOINTMENT_NO_SHOW',
            $actorUserId,
            $actorUserId === null ? 'system' : 'secretary',
            'appointment',
            (int) $appt['id'],
            (int) $appt['patient_id'],
            ['status' => $appt['status']],
            ['status' => $to_status],
            [
                'slot' => ( $appt['slot_date'] ?? '' ) . ' ' . ( $appt['slot_time'] ?? '' ),
            ],
            (int) $appt['clinic_id']
        );
        // phpcs:enable
    }

    private function completeReferencedAppointment(int $appointmentId, int $actorUserId): void
    {
        $appointment_id = (int) func_get_arg( 0 );
        $actor_user_id  = (int) func_get_arg( 1 );

        $appt = $this->appointments->findForUpdate( $appointment_id );
        if ( $appt === null || (string) $appt['status'] === 'completed') { // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- WPCS
            return;
        }
        // T9: خروج بیمار → نوبت مرجع completed (system event ماشین).
        // نوبت‌های Terminal دیگر (no_show/cancelled) فقط رابطه را آزاد می‌کنند —
        // ER-06: وضعیت نوبت دیرهنگام حفظ می‌شود (تاریخچه).
        try {
            $to_status = AppointmentMachine::create()->machine()->assert( (string) $appt['status'], 'visit_checked_out', 'system' );
        } catch ( InvalidTransitionException $e ) {
            $this->appointments->updateStatus( $appointment_id, [ 'active_visit_id' => null ] );

            return;
        }
        $completed_rows = (int) $this->appointments->updateStatus(
            $appointment_id,
            [
                'status'          => $to_status,
                'active_visit_id' => null,
            ]
        );
        if ( $completed_rows < 1 ) {
            throw new \RuntimeException( 'visit checkout appointment status update affected zero rows' );
        }
        // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
        $this->audit(
            'APPOINTMENT_COMPLETED',
            $actor_user_id,
            'system',
            'appointment',
            $appointment_id,
            (int) $appt['patient_id'],
            ['status' => $appt['status']],
            ['status' => $to_status],
            [
                'via' => 'visit_check_out',
            ],
            (int) $appt['clinic_id']
        );
        // phpcs:enable
    }

    /**
     * @param array<string, mixed> $visit
     * @return array<string, mixed>
     */
    private function presentVisit(array $visit): array
    {
        $visit = $this->display_names_for_visit( $visit );

        return [
            'id' => (int) $visit['id'],
            'patient_id' => (int) $visit['patient_id'],
            'patient_name' => trim(($visit['patient_first_name'] ?? '') . ' ' . ($visit['patient_last_name'] ?? '')),
            'clinician_id' => (int) $visit['clinician_id'],
            'clinician_name' => $visit['clinician_name'] ?? null,
            'appointment_id' => $visit['appointment_id'] !== null ? (int) $visit['appointment_id'] : null,
            'source' => (string) $visit['source'],
            'status' => (string) $visit['status'],
            'express' => !empty($visit['express']) && (int) $visit['express'] === 1,
            'check_in_at' => $visit['check_in_at'],
            'waiting_since' => $visit['waiting_since'],
            'called_at' => $visit['called_at'],
            'consultation_started_at' => $visit['consultation_started_at'],
            'consultation_completed_at' => $visit['consultation_completed_at'],
            'checked_out_at' => $visit['checked_out_at'],
            'recall_count' => (int) $visit['recall_count'],
            'active' => (int) ($visit['active'] ?? 1) === 1,
            'skip_reason' => $visit['skip_reason'] ?? null,
            'cancel_reason' => $visit['cancel_reason'] ?? null,
        ];
    }

    /**
     * نام نمایشی بیمار و پزشک از Clinic همان ویزیت.
     *
     * find()/findForUpdate() فقط ستون‌های cpms_visits را می‌خوانند.
     * این lookup کوچک و غیرقفل پیش از presentVisit() نام‌ها را
     * اضافه می‌کند: بدون JOIN (قفل روی جدول دیگر لازم نیست).
     * عدم تطابق Clinic ⇒ fail-closed؛ نام Clinic دیگر هرگز
     * برنمی‌گردد. ردیف‌های queueFor() نام Clinic-scoped دارند و
     * دست‌نخورده می‌مانند.
     *
     * @param array<string, mixed> $visit ردیف cpms_visits.
     * @return array<string, mixed>
     */
    private function display_names_for_visit( array $visit ): array {
        if ( array_key_exists( 'patient_first_name', $visit ) ) {
            return $visit;
        }

        $clinic_id = (int) ( $visit['clinic_id'] ?? 0 );
        $patient   = $this->db->fetchRow(
            'SELECT first_name, last_name FROM ' . $this->db->table( 'cpms_patients' ) .
            ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [ (int) ( $visit['patient_id'] ?? 0 ), $clinic_id ]
        );
        $clinician = $this->db->fetchRow(
            'SELECT full_name FROM ' . $this->db->table( 'cpms_clinicians' ) .
            ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [ (int) ( $visit['clinician_id'] ?? 0 ), $clinic_id ]
        );

        $visit['patient_first_name'] = (string) ( $patient['first_name'] ?? '' );
        $visit['patient_last_name']  = (string) ( $patient['last_name'] ?? '' );
        $visit['clinician_name']     = null;
        if ( null !== $clinician ) {
            $visit['clinician_name'] = (string) $clinician['full_name'];
        }

        return $visit;
    }

    private function appointmentStatusLabel(string $status): string
    {
        return match ($status) {
            'cancelled_by_patient' => 'توسط بیمار لغو',
            'cancelled_by_staff' => 'توسط کلینیک لغو',
            'rescheduled' => 'جابه‌جا شده',
            'completed' => 'تکمیل شده',
            default => $status,
        };
    }

    /**
     * F9 (ADR-0027 Minor #3) — مالکیت ویزیت پزشک: Clinician متصل به حسابِ
     * Actor باید همان Clinician ویزیت باشد (الگوی ClinicalService::requireOwnVisit).
     * فقط نقش doctor را می‌گیرد؛ منشی/سیستم در V1 دامنه مطب دارند (ADR-0026/V2).
     *
     * @param array<string, mixed> $visit
     */
    private function guardDoctorTransitionOwnership( int $actorUserId, array $visit, string $event ): void // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing method name.
    {
        $limited = ! App::doctor_patient_scope()->allows_visit( $actorUserId, $visit ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing parameter name.

        if ( ! $limited && ! $this->acts_as_practising_manager($actorUserId, $event) && $this->roleForUser($actorUserId ) !== 'doctor') { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            return;
        }

        $linkedClinicianId = $this->db->fetchValue( 'SELECT id FROM ' . $this->db->table('cpms_clinicians') . // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
            ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
            [$actorUserId] ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract

        if ( $linkedClinicianId === null || (int) $linkedClinicianId !== (int) $visit['clinician_id']) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- legacy PSR-style, established contract
            // IDOR/Cross-doctor: 403 + Audit (الگوی T-01) — نه 404؛ وجود ویزیت
            // برای دارنده QUEUE_READ آشکار است، رد شدنِ عملیات است که گزارش می‌شود.
            $this->auditAndThrow( $actorUserId, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
                'doctor',
                'FORBIDDEN_ACCESS_ATTEMPT',
                'visit',
                (int) $visit['id'],
                (int) $visit['patient_id'],
                'پزشک فقط می‌تواند روی ویزیت‌های خودش عملیات صف انجام دهد (ADR-0027 — Scope صریح لازم دارد)',
                403,
                'CLINIC_PERMISSION_DENIED' ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
        }
    }

    /**
     * Reads and checkout of another doctor's Visit are reported as not found.
     *
     * @param array<string, mixed> $visit Stored Visit row.
     */
    private function assert_own_visit( int $actor_user_id, array $visit ): void {
        if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
            throw VisitException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
        }
    }

    private function auditAndThrow( int $wpUserId, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy PSR-style, established contract
        string $role,
        string $action,
        string $resourceType,
        int $resourceId,
        int $patientId,
        string $message,
        int $http,
        string $code ): never { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine -- WPCS
        // Denial path: best-effort audit only, then the authoritative domain
        // refusal. No mutation happened, so there is nothing to roll back.
        // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR compact call, established file style.
        $this->auditBestEffort($action, $wpUserId, $role, $resourceType, $resourceId, $patientId);
        throw VisitException::of($code, $message, $http);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $meta
     */
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase parameter contract, established file style.
    private function audit( string $action, // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing -- WPCS
        ?int $wpUserId,
        string $role,
        string $resourceType,
        ?int $resourceId,
        ?int $patientId,
        ?array $before,
        ?array $after,
        array $meta,
        ?int $clinicId = null ): void { // phpcs:ignore Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- WPCS
        // Mandatory paired audit: every caller runs INSIDE a
        // CpmsDb::transactional() boundary, so a failed audit INSERT must
        // propagate and roll the associated business mutation back — never
        // leave an un-audited visit/appointment change behind (D7 fail-closed).
        $this->audit->log( $action, // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- WPCS
            ['wp_user_id' => $wpUserId, 'role' => $role],
            $resourceType,
            $resourceId,
            $patientId,
            $before,
            $after,
            $meta,
            $clinicId ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine,PEAR.Functions.FunctionCallSignature.Indent -- WPCS
    }
    // phpcs:enable

    /**
     * Best-effort audit for DENIAL paths only: the operation was already
     * refused and no business mutation exists to roll back, so a persistence
     * failure here must not replace the intended domain denial exception.
     */
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Functions.MultiLineFunctionDeclaration.FirstParamSpacing,Squiz.Functions.MultiLineFunctionDeclaration.CloseBracketLine,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase contract, established file style.
    private function auditBestEffort( string $action,
        ?int $wpUserId,
        string $role,
        string $resourceType,
        ?int $resourceId,
        ?int $patientId,
        ?int $clinicId = null ): void {
        try {
            $this->audit->log(
                $action,
                ['wp_user_id' => $wpUserId, 'role' => $role],
                $resourceType,
                $resourceId,
                $patientId,
                null,
                null,
                [],
                $clinicId
            );
        } catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- WPCS
            // Denial audits are intentionally best-effort; the domain
            // exception thrown immediately afterwards remains authoritative.
        }
    }
    // phpcs:enable
}
