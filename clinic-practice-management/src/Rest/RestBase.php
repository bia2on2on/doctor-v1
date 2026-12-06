<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Security\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Base کل REST Endpoints — کنواسیون‌های docs/api/api-contract.md §0.
 *
 * 5 لایه مجوز (docs/security/auth-authorization.md §2.1):
 *  1) Authentication (nonce)  2) Capability  3) Data-Access (در Service/Repository)
 *  4) Field-Access  5) Action Rules
 *
 * هر Endpoint جدید بدون API Contract ممنوع است (Section 56).
 */
abstract class RestBase
{
    protected const NS = 'clinic/v1';

    /**
     * Nonce check برای Requestهای Authenticated (CSRF).
     */
    protected function requireNonce(WP_REST_Request $request): bool|WP_Error
    {
        $nonce = $request->get_header('X-WP-Nonce');
        if (!is_string($nonce) || !wp_verify_nonce($nonce, 'wp_rest')) {
            return $this->error('CLINIC_INVALID_NONCE', 403, 'Nonce نامعتبر است (CSRF)');
        }

        return true;
    }

    /**
     * Capability check (لایه 2).
     *
     * @param string|string[] $caps
     */
    protected function requireCap(string|array $caps): bool|WP_Error
    {
        // Phase 1A — رگرسیون CI: منبع خواندن Capability باید همانی باشد که
        // لایهٔ Service استفاده می‌کند.
        //
        // `wp_get_current_user()` شیء سراسری `$GLOBALS['current_user']` را
        // برمی‌گرداند که `allcaps` آن در لحظهٔ `wp_set_current_user()` ساخته
        // شده و **در همان درخواست کهنه می‌شود**؛ مثلاً پس از
        // `add_cap()`/`remove_cap()`/تغییر نقش روی یک نمونهٔ دیگرِ `WP_User`.
        // در مقابل، همهٔ سرویس‌ها (`ExportService`، `ReportService`،
        // `ClinicalService`، `FinanceService`، `MedicalFileService`،
        // `HandwritingService`) از `get_userdata($actorUserId)->has_cap()`
        // استفاده می‌کنند که هر بار تازه از متادیتای کاربر ساخته می‌شود.
        //
        // تا وقتی این بررسی فقط یک لایهٔ اضافیِ داخل Handler بود، اختلاف
        // بی‌اثر می‌ماند چون Service حرف آخر را می‌زد. با انتقال آن به
        // `permission_callback`، منبع کهنه حاکم بر کل درخواست شد و می‌توانست
        // درخواست مجاز را رد کند. یکسان‌سازی منبع، این واگرایی را می‌بندد.
        $userId = get_current_user_id();
        $user = $userId > 0 ? get_userdata($userId) : false;
        if ($user === false || !$user->exists()) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        $caps = (array) $caps;
        // WordPress-independent business access: when the request carries a
        // trusted Clinic, the scoped engine is FINAL for that capability — an
        // ACTIVE membership grant allows a Subscriber exactly like the equivalent
        // staff member, and an explicit membership DENY refuses even a
        // WordPress-global grant. Without a trusted scope (or without a
        // membership) the legacy global check is unchanged.
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- established camelCase host variables; security, SQL, i18n and escaping sniffs stay active
        $scope = \ClinicCore\Application\Scope\ScopeContext::tryGet();
        $scope_clinic = ( $scope !== null && (int) $scope->clinicId > 0 ) ? (int) $scope->clinicId : 0;
        foreach ($caps as $cap) {
            if ( $scope_clinic > 0 ) {
                $decision = App::authorization_service()->scoped_decision( (int) $user->ID, $scope_clinic, $cap );
                if ( true === $decision ) {
                    continue;
                }
                if ( false === $decision ) {
                    App::audit()->log(
                        'FORBIDDEN_ACCESS_ATTEMPT',
                        ['wp_user_id' => (int) $user->ID, 'role' => $user->roles[0] ?? 'unknown'],
                        'capability',
                        null,
                        null,
                        null,
                        ['cap' => $cap, 'reason' => 'scoped']
                    );

                    return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
                }
            }
    // phpcs:enable
            if (!$user->has_cap($cap)) {
                App::audit()->log(
                    'FORBIDDEN_ACCESS_ATTEMPT',
                    ['wp_user_id' => (int) $user->ID, 'role' => $user->roles[0] ?? 'unknown'],
                    'capability',
                    null,
                    null,
                    null,
                    ['cap' => $cap]
                );

                return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
            }
        }

        return true;
    }

    // ==================================================================
    // لایه Authorization در «permission_callback» — Phase 1 Security
    //
    // WordPress پیش از اجرای callback، permission_callback را صدا می‌زند.
    // تا پیش از Phase 1 اکثر Routeها `__return_true` بودند و مجوز فقط
    // داخل Handler بررسی می‌شد (Late Authorization). Helperهای زیر همان
    // بررسی‌های requireNonce()/requireCap() را جلو می‌اندازند تا:
    //   1) وضعیت امنیتی هر Route از روی خودِ ثبت Route قابل خواندن باشد،
    //   2) Public بودن یک Route «صریح» و قابل تست باشد (permPublic)،
    //   3) هیچ کد Handler ای برای کاربر بدون مجوز اجرا نشود.
    //
    // گاردهای داخل Handler عمداً حذف نشده‌اند (Defence in Depth) — کد خطا و
    // پیام‌ها دقیقاً یکسان است، چون همان متدهای پایه استفاده می‌شوند.
    //
    // ⚠️ محدوده: این لایه Scope-Independent است. مجوز مبتنی بر مالکیت رکورد
    // و Scope (Organization/Clinic/Location) در Phase 1B/3 اضافه می‌شود و
    // اینجا عمداً پیاده‌سازی نشده است (ADR-0031 / AD-06).
    // ==================================================================

    /**
     * Route عمداً Public است (بدون Authentication).
     *
     * به‌جای `'__return_true'` استفاده می‌شود تا «عمومی بودن» یک تصمیم
     * صریحِ قابل grep/تست باشد، نه پیش‌فرضِ ناخواسته.
     */
    protected function permPublic(): bool
    {
        return true;
    }

    /**
     * فقط کاربر واردشده (بدون Capability مشخص) + Nonce.
     *
     * برای Routeهایی که Capability واحدی ندارند و مجوز نهایی در Service
     * سطح Resource بررسی می‌شود (مثل Stream فایل).
     */
    protected function permAuthenticated(WP_REST_Request $request): bool|WP_Error
    {
        $nonce = $this->requireNonce($request);
        if ($nonce instanceof WP_Error) {
            return $nonce;
        }
        if (!wp_get_current_user()->exists()) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        return true;
    }

    /**
     * Nonce + Capability — رایج‌ترین حالت.
     *
     * @param string|string[] $caps
     */
    protected function permCap(WP_REST_Request $request, string|array $caps): bool|WP_Error
    {
        $nonce = $this->requireNonce($request);
        if ($nonce instanceof WP_Error) {
            return $nonce;
        }

        $perm = $this->requireCap($caps);

        return $perm instanceof WP_Error ? $perm : true;
    }

    /**
     * Nonce + عضویت در حداقل یکی از نقش‌های مجاز.
     *
     * @param string[] $roles
     */
    protected function permAnyRole(WP_REST_Request $request, array $roles, string $denyMessage = 'دسترسی ندارید'): bool|WP_Error
    {
        $nonce = $this->requireNonce($request);
        if ($nonce instanceof WP_Error) {
            return $nonce;
        }
        $user = wp_get_current_user();
        if (!$user->exists()) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        if (array_intersect($roles, (array) $user->roles) === []) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, $denyMessage, [ RestClinicContext::UNIFORM_403_MARKER => true ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established method parameter
        }

        return true;
    }

    // ==================================================================
    // لایه Authorization Clinic-scoped کارکنان — Phase 3 Slice 6B
    //
    // برای «عملیات STAFF Clinic» جاری (صف، برنامه، نوبت‌دهیِ کارکنی، بیمارِ
    // کارکنی). الگوی واحدی که Slice 3 (SmsController) جا انداخت، اینجا به
    // مرز مشترک REST منتقل شده است؛ Controllerهای patient-self/public هرگز
    // از این helper عبور نمی‌کنند.
    // ==================================================================

    /**
     * مجوز Clinic-scoped کارکنان — fail closed.
     *
     * قرارداد (Phase 3 Slice 6B):
     *  - Clinic معتبر فقط از App::scope() می‌آید (استقرار RestClinicContext
     *    از عضویت فعال پایدار) — هرگز از payload/param؛ نبودِ Scope ⇒ انکار؛
     *  - تصمیمِ مجوز با AuthorizationService: عضویت فعال پایدار + دقیقاً همان
     *    مجوزِ scoped درخواستی (deny صریح > grant صریح > preset نقش عضویت > deny)؛
     *  - Capability سراسریِ وردپرس به‌تنهایی هرگز مجوز عملیات Clinic نیست —
     *    گاردهای nonce/cap موجود به‌عنوان defense-in-depth سر جای خود می‌مانند؛
     *  - نگاشت خطای عمومی CLINIC_PERMISSION_DENIED (403) — بدون افشای وجود/
     *    عدمِ Clinic یا عضویت (همان کلاس افشای requireCap)؛
     *  - هیچ منطقِ مالکیتِ شیء در این helper نیست — سیاست مالکیت پایدارِ
     *    شیء در Service مربوطه می‌ماند (canForObject/authorizeForObject)؛
     *  - برای مسیر patient-self/public صدا زده نمی‌شود.
     *
     * @param string $permission مجوز Scoped درخواستی (مثلاً cpms_queue_read)
     */
    protected function requireClinicPermission(string $permission): bool|WP_Error
    {
        $userId = (int) get_current_user_id();
        if ($userId <= 0) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        try {
            $clinicId = App::scope()->clinicId;
        } catch (\Throwable $e) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        if ($clinicId <= 0) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        try {
            App::authorization_service()->authorize($userId, $clinicId, $permission);
        } catch (\ClinicCore\Application\Authorization\AuthorizationException $e) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        return true;
    }

    /**
     * Resolves the central fail-closed patient access gate.
     */
    protected function patient_access(): PatientAccess {
        return App::patient_access();
    }

    /**
     * Enforces central fail-closed patient authorization for patient-facing REST
     * routes, checking nonce, authentication, patient role, Clinic binding,
     * and optional patient/link selectors.
     *
     * @param WP_REST_Request                                                          $request Incoming REST request.
     * @param array{mode?: string, clinic_id?: ?int, patient_id?: ?int, link_id?: ?int, uniform_role_denial?: bool} $options Gate options.
     */
    protected function require_patient_access( WP_REST_Request $request, array $options = [] ): bool|WP_Error {
        $nonce_error = $this->requireNonce( $request );
        if ( $nonce_error instanceof WP_Error ) {
            return $nonce_error;
        }

        $selector_invalid = false;
        if ( array_key_exists( 'clinic_id', $options ) ) {
            $clinic_id = $options['clinic_id'];
        } else {
            $clinic_selector = $this->extract_patient_clinic_selector( $request );
            $clinic_id       = $clinic_selector['clinic_id'];
            if ( $clinic_selector['invalid'] ) {
                $selector_invalid = true;
            }
        }

        if ( array_key_exists( 'link_id', $options ) ) {
            $link_id = $options['link_id'];
        } else {
            $parsed_link = $this->parse_optional_positive_selector( $request->get_param( 'link_id' ) );
            $link_id     = $parsed_link['value'];
            if ( $parsed_link['invalid'] ) {
                $selector_invalid = true;
            }
        }

        $patient_id = array_key_exists( 'patient_id', $options ) ? $options['patient_id'] : null;
        $mode       = is_string( $options['mode'] ?? null ) ? (string) $options['mode'] : PatientAccess::MODE_CLINICAL;
        $user_id    = (int) get_current_user_id();
        $decision   = $this->patient_access()->authorize_request(
            $user_id,
            $clinic_id,
            $patient_id,
            $link_id,
            $mode,
            $selector_invalid
        );

        self::ensure_patient_access_rest_hooks();

        if ( $decision['allowed'] ) {
            PatientAccess::mark_rest_request_verified( $user_id );
            return true;
        }

        if ( 403 === $decision['http_status'] ) {
            App::audit()->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                [ 'wp_user_id' => $user_id, 'role' => $decision['role'] ],
                'patient',
                null,
                null,
                null,
                null,
                [ 'reason' => $decision['reason'] ]
            );
        }

        // Opt-in uniform 403 for a disallowed actor CLASS: a caller whose only
        // obstacle is the patient-role gate answers the same envelope as other
        // Clinic-scoped permission denials. The default stays the
        // patient-specific proof-failure envelope, and the remaining denial
        // reasons (invalid selector, failed proof, unauthenticated) keep their
        // own code and message.
        if ( ! empty( $options['uniform_role_denial'] ) && 'patient_role_required' === $decision['reason'] ) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        return $this->error( $decision['code'], $decision['http_status'], $decision['message'] );
    }

    /**
     * Enforces CSRF nonce, pure-patient separation, and valid target Clinic
     * selector for `POST /clinic/v1/patient/link-record` (§6.2, §6.10).
     */
    protected function require_patient_link_record_access( WP_REST_Request $request ): bool|WP_Error {
        $nonce_error = $this->requireNonce( $request );
        if ( $nonce_error instanceof WP_Error ) {
            return $nonce_error;
        }

        $clinic_selector = $this->extract_patient_clinic_selector( $request );
        $user_id         = (int) get_current_user_id();
        $decision        = $this->patient_access()->authorize_link_record_request(
            $user_id,
            $clinic_selector['clinic_id'],
            $clinic_selector['invalid']
        );

        if ( $decision['allowed'] ) {
            return true;
        }

        if ( 403 === $decision['http_status'] ) {
            App::audit()->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                [ 'wp_user_id' => $user_id, 'role' => $decision['role'] ],
                'patient',
                null,
                null,
                null,
                null,
                [ 'reason' => $decision['reason'] ]
            );
        }

        return $this->error( $decision['code'], $decision['http_status'], $decision['message'] );
    }

    /**
     * Enforces nonce + Step-1 pending pure-patient + clinic-bound registration
     * mobile proof gate for Step 2 `POST /clinic/v1/patient/register`.
     */
    protected function require_patient_register_access( WP_REST_Request $request ): bool|WP_Error {
        $nonce_error = $this->requireNonce( $request );
        if ( $nonce_error instanceof WP_Error ) {
            return $nonce_error;
        }

        $clinic_selector = $this->extract_patient_clinic_selector( $request );
        $user_id         = (int) get_current_user_id();
        $decision        = $this->patient_access()->authorize_register_request(
            $user_id,
            $clinic_selector['clinic_id'],
            $clinic_selector['invalid']
        );

        if ( $decision['allowed'] ) {
            return true;
        }

        if ( 403 === $decision['http_status'] ) {
            App::audit()->log(
                'FORBIDDEN_ACCESS_ATTEMPT',
                [ 'wp_user_id' => $user_id, 'role' => $decision['role'] ],
                'patient',
                null,
                null,
                null,
                null,
                [ 'reason' => $decision['reason'] ]
            );
        }

        return $this->error( $decision['code'], $decision['http_status'], $decision['message'] );
    }

    /**
     * Extracts an optional Clinic selector from `X-CPMS-Clinic-Id` and/or
     * `clinic_id` without trusting browser input as authority.
     *
     * @return array{clinic_id: ?int, invalid: bool}
     */
    private function extract_patient_clinic_selector( WP_REST_Request $request ): array {
        $header = $this->parse_optional_positive_selector( $request->get_header( 'X-CPMS-Clinic-Id' ) );
        $param  = $this->parse_optional_positive_selector( $request->get_param( 'clinic_id' ) );
        if ( $header['invalid'] || $param['invalid'] ) {
            return [ 'clinic_id' => null, 'invalid' => true ];
        }
        if ( null !== $header['value'] && null !== $param['value'] && $header['value'] !== $param['value'] ) {
            return [ 'clinic_id' => null, 'invalid' => true ];
        }

        return [
            'clinic_id' => $header['value'] ?? $param['value'],
            'invalid'   => false,
        ];
    }

    /**
     * Parses an optional positive integer selector, flagging malformed or
     * non-positive values as invalid.
     *
     * @return array{value: ?int, invalid: bool}
     */
    private function parse_optional_positive_selector( mixed $raw ): array {
        if ( null === $raw || '' === $raw ) {
            return [ 'value' => null, 'invalid' => false ];
        }
        if ( is_int( $raw ) ) {
            return $raw > 0 ? [ 'value' => $raw, 'invalid' => false ] : [ 'value' => null, 'invalid' => true ];
        }
        if ( is_string( $raw ) ) {
            $trimmed = trim( $raw );
            if ( '' === $trimmed ) {
                return [ 'value' => null, 'invalid' => false ];
            }
            if ( preg_match( '/^[1-9]\d*$/', $trimmed ) === 1 ) {
                return [ 'value' => (int) $trimmed, 'invalid' => false ];
            }
        }

        return [ 'value' => null, 'invalid' => true ];
    }

    private static bool $patient_access_rest_hooks_registered = false;

    private static function ensure_patient_access_rest_hooks(): void {
        if ( self::$patient_access_rest_hooks_registered || ! function_exists( 'add_filter' ) ) {
            return;
        }
        self::$patient_access_rest_hooks_registered = true;
        add_filter(
            'rest_pre_dispatch',
            static function ( $result ) {
                PatientAccess::clear_rest_request_verifications();

                return $result;
            },
            0
        );
        add_filter(
            'rest_post_dispatch',
            static function ( $result ) {
                PatientAccess::clear_rest_request_verifications();

                return $result;
            },
            PHP_INT_MAX
        );
    }

    /**
     * Rate limit هدرها + کنترل.
     *
     * @return array{allowed: bool, remaining: int, reset_at: int}|WP_Error
     */
    protected function rateLimit(WP_REST_Request $request, string $key, int $max, int $windowSec)
    {
        $result = App::rate()->hit($key, $max, $windowSec);

        if (!$result['allowed']) {
            return $this->error('CLINIC_RATE_LIMITED', 429, 'درخواست‌های شما موقتاً محدود شده است', [
                'retry_after' => $result['reset_at'] - time(),
            ]);
        }

        return $result;
    }

    /**
     * پاسخ خطای استاندارد (Contract §0 / ADR-0019):
     * top-level `code` = ثابت ماشین‌خوان `CLINIC_*` (Stable) — `message` = فارسی
     * کاربر — `data.status` = HTTP. جزئیات فنی فقط در Log.
     */
    protected function error(string $code, int $http, string $message, array $data = []): WP_Error
    {
        // «status» کلید رزرو Envelope است — حتی اگر Data خطا هم‌نام داشته باشد،
        // HTTP Status رسمی Envelope اولویت دارد (مصون از تداخل کلید).
        return new WP_Error($code, $message, array_merge($data, ['status' => $http]));
    }

    /**
     * پاسخ موفق استاندارد.
     *
     * @param mixed $data
     */
    protected function success($data, int $status = 200): WP_REST_Response
    {
        $response = new WP_REST_Response(['data' => $data], $status);
        // Correlation ID (M10) — برای Trace از سمت کلاینت/Log
        if (function_exists('cpms_request_id')) {
            $response->header('X-CPMS-Correlation-Id', (string) cpms_request_id());
        }

        return $response;
    }

    /**
     * استخراج کلاینت با اعتبارسنجی (UUID).
     */
    protected function idempotencyKey(WP_REST_Request $request): ?string
    {
        $key = $request->get_header('Idempotency-Key');

        return (is_string($key) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key))
            ? strtolower($key)
            : null;
    }
}
