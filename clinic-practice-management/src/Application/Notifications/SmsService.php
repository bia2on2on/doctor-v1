<?php

declare(strict_types=1);

namespace ClinicCore\Application\Notifications;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Sms\RetryClassifier;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Sms\SmsMessageStatus;
use ClinicCore\Domain\Sms\SmsTemplateException;
use ClinicCore\Domain\Sms\SmsTemplateRenderer;
use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Queue\JobQueue;
use ClinicCore\Infrastructure\Sms\CredentialVault;
use ClinicCore\Infrastructure\Sms\SmsProviderInterface;
use ClinicCore\Infrastructure\Sms\SmsProviderRegistry;
use ClinicCore\Infrastructure\Sms\SmsSendException;
use ClinicCore\Infrastructure\Sms\SsrfGuard;
use ClinicCore\Settings\Settings;
use ClinicCore\Settings\SettingsFactory;
use DomainException;

/**
 * سرویس پیامک — لایه میانی بین Business Logic و Providerها (ADR-0025).
 *
 * Business Logic فقط sendEvent() را صدا می‌زند:
 *   Template Resolution + Variable Validation + Record + Dedupe + Queue + Retry + Status.
 *
 * هیچ Provider خاصی اینجا نام‌برده نمی‌شود (Provider-Agnostic).
 *
 * ────────────────────────────────────────────────────────────────────────────
 * Phase 2 — تفکیک پیکربندیِ per-Clinic (§5-D).
 *
 * پیش از این، این سرویس **یک** نمونهٔ `Settings` را در لحظهٔ ساخت می‌گرفت و
 * همان را برای هر پیامی به کار می‌برد. نتیجه: پیامِ Clinic B با sender /
 * timeout / **credentialِ sealedِ Clinic A** به Provider می‌رفت، و چون کلیدِ
 * Vault سطحِ نصب است رمزگشاییِ credentialِ Clinicِ اشتباه **بی‌صدا موفق
 * می‌شود** (§5-D-2) — یعنی رمزنگاری مرزِ tenant نیست.
 *
 * اکنون دو مسیرِ کاملاً جدا وجود دارد و هیچ‌کدام به state سطحِ process تکیه
 * نمی‌کند (§5-D-1):
 *   ۱) `currentSettings()` — Clinicِ فعالِ عملیاتِ جاری (مسیر admin/REST/inline)؛
 *   ۲) `settingsForClinic()` — Clinicِ **مالکِ durable** عملیات:
 *      `dispatchMessage()` از `cpms_sms_messages.clinic_id` و `sendEvent()` از
 *      `clinic_id` صریحِ caller.
 *
 * به همین دلیل این سرویس **scope-neutral** است: singletonِ سطح process بودنش
 * دیگر Clinicِ bootstrap را میخ نمی‌کند و `A → B → A` هر بار پیکربندیِ خودش
 * را می‌گیرد (RT-6).
 * ────────────────────────────────────────────────────────────────────────────
 */
final class SmsService
{
    /** رویداد داخلی برای پیامک آزمایشی (خارج از رویدادهای بیزنس). */
    public const EVENT_TEST = 'test';
    public const EVENT_MANUAL = 'manual';

    /**
     * Explicit delivery classification for an OTP that can no longer be
     * delivered: the plaintext code is never persisted, so a re-drive after the
     * originating request ended cannot reconstruct it (D5 — fail closed).
     */
    public const OTP_NO_RETRY_CODE = 'CLINIC_SMS_OTP_NO_RETRY';

    private const UPDATE_COLUMNS = ['status', 'attempts', 'failure_code', 'provider_msg_id', 'provider'];

    /**
     * In-memory text to hand to the provider instead of the stored copy, for
     * ONE message row: `[ text, message_id ]`.
     *
     * Why a bound field instead of a dispatchMessage() parameter: the stored
     * copy of a test-send is masked, the provider must still receive the staff
     * text, and dispatchMessage()'s signature stays exactly as it was so no
     * exemption is needed on a public method name or an existing parameter.
     * The binding carries the row id, so the override can never be delivered
     * on behalf of a different message; sendEvent() always clears it in a
     * finally block, and a stale value is ignored anyway by the id check.
     *
     * @var array{0: string, 1: int}|null
     */
    private array|null $live_text = null;

    /**
     * Fixed UTC instant for the dispatch-time sending-window check; null reads
     * the wall clock. The job carries no clock of its own, so tests (and the
     * queue worker's own unit tests) need one seam instead of waiting.
     */
    private static ?\DateTimeImmutable $test_now_utc = null;

    /**
     * Test seam: pin the instant dispatch-time window checks are evaluated at.
     * Pass null to read the wall clock again.
     */
    public static function setTestNowUtc( ?\DateTimeImmutable $now ): void // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established seam name; tests call it as App::smsService()::setTestNowUtc().
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS: this file opens braces on their own line.
        self::$test_now_utc = $now === null ? null : $now->setTimezone( new \DateTimeZone( 'UTC' ) );
    }

    private function now_utc(): \DateTimeImmutable {
        return self::$test_now_utc ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
    }

    /**
     * @param \Closure(): int $currentClinicResolver Clinicِ فعالِ عملیاتِ جاری
     *        (از scope درخواست). به‌صورت Closure تزریق می‌شود تا این سرویس به
     *        bootstrap گره نخورد و ساختنش به هیچ Clinic‌ای نیاز نداشته باشد —
     *        یعنی `App::smsService()` دیگر مرزِ tick را با `CLINIC_SCOPE_REQUIRED`
     *        نمی‌اندازد (RT-4).
     */
    public function __construct(
        private readonly CpmsDb $db,
        private readonly SettingsFactory $settingsFactory,
        private readonly SmsProviderRegistry $providers,
        private readonly CredentialVault $vault,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        private readonly JobQueue $jobs,
        private readonly \Closure $currentClinicResolver, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing constructor API.
        private readonly ?\ClinicCore\Domain\Licensing\LicenseGate $license_gate = null
    ) {
    }

    /**
     * Three-stage license (design §7.3 staff/settings row, final 2026-11-17):
     * Stage 3 is view-only; only offline license activation/renewal remains writable.
     */
    private function settings_write_blocked(): bool {
        $gate     = $this->license_gate ?? \ClinicCore\Bootstrap\App::licenseGate();
        $decision = $gate->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( $decision->allowed ) {
            return false;
        }
        $this->op->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );

        return true;
    }

    /**
     * Server-derived care linkage for the Stage 2 SMS lane (design §7.2 item 6;
     * T-R12-14): a commercial SMS is care-related only when it references a
     * persisted care row owned by the same Clinic. Anything else — synthetic ids,
     * missing context, other tenants' rows — is new business and stays closed.
     */
    private function care_linked_context( ?string $context_type, ?int $context_id, int $clinic_id ): bool {
        if ( null === $context_type || null === $context_id || $context_id <= 0 || $clinic_id <= 0 ) {
            return false;
        }
        $table = null;
        if ( 'appointment' === $context_type ) {
            $table = 'cpms_appointments';
        } elseif ( 'follow_up' === $context_type ) {
            $table = 'cpms_follow_ups';
        } else {
            return false;
        }
        try {
            $row = $this->db->fetchRow( 'SELECT id FROM ' . $this->db->table( $table ) . ' WHERE id = %d AND clinic_id = %d', [ $context_id, $clinic_id ] );

            return is_array( $row ) && $row !== [];
        } catch ( \Throwable ) {
            return false;
        }
    }

    private function allows_licensed_event( string $event, ?string $context_type = null, ?int $context_id = null, int $clinic_id = 0 ): bool {
        // OTP and patient binding verification notice are authentication/security events, not commercial reminders.
        if ( in_array( $event, [ SmsEvents::OTP, SmsEvents::PATIENT_BINDING_VERIFIED ], true ) ) {
            return true;
        }
        $gate    = $this->license_gate ?? \ClinicCore\Bootstrap\App::licenseGate();
        $context = [ 'care_linked' => $this->care_linked_context( $context_type, $context_id, $clinic_id ) ];

        return $gate->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SMS_COMMERCIAL, $context )->allowed;
    }

    // =========================================================
    // Resolution پیکربندیِ per-Clinic (§5-D)
    // =========================================================

    /**
     * EOT-SMS-1 (D3) — the visit thank-you is once per VISIT, not per day.
     *
     * The key carries no date part, and the earlier generations of the same
     * visit are inspected before a new one is created: an in-flight or already
     * sent/delivered generation is returned instead of a second message, and a
     * later generation gets a key derived from the previous row id, so the
     * UNIQUE dedupe key stays collision-free.
     *
     * @return array{duplicate: array{message_id: int, status: string}|null, key: string}
     */
    private function once_per_visit_key( int $clinic_id, string $event, string $context_type, int $context_id ): array
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS: this file opens braces on their own line.
        $key  = hash( 'sha256', $clinic_id . '|' . $event . '|' . $context_type . '|' . $context_id );
        $rows = $this->db->fetchAll(
            'SELECT id, status FROM ' . $this->db->table( 'cpms_sms_messages' ) . ' WHERE clinic_id = %d AND event = %s AND context_type = %s AND context_id = %d ORDER BY id ASC',
            [ $clinic_id, $event, $context_type, $context_id ]
        );
        $rows = is_array( $rows ) ? $rows : [];

        foreach ( $rows as $row ) {
            $status = (string) ( $row['status'] ?? '' );
            if ( SmsMessageStatus::isInFlight( $status )
                || in_array( $status, [ SmsMessageStatus::SENT, SmsMessageStatus::DELIVERED ], true ) ) {
                return [ 'duplicate' => [ 'message_id' => (int) $row['id'], 'status' => $status ], 'key' => $key ];
            }
        }

        if ( [] !== $rows ) {
            $key = $this->next_generation_key( $key, (int) $rows[ count( $rows ) - 1 ]['id'] );
        }

        return [ 'duplicate' => null, 'key' => $key ];
    }

    /**
     * نسلِ بعدیِ کلیدِ Dedupe برای یک ردیفِ FAILED.
     *
     * ستون `cpms_sms_messages.dedupe_key` مقدار `CHAR(64)` است؛ چسباندنِ
     * متنیِ `-<id>` هم از طولِ ستون می‌گذرد و هم پس از برش، با کلیدِ پایه
     * یکسان می‌شود (برخورد `uq_dedupe`). پس کلیدِ نسلِ بعد **مشتق** می‌شود و
     * به همین دلیل همیشه ۶۴ نویسه می‌ماند.
     */
    private function next_generation_key( string $key, int $previous_id ): string
    { // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- WPCS: this file opens braces on their own line.
        return hash( 'sha256', $key . '|' . $previous_id );
    }

    /**
     * EOT-SMS-1 (D7) — ارسال به نمایندگیِ یک Clinicِ **صریح**، نه scope محیطی.
     *
     * فراخوانِ داخلی (هوکِ خروجِ ویزیت) Clinic را از ردیفِ durable ویزیت دارد،
     * نه از `App::scope()`. اینجا scope فقط برای طولِ همان فراخوانی bind می‌شود
     * و در `finally` به مقدارِ قبلی برمی‌گردد، تا هر خوانندهٔ پایین‌دستی که
     * Clinic را به‌صورت lazy حل می‌کند (اعتبارنامهٔ provider، `sms.generic`)
     * همان Clinicِ مالک را ببیند و state درخواستِ قبلی نشت نکند.
     *
     * @param array<string, string> $vars
     *
     * @return array{message_id: int, status: string}
     *
     * @throws DomainException | SmsTemplateException
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- camelCase name matches the established public API of this file (sendEvent, dispatchMessage).
    public function sendEventForClinic(
        int $clinic_id,
        string $event,
        string $mobile,
        array $vars = [],
        ?string $context_type = null,
        ?int $context_id = null,
        ?\DateTimeImmutable $run_after = null
    ): array {
        $restore = $this->bindClinicScope( $clinic_id );
        try {
            return $this->sendEvent( $clinic_id, $event, $mobile, $vars, $context_type, $context_id, false, 5, null, $run_after );
        } finally {
            $restore();
        }
    }

    /**
     * پیکربندیِ Clinicِ **فعالِ عملیاتِ جاری** — مسیر admin/REST/inline.
     *
     * در هر فراخوانی حل می‌شود (نه در لحظهٔ ساخت)، پس تغییرِ scope در همان
     * فرآیند فوراً اثر می‌کند و state گامِ قبلی نشت نمی‌کند (RT-6). کشِ
     * نمونه‌ها در `SettingsFactory` و کلیدش `clinicId` است (§5-D-2).
     */
    private function currentSettings(): Settings
    {
        return $this->settingsFactory->forClinic((int) ($this->currentClinicResolver)());
    }

    /**
     * پیکربندیِ یک Clinic **صریحاً مالکِ عملیات** — مسیرِ صف/Job.
     *
     * Clinic از منبعِ durable/authoritative می‌آید (مالکیت ردیف پیام یا
     * `clinic_id` صریحِ caller)، **نه** از کاربرِ جاری، نه از REST context، نه
     * از Job قبلی، و نه از نمونهٔ `Settings` متعلق به Clinic دیگر (§5-D-1).
     * شناسهٔ نامعتبر ⇒ Fail-Closed (بدون Clinic پیش‌فرض/حدسی).
     *
     * @throws \ClinicCore\Application\Scope\ScopeRequiredException
     */
    private function settingsForClinic(int $clinicId): Settings
    {
        return $this->settingsFactory->forClinic($clinicId);
    }

    /**
     * بستنِ scope به Clinicِ مالک، فقط برای مدتِ همان عملیات.
     *
     * چرا لازم است: هر وابستگیِ پایین‌دستی که خودش scope را حل می‌کند — از جمله
     * `GenericApiSmsProvider` که `sms.generic` را به‌صورت lazy و per-Clinic
     * می‌خواند — باید همان Clinicِ مالکِ پیام را ببیند، نه Clinicِ bootstrap.
     * الگو، همان الگوی کاریِ موجودِ `ExportService::bindJobClinic()` است.
     *
     * @return \Closure(): void بازگردانیِ scope قبلی (همیشه در `finally`)
     */
    private function bindClinicScope(int $clinicId): \Closure
    {
        $previous = ScopeContext::tryGet();
        ScopeContext::set(ClinicScope::forClinic($clinicId));

        return static function () use ($previous): void {
            if ($previous instanceof ClinicScope) {
                ScopeContext::set($previous);
            } else {
                ScopeContext::clear();
            }
        };
    }


    // =========================================================
    // ارسال (دریافتی برای Business Logic)
    // =========================================================

    /**
     * ارسال یک رویداد SMS (الزام §8/§19).
     *
     * @param array<string, string> $vars        متغیرهای داخلی
     * @param string|null           $overrideText متن دلخواه (فقط test — بدون Template)
     * @param \DateTimeImmutable|null $run_after زمان اجرای Job ارسال (UTC)؛ null = اکنون.
     *        فقط مسیر Queue را زمان‌بندی می‌کند (بدون تغییر Schema) — برای Defer به
     *        بازهٔ ارسال مجاز استفاده می‌شود.
     *
     * @return array{message_id: int, status: string}
     *
     * @throws DomainException | SmsTemplateException
     */
    public function sendEvent(
        int $clinic_id,
        string $event,
        string $mobile,
        array $vars = [],
        ?string $contextType = null,
        ?int $contextId = null,
        bool $inline = false,
        int $priority = 5,
        ?string $overrideText = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published parameter name kept unchanged.
        ?\DateTimeImmutable $run_after = null
    ): array {
        $isTest = in_array( $event, [ self::EVENT_TEST, self::EVENT_MANUAL ], true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established local used by the existing dispatch path.
        $info = $isTest ? null : SmsEvents::info($event);
        if (!$isTest && $info === null) {
            throw new DomainException('CLINIC_SMS_EVENT_UNKNOWN: ' . $event);
        }
        $event_settings   = $this->settingsForClinic( $clinic_id );
        $event_is_enabled = $this->event_enabled( $event_settings, $event );
        if ( ! $isTest && ! $event_is_enabled ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established dispatch local.
            return [ 'message_id' => 0, 'status' => 'SUPPRESSED' ];
        }
        if ( ! $this->allows_licensed_event( $event, $contextType, $contextId, $clinic_id ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing camelCase parameters
            // Do not fail the clinical transaction because its optional SMS is suppressed.
            $this->op->info( 'sms.license_suppressed', [ 'event' => $event ] );
            return [ 'message_id' => 0, 'status' => SmsMessageStatus::FAILED ];
        }
        $normalized = MobileValidator::normalize($mobile);
        if ($normalized === null) {
            throw new DomainException('CLINIC_MOBILE_INVALID');
        }

        // Phase 2 (§5-D): پیکربندی برای **همان** Clinicِ صریحِ caller حل می‌شود —
        // نه برای Clinicِ process. مرزِ اعتماد تغییر نکرده: `clinic_id` همچنان
        // از callerِ داخلیِ موردِ اعتماد می‌آید و قواعدِ scopeِ سمتِ سرور
        // (RestClinicContext) دست‌نخورده است؛ تفاوت این است که اکنون این شناسه
        // **کلیدِ حلِ پیکربندی** است، به‌جای اینکه برای پیکربندی نادیده گرفته
        // شود و پیکربندیِ Clinicِ دیگری به کار رود.
        $settings = $this->settingsForClinic($clinic_id);

        // Template/Text Resolution
        $provider = $this->activeProvider($settings);
        $templateId = '';
        $useTemplate = false;
        if ($isTest) {
            $text = (string) $overrideText;
        } else {
            $templateId = $this->templateConfig($settings, $event)['template_id'];
            $useTemplate = $templateId !== '' && $provider !== null && !empty($provider->capabilities()['template']);
            $text = $useTemplate
                ? '[Template Provider: ' . ($info['label'] ?? $event) . ']'
                : SmsTemplateRenderer::render( $this->event_text( $settings, $event, $info['default_text'] ), $vars, $info['variables'], $info['required'] );
        }
        // CPMS-20261224-052 (box B5) — the four pattern events: recall, login
        // code, booking confirmation and appointment reminder. These go out as an
        // approved pattern only. With no pattern code configured the send is
        // refused here, before a queue row or a provider call, and the Persian
        // warning plus a link to the setting is returned to the caller.
        //
        // CPMS-20261224-065 — the refusal applies when the message would go out
        // through an SMS *panel*. That is what box B5 describes in its own words: the
        // pattern code is "the panel's approved template id", and the four events are
        // to go out as an approved pattern rather than as free text.
        //
        // In this plugin the panel adapters are exactly the classes that extend
        // ClinicCore\Infrastructure\Sms\Providers\AbstractHttpSmsProvider
        // (src/Infrastructure/Sms/Providers/): Ippanel, FarazSms, Ghasedak,
        // Kavenegar, Melipayamak, SmsIr and CustomConnection. The other transports
        // are not panels — LogSmsProvider only writes to the operation log and sends
        // nothing (its own docblock, LogSmsProvider.php:12), GenericApiSmsProvider is
        // a plain HTTP text adapter, and the test doubles under tests/Support record
        // the message in memory. For those there is no panel to approve a pattern, so
        // requiring one there refused the message instead: the login code answered
        // 503 CLINIC_OTP_DELIVERY_FAILED on a fresh installation and across the test
        // suite, and five release-1 SMS classes went red, measured identical on the
        // pristine release-2 base fb67f947 and on the 052 result tree f1906db5.
        // PatternGuard itself is unchanged, so the four events still require a
        // pattern code for a Clinic that is connected to a panel, and
        // PatternGuard::check() keeps answering the same way for its own callers and
        // tests. The established OTP contract is kept too: a challenge without a
        // booking selection is continuity of care and stays available
        // (src/Rest/OtpController.php:82-84).
        $needs_panel_pattern = $provider instanceof \ClinicCore\Infrastructure\Sms\Providers\AbstractHttpSmsProvider; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established dispatch locals in this method.
        if ( ! $isTest && $needs_panel_pattern && \ClinicCore\Application\Sms\PatternGuard::needs_pattern( $event ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established dispatch local.
            // CPMS-20261224-065 / CPMS-20261224-066C — the arguments were in the
            // wrong order here: the call passed ($event, $templateId), so PHP raised a
            // TypeError ("Argument #1 ($templates) must be of type array, string given")
            // on the first pattern event it reached. The declared signature is
            // PatternGuard::check( array $templates, string $event, ?string $settings_url
            // = null ) at src/Application/Sms/PatternGuard.php:60, and the stored
            // templates array for this Clinic is what it wants first. $event_settings is
            // this Clinic's own settings, resolved at line 354 above.
            $pattern_check = \ClinicCore\Application\Sms\PatternGuard::check( (array) $event_settings->get( 'sms.templates', [] ), $event );
            if ( $pattern_check['allowed'] !== true ) {
                $this->op->warning(
                    'sms.pattern_code_missing',
                    [ 'event' => $event, 'clinic_id' => $clinic_id ]
                );

                return [
                    'message_id'    => 0,
                    'status'        => 'PATTERN_REQUIRED',
                    'warning'       => $pattern_check['warning'],
                    'settings_link' => $pattern_check['link'],
                    'warning_html'  => \ClinicCore\Application\Sms\PatternGuard::warning_html( $pattern_check['warning'], $pattern_check['link'] ),
                ];
            }
        }

        if (mb_strlen($text) > 1000) {
            throw new SmsTemplateException('CLINIC_SMS_MESSAGE_INVALID', 'متن پیام بیش از حد مجاز است');
        }

        // ایمنی OTP (§8 Baseline: «OTP خام ذخیره نشود»):
        //  - متن ذخیره‌شده Mask (کد به‌جای مقدار: ***)
        //  - متغیرها ذخیره نمی‌شوند (کد فقط در لحظه Dispatch Live است)
        $isOtp = $event === SmsEvents::OTP;
        if ($isOtp && !$useTemplate) {
            $text = str_replace((string) ($vars['otp_code'] ?? ''), '***', $text);
        }
        // B0-PR3 follow-up: vars_json is a stored copy AND the template-variable
        // source on a later dispatch; NID-shaped runs are masked, content is not.
        $storedVars = ( $isOtp || $isTest ) ? null : (string) json_encode( $this->redact_vars( $vars ), JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pre-existing $storedVars/$isOtp/$isTest locals; the existing json_encode contract is unchanged.

        // Test-send free text is staff-typed: a NID may be pasted into it, so the
        // stored copy is masked exactly like every other persisted text. The text
        // handed to the provider is NOT changed (product decision, owner question):
        // dispatchMessage() receives it as a live override, the same transient
        // mechanism an OTP code uses, and never reads it back from the row.
        $live_test_text = null;
        if ( $isTest ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing $isTest local.
            $live_test_text = $text;
            $text           = NationalIdValidator::redact_digits( $text );
        }

        // Dedupe (الزام §20): رویدادهای وابسته به Context — بدون ارسال تکراری
        $dedupeKey = null;
        // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- this block reuses the published camelCase parameters of sendEvent() ($contextType/$contextId) and its pre-existing $dedupeKey local.
        if ( SmsEvents::VISIT_THANK_YOU === $event && null !== $contextType && null !== $contextId ) {
            $once = $this->once_per_visit_key( $clinic_id, $event, (string) $contextType, (int) $contextId );
            if ( null !== $once['duplicate'] ) {
                return $once['duplicate'];
            }
            $dedupeKey = $once['key'];
        } elseif ( $contextType !== null && $contextId !== null ) {
            // C6‑F: هویت Clinic داخل dedupe_key — وگرنه uq_dedupe (UNIQUE سراسری روی
            // dedupe_key) یک رویداد/Context/روزِ یکسان را **بین** دو Clinic سرکوب می‌کند.
            $dedupeKey = hash('sha256', $clinic_id . '|' . $event . '|' . $contextType . '|' . $contextId . '|' . gmdate('Y-m-d'));
            $existing = $this->db->fetchRow(
                'SELECT id, status FROM ' . $this->db->table('cpms_sms_messages') . ' WHERE dedupe_key = %s AND clinic_id = %d LIMIT 1',
                [$dedupeKey, $clinic_id]
            );
            if ($existing !== null) {
                $status = (string) $existing['status'];
                if (SmsMessageStatus::isInFlight($status)
                    || in_array($status, [SmsMessageStatus::SENT, SmsMessageStatus::DELIVERED], true)) {
                    return ['message_id' => (int) $existing['id'], 'status' => $status];
                }
                // رکورد قبلی FAILED است → Re-send: نسل جدید (جلوگیری از برخورد UNIQUE)
                // Other events keep main's failed-generation rule verbatim: the row id
                // is appended to the day-scoped key, exactly as before this PR.
                $dedupeKey = $dedupeKey . '-' . (int) $existing['id'];
            }
        }
        // phpcs:enable

        $advanced = (array) $settings->get('sms.advanced', []);
        $maxAttempts = (int) ($advanced['retry_count'] ?? 3);

        $this->db->insert('cpms_sms_messages', [
            'clinic_id' => $clinic_id,
            'event' => $event,
            'recipient' => $normalized,
            'message' => $text,
            'vars_json' => $storedVars,
            'provider' => $provider?->id(),
            'template_id' => $useTemplate ? $templateId : null,
            'status' => $inline ? SmsMessageStatus::SENDING : SmsMessageStatus::QUEUED,
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'dedupe_key' => $dedupeKey,
            'context_type' => $contextType,
            'context_id' => $contextId,
            'created_at' => $this->db->nowUtcSql(),
        ]);
        $messageId = $this->db->wpdb_last_insert_id();

        // OTP: همیشه Inline + بدون Queue-Retry (کد ذخیره نشده — Retry = ارسال کد جدید توسط کاربر)
        if ($inline || $isOtp) {
            $this->live_text = $live_test_text !== null ? [ $live_test_text, $messageId ] : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing $messageId local.
            try {
                $this->dispatchMessage( $messageId, $isOtp ? $vars : null ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing $messageId/$isOtp locals.
            } finally {
                $this->live_text = null;
            }
        } else {
            $this->jobs->enqueue('sms.send', ['message_id' => $messageId], $run_after, priority: $priority, maxAttempts: $maxAttempts); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established compact call style; only $run_after is new here.
        }

        $row = $this->fetchMessage($messageId);

        return [
            'message_id' => $messageId,
            'status' => (string) ($row['status'] ?? ($inline ? SmsMessageStatus::FAILED : SmsMessageStatus::QUEUED)),
        ];
    }

    /**
     * The instant a thank-you message must wait for, or null when the window is
     * open at check time.
     *
     * The window is read once for one instant: the same `$now` decides whether
     * the window is open and, when it is closed, which opening to schedule next.
     * The operational zone is the Location of the same Clinic, falling back to the
     * Clinic row's own zone — the same inputs record time uses.
     *
     * @param array<string, mixed> $row Persisted cpms_sms_messages row.
     */
    private function thank_you_window_deferral( array $row ): ?\DateTimeImmutable {
        $clinic_id = (int) ( $row['clinic_id'] ?? 0 );
        if ( $clinic_id <= 0 ) {
            return null;
        }
        try {
            $settings     = $this->settingsForClinic( $clinic_id );
            $timezone     = null;
            $context_type = (string) ( $row['context_type'] ?? '' );
            $context_id   = (int) ( $row['context_id'] ?? 0 );
            if ( 'visit' === $context_type && $context_id > 0 ) {
                $zone = $this->db->fetchValue(
                    'SELECT l.timezone FROM ' . $this->db->table( 'cpms_locations' ) . ' l'
                        . ' INNER JOIN ' . $this->db->table( 'cpms_visits' ) . ' v ON v.location_id = l.id'
                        . ' WHERE v.id = %d AND v.clinic_id = %d AND l.clinic_id = %d LIMIT 1',
                    [ $context_id, $clinic_id, $clinic_id ]
                );
                if ( is_string( $zone ) && '' !== trim( $zone ) ) {
                    $timezone = $zone;
                }
            }
            $window = NotificationService::sms_window_at( $settings, $timezone, $this->now_utc() );

            return $window['open'] ? null : $window['opening'];
        } catch ( \Throwable $e ) {
            // An unreadable window must not turn into a send outside it: hold the
            // message and let a later run try again.
            $this->op->warning( 'sms.window_unreadable', [ 'message_id' => (int) ( $row['id'] ?? 0 ), 'error' => $e->getMessage() ] );

            return $this->now_utc()->modify( '+1 hour' );
        }
    }

    /**
     * Whether a bound in-memory text belongs to this exact row. A null binding,
     * or one created for another row, yields false: the caller then falls back
     * to the row's own stored text.
     */
    private function live_text_applies_to( int $message_id ): bool {
        return $this->live_text !== null && $this->live_text[1] === $message_id;
    }

    /**
     * تلاش برای ارسال یک Message (idempotent — برای Job + Fast-path).
     * شکست Retryable با Attempts باقی‌مانده → RETRYING (Job Queue تکرار می‌کند).
     *
     * @param array<string, string>|null $live_vars متغیرهای زنده (OTP — کد هرگز ذخیره نمی‌شود)
     */
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy public method name; renaming it is a cross-file API change outside this scope.
    public function dispatchMessage( int $message_id, ?array $live_vars = null ): void
    {
        $row = $this->fetchMessage( $message_id );
        if ($row === [] || SmsMessageStatus::isTerminal((string) $row['status'])) {
            return; // Idempotency — اجرای تکراری Job بی‌اثر است
        }

        // Re-check queued messages: enqueue before T0 is not permission to send after T0.
        if ( ! $this->allows_licensed_event( (string) $row['event'], isset( $row['context_type'] ) ? (string) $row['context_type'] : null, isset( $row['context_id'] ) ? (int) $row['context_id'] : null, (int) ( $row['clinic_id'] ?? 0 ) ) ) {
            $this->updateMessage( (int) $row['id'], [ 'status' => SmsMessageStatus::FAILED, 'failure_code' => 'CLINIC_LICENSE_BLOCKED' ] );
            return;
        }

        // Send-time side of the sending window (EOT-SMS-1 D5), for the thank-you
        // event only: a job that runs after the window closed re-arms itself for
        // the next opening instead of calling a provider outside the window. A
        // terminal row returns above, before this check; a regenerated generation
        // arrives here as a new QUEUED row. One instant feeds both the open check
        // and the next opening, so the send is judged against the window it lands
        // in.
        if ( SmsEvents::VISIT_THANK_YOU === (string) $row['event'] ) {
            $defer_to = $this->thank_you_window_deferral( $row );
            if ( null !== $defer_to ) {
                $this->updateMessage( (int) $row['id'], [ 'status' => SmsMessageStatus::QUEUED, 'failure_code' => null ] );
                $this->jobs->enqueue( 'sms.send', [ 'message_id' => (int) $row['id'] ], $defer_to, 5, (int) ( $row['max_attempts'] ?? 3 ) );
                $this->op->info( 'sms.window_deferred', [ 'message_id' => (int) $row['id'], 'event' => (string) $row['event'] ] );

                return;
            }
        }

        if ( ! $this->event_enabled( $this->settingsForClinic( (int) $row['clinic_id'] ), (string) $row['event'] ) && SmsEvents::exists( (string) $row['event'] ) ) {
            $this->updateMessage( $message_id, [ 'status' => SmsMessageStatus::FAILED, 'failure_code' => 'CLINIC_SMS_EVENT_DISABLED' ] );
            return;
        }
        if ( self::EVENT_MANUAL === (string) $row['event'] && ! $this->live_text_applies_to( $message_id ) ) {
            $this->updateMessage( $message_id, [ 'status' => SmsMessageStatus::FAILED, 'failure_code' => 'CLINIC_SMS_NO_RETRY' ] );
            return;
        }
        $maxAttempts = (int) ($row['max_attempts'] ?? 3);
        $attempts = (int) $row['attempts'] + 1;
        if ($attempts > $maxAttempts) {
            $this->updateMessage(
                $message_id,
                [
                    'status'       => SmsMessageStatus::FAILED,
                    'attempts'     => $attempts,
                    'failure_code' => 'CLINIC_SMS_MAX_ATTEMPTS',
                ]
            );

            return;
        }

        // D5 (fail-closed retry): an OTP row never persists the plaintext code —
        // the stored message is masked ("***") and vars_json is NULL. Only the
        // immediate inline dispatch (sendEvent) still holds the live code in
        // process memory. A re-drive after the request ended (queue/job/manual
        // retry, possibly in another process) cannot reconstruct the code, so it
        // must never send the masked text or an empty template variable as if
        // the message were delivered. Classify explicitly and stop without
        // touching any provider — no reversible plaintext storage is introduced.
        $is_otp_event = (string) $row['event'] === SmsEvents::OTP;
        if ( $is_otp_event && ! $this->has_live_otp_code( $live_vars ) ) {
            $this->updateMessage(
                $message_id,
                [
                    'status'       => SmsMessageStatus::FAILED,
                    'attempts'     => $attempts,
                    'failure_code' => self::OTP_NO_RETRY_CODE,
                ]
            );
            $this->op->error(
                'SMS_OTP_FAILED_CLOSED',
                [
                    'message_id' => $message_id,
                    'code'       => self::OTP_NO_RETRY_CODE,
                ]
            );

            return;
        }

        // Phase 2 (RT-3 / §5-D-1..D-3) — مهم‌ترین اصلاحِ امنیتیِ این slice:
        // Clinicِ مالکِ پیام از **خودِ ردیف** خوانده می‌شود (منبعِ durable و
        // authoritative؛ همان `clinic_id` که در `sendEvent()` نوشته شده) و همهٔ
        // اجزای حساسِ tenant — provider، template، sender، advanced و
        // **credentialِ sealedِ `sms.auth`** — از پیکربندیِ **همان** Clinic حل
        // می‌شوند. هیچ‌کدام از اینها دیگر به کاربرِ جاری، REST context، Job
        // قبلی، یا نمونهٔ `Settings` متعلق به Clinicِ دیگر وابسته نیست.
        // شناسهٔ نامعتبر ⇒ Fail-Closed، بدون fallback به Clinic دیگر.
        $settings = $this->settingsForClinic((int) ($row['clinic_id'] ?? 0));
        $restoreScope = $this->bindClinicScope($settings->clinicId());

        $provider = $this->providers->get((string) ($row['provider'] ?? 'log'));
        $creds = $this->plaintextCredentials($settings);
        $opts = [
            'sender' => (string) $settings->get('sms.sender', ''),
            'timeout_sec' => (int) (($settings->get('sms.advanced', [])['timeout_sec'] ?? 5)),
        ];

        $this->updateMessage(
            $message_id,
            [
                'status'   => SmsMessageStatus::SENDING,
                'attempts' => $attempts,
            ]
        );

        try {
            if ($provider === null) {
                throw new SmsSendException('Provider پیامک تنظیم نشده است', false, 'CLINIC_SMS_NOT_CONFIGURED');
            }

            $variables = $live_vars ?? $this->templateVariables( $row['vars_json'] );
            if ($row['template_id'] !== null && !empty($provider->capabilities()['template'])) {
                $result = $provider->sendTemplate(
                    $creds,
                    (string) $row['recipient'],
                    (string) $row['template_id'],
                    $variables,
                    $opts
                );
            } else {
                // D5 (plain-text OTP dispatch): the stored OTP message is
                // deliberately masked ("***"), so it must never be sent as the
                // provider text. For an OTP event re-render the real message
                // transiently in memory from the event's default template and
                // the live vars; the value exists only for this provider call
                // and is never written back to cpms_sms_messages, vars_json,
                // logs or audit. Non-OTP messages keep their stored text.
                $outbound_text = (string) $row['message'];
                if ( $is_otp_event ) {
                    $outbound_text = $this->render_live_otp_text( $variables, $settings );
                } elseif ( $this->live_text_applies_to( $message_id ) && null !== $this->live_text ) {
                    $outbound_text = $this->live_text[0];
                }
                $result = $provider->sendText( $creds, (string) $row['recipient'], $outbound_text, $opts );
            }

            $this->updateMessage(
                $message_id,
                [
                    'status'          => SmsMessageStatus::SENT,
                    'provider_msg_id' => $result['provider_ref'] ?? null,
                    'failure_code'    => null,
                ]
            );
            $this->op->info(
                'SMS_SENT',
                [
                    'message_id' => $message_id,
                    'event'      => $row['event'],
                    'ref'        => $result['provider_ref'] ?? null,
                ]
            );
        } catch (\Throwable $e) {
            $verdict = RetryClassifier::classify($e);
            $code = method_exists($e, 'apiCode') ? (string) $e->apiCode() : 'CLINIC_SMS_PROVIDER_ERROR';

            // P2 fail-closed OTP classification: an OTP is ALWAYS dispatched inline
            // and is never enqueued (sendEvent() routes every OTP here directly), so
            // the plaintext code exists only in this request's memory and no
            // recoverable retry job can ever run — neither for the initial inline
            // attempt (live vars present) nor for a re-drive after the request ended
            // (live vars absent). A retryable provider error must therefore be
            // classified FAILED/permanent with the explicit no-retry code, never
            // RETRYING (which would promise a retry that cannot happen). Non-OTP
            // queued messages keep their normal retryable RETRYING behaviour.
            if (
                $verdict === RetryClassifier::RETRYABLE
                && in_array( (string) $row['event'], [ SmsEvents::OTP, self::EVENT_MANUAL ], true )
            ) {
                $code    = SmsEvents::OTP === (string) $row['event'] ? self::OTP_NO_RETRY_CODE : 'CLINIC_SMS_NO_RETRY';
                $verdict = RetryClassifier::PERMANENT;
            }

            if ( $verdict === RetryClassifier::RETRYABLE ) {
                $this->updateMessage(
                    $message_id,
                    [
                        'status'       => SmsMessageStatus::RETRYING,
                        'failure_code' => $code,
                    ]
                );
                $this->op->warning(
                    'SMS_RETRYING',
                    [
                        'message_id' => $message_id,
                        'code'       => $code,
                        'error'      => self::EVENT_MANUAL === (string) $row['event'] ? 'ارسال پیامک انجام نشد.' : $e->getMessage(),
                    ]
                );
            } else {
                $this->updateMessage(
                    $message_id,
                    [
                        'status'       => SmsMessageStatus::FAILED,
                        'failure_code' => $code,
                    ]
                );
                $this->op->error(
                    'SMS_FAILED',
                    [
                        'message_id' => $message_id,
                        'code'       => $code,
                        'error'      => self::EVENT_MANUAL === (string) $row['event'] ? 'ارسال پیامک انجام نشد.' : $e->getMessage(),
                    ]
                );
            }
        } finally {
            // هیچ scope‌ای نباید از این عملیات به عملیاتِ بعدیِ همان فرآیند نشت
            // کند (§5-D-1) — چه موفق، چه شکست، چه استثنا.
            $restoreScope();
        }
    }

    // =========================================================
    // تنظیمات / وضعیت / تست‌ها (REST Admin)
    // =========================================================

    /**
     * وضعیت Configuration (الزام §28) — بدون هیچ Secret.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $settings = $this->currentSettings();
        $providerId = (string) $settings->get('sms.provider', '') ?: 'log';
        $auth = $this->storedAuth($settings);
        $lastTest = (array) $settings->get('sms.last_test', []);
        $provider = $this->providers->get($providerId);
        $complete = $this->credentialsComplete($provider, (string) ($auth['method'] ?? ''), array_keys($auth['fields']));

        $state = match (true) {
            $provider === null, !$complete => 'NOT_CONFIGURED',
            ($lastTest['status'] ?? '') === 'failed' => 'ERROR',
            ($lastTest['status'] ?? '') === 'ok' => 'VERIFIED',
            default => 'CONFIGURED',
        };

        $masked = [];
        foreach ((array) ($auth['fields'] ?? []) as $field => $sealed) {
            if (is_array($sealed) && isset($sealed['last4'])) {
                $masked[$field] = '••••••••' . (string) $sealed['last4'];
            }
        }

        return [
            'state' => $state,
            'provider' => $providerId,
            'auth_method' => (string) ($auth['method'] ?? ''),
            'credentials' => $masked,
            'sender' => (string) $settings->get('sms.sender', ''),
            'last_test' => $lastTest,
            'advanced' => (array) $settings->get('sms.advanced', []),
        ];
    }

    /**
     * ذخیره تنظیمات (الزام §1/§27).
     * Credential خالی = حفظ قبلی؛ '__CLEAR__' = حذف صریح؛ مقدار جدید = replace.
     *
     * @param array<string, mixed> $in
     * @return array{ok: bool, state: string}
     */
    public function saveSettings(array $in, int $userId): array
    {
        if ( $this->settings_write_blocked() ) {
            throw new SmsTemplateException( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.' );
        }
        $settings = $this->currentSettings();
        // Every read below is read-modify-write input (blank credential
        // fields mean "retain the stored credential"), so all of it must
        // come from one verified snapshot: after a failed soft read, an
        // unverified empty default would silently drop stored credentials.
        $settings->require_verified_snapshot();
        $prevProvider = (string) $settings->get('sms.provider', '');

        $providerId = trim((string) ($in['provider'] ?? ''));
        $provider = $providerId === '' ? $this->providers->get('log') : $this->providers->get($providerId);
        if ($provider === null) {
            throw new SmsTemplateException('CLINIC_SMS_PROVIDER_UNKNOWN', 'Provider انتخابی یافت نشد');
        }

        $current = $this->storedAuth($settings);
        $method = trim((string) ($in['auth_method'] ?? ($current['method'] ?? '')));
        if ($provider->authMethods() !== [] && $method === '') {
            $method = (string) $provider->authMethods()[0];
        }
        if ($method !== '' && $provider->authMethods() !== [] && !in_array($method, $provider->authMethods(), true)) {
            throw new SmsTemplateException('CLINIC_SMS_AUTH_METHOD_INVALID', 'روش اتصال انتخابی برای این Provider پشتیبانی نمی‌شود');
        }

        // Validate the complete proposed generic mapping before any setting or
        // credential mutation. SSRF checks perform no HTTP request.
        $generic_next = is_array( $in['generic'] ?? null )
            ? $this->prepare_generic_config( $in['generic'] )
            : null;

        // Credentials (الزام §4/§27)
        $fields = is_array($in['credentials'] ?? null) ? $in['credentials'] : [];
        $newFields = $current['fields'];
        $changedCreds = false;
        foreach ($provider->authFields() as $field => $spec) {
            $input = (string) ($fields[$field] ?? '');
            if ($input === '__CLEAR__') {
                unset($newFields[$field]);
                $changedCreds = true;
                continue;
            }
            if ($input !== '') {
                $newFields[$field] = [
                    'sealed' => $this->vault->encrypt($input),
                    'last4' => CredentialVault::last4($input),
                ];
                $changedCreds = true;
            }
        }
        // فیلدهای مربوط به روش قبلی (دیگر لازم نیست) حذف می‌شوند
        $needed = $this->fieldsForMethod($provider, $method);
        foreach (array_keys($newFields) as $f) {
            if (!in_array($f, $needed, true)) {
                unset($newFields[$f]);
                $changedCreds = true;
            }
        }

        // One atomic transition for the whole configuration: provider,
        // credentials, sender, advanced and generic mapping commit
        // together or not at all.
        $sms_writes = [];
        if ( $providerId !== $prevProvider || $method !== (string) ( $current['method'] ?? '' ) || $changedCreds || $generic_next !== null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
            $sms_writes['sms.last_test'] = [];
        }

        $sms_writes['sms.provider'] = $providerId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
        $sms_writes['sms.auth']     = [ 'method' => $method, 'fields' => $newFields, 'updated_at' => gmdate( 'c' ) ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
        $sms_writes['sms.sender']   = $this->sanitizeSender( (string) ( $in['sender'] ?? '' ) );

        if (is_array($in['advanced'] ?? null)) {
            $advanced = (array) $settings->get('sms.advanced', []);
            $advanced['timeout_sec'] = max(1, min(30, (int) ($in['advanced']['timeout_sec'] ?? $advanced['timeout_sec'] ?? 5)));
            $advanced['retry_count'] = max(1, min(10, (int) ($in['advanced']['retry_count'] ?? $advanced['retry_count'] ?? 3)));
            $sms_writes['sms.advanced'] = $advanced;
        }

        if ( $generic_next !== null ) {
            $sms_writes['sms.generic'] = $generic_next;
        }
        $settings->set_many( $sms_writes, $userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.

        if ( $generic_next !== null ) {
            $this->auditSms( 'SMS_PROVIDER_CHANGED', $userId, [ 'provider' => 'generic_api', 'scope' => 'config' ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy local.
        }

        if ($providerId !== $prevProvider) {
            $this->auditSms('SMS_PROVIDER_CHANGED', $userId, ['provider' => $providerId]);
        }
        if ($changedCreds) {
            $this->auditSms('SMS_CREDENTIAL_UPDATED', $userId, ['method' => $method, 'fields' => array_keys($newFields)]);
        }

        return ['ok' => true, 'state' => (string) $this->status()['state']];
    }

    /**
     * Best-effort sms.last_test telemetry (a RUNTIME key, never audited):
     * a telemetry write failure is swallowed so it can never mask the
     * sanitized operation result or error that the caller must see.
     *
     * @param array<string, mixed> $payload
     */
    private function record_last_test( Settings $settings, array $payload, int $userId ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy signature parameter in this service.
        try {
            $settings->set( 'sms.last_test', $payload, $userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
        } catch ( \Throwable $e ) {
            // Telemetry only — the operation's own outcome stands.
            unset( $e );
        }
    }

    /**
     * تست اتصال (الزام §5).
     *
     * @param array<string, mixed> $in
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $in, int $userId): array
    {
        if ( $this->settings_write_blocked() ) {
            return ['ok' => false, 'message' => '✗ مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.'];
        }
        $settings = $this->currentSettings();
        $providerId = trim((string) ($in['provider'] ?? $settings->get('sms.provider', '')));
        $provider = $providerId === '' ? $this->providers->get('log') : $this->providers->get($providerId);
        if ($provider === null) {
            return ['ok' => false, 'message' => '✗ Provider یافت نشد.'];
        }

        $creds = $this->mergedCredentials($provider, (array) ($in['credentials'] ?? []), $settings);
        try {
            $result = $provider->testConnection( $creds );
        } catch ( SmsSendException $ex ) {
            $safe = $this->safe_connection_error( $ex );
            // Telemetry is best-effort: its failure must never mask the
            // sanitized provider error reported below.
            $this->record_last_test( $settings, [ 'status' => 'failed', 'at' => time(), 'provider' => $providerId, 'message' => $safe ], $userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals.
            $this->auditSms( 'SMS_CONNECTION_TESTED', $userId, [ 'provider' => $providerId, 'ok' => false ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals.
            throw new SmsTemplateException( $ex->apiCode(), $safe );
        }

        $last_test = [
            'status'   => $result['ok'] ? 'ok' : 'failed',
            'at'       => time(),
            'provider' => $providerId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
            'message'  => (string) $result['message'],
        ];
        $this->record_last_test( $settings, $last_test, $userId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy locals in this method.
        $this->auditSms('SMS_CONNECTION_TESTED', $userId, ['provider' => $providerId, 'ok' => (bool) $result['ok']]);

        return ['ok' => (bool) $result['ok'], 'message' => (string) $result['message']];
    }

    /**
     * ارسال پیامک آزمایشی (الزام §6).
     *
     * @return array{status: string, provider_msg_id: string|null, message: string}
     *
     * @throws SmsTemplateException
     */
    public function testSend(string $mobile, string $message, int $userId): array
    {
        $settings = $this->currentSettings();
        $normalized = MobileValidator::normalize($mobile);
        if ($normalized === null) {
            throw new SmsTemplateException('CLINIC_MOBILE_INVALID', 'شماره موبایل معتبر نیست');
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 350) {
            throw new SmsTemplateException('CLINIC_SMS_MESSAGE_INVALID', 'متن پیام باید ۱ تا ۳۵۰ نویسه باشد');
        }

        $result = $this->sendEvent($settings->clinicId(), self::EVENT_TEST, $normalized, [], null, null, inline: true, priority: 5, overrideText: $message);
        $row = $this->fetchMessage((int) $result['message_id']);

        $this->auditSms('SMS_TEST_SENT', $userId, ['event' => self::EVENT_TEST, 'status' => (string) $result['status']]);

        return [
            'status' => (string) $result['status'],
            'provider_msg_id' => $row['provider_msg_id'] ?? null,
            'message' => match ((string) $result['status']) {
                SmsMessageStatus::SENT => '✓ پیامک آزمایشی ارسال شد.',
                SmsMessageStatus::RETRYING => '⏳ ارسال در صف تکرار است (خطای موقت).',
                default => 'پیامک ارسال نشد؛ اتصال و اعتبار پنل را بررسی کنید و سپس دوباره تلاش کنید.',
            },
        ];
    }

    /**
     * Preview متن یک الگو (بدون ارسال) — برای UI (الزام §14).
     *
     * @param array<string, string> $vars
     * @return array{event: string, preview: string, variables: list<string>, uses_provider_template: bool}
     *
     * @throws SmsTemplateException
     */
    public function preview(string $event, array $vars): array
    {
        $settings = $this->currentSettings();
        $info = SmsEvents::info($event);
        if ($info === null) {
            throw new SmsTemplateException('CLINIC_SMS_EVENT_UNKNOWN', 'رویداد شناخته‌شده نیست');
        }
        $templateId = $this->templateConfig($settings, $event)['template_id'];
        $provider = $this->activeProvider($settings);
        $useTemplate = $templateId !== '' && $provider !== null && !empty($provider->capabilities()['template']);

        $preview = $useTemplate
            ? 'الگوی «' . $info['label'] . '»؛ متن نهایی در سامانهٔ پیامک ساخته می‌شود.'
            : SmsTemplateRenderer::render( $this->event_text( $settings, $event, $info['default_text'] ), $vars, $info['variables'], $info['required'] );

        return [
            'event' => $event,
            'preview' => $preview,
            'variables' => $info['variables'],
            'uses_provider_template' => $useTemplate,
        ];
    }

    /**
     * تست الگو (الزام §14) — Preview + ارسال واقعی به شماره تست.
     *
     * @param array<string, string> $vars
     * @return array{status: string, preview: string, provider_msg_id: string|null}
     *
     * @throws SmsTemplateException
     */
    public function testTemplate(string $event, string $mobile, array $vars, int $userId): array
    {
        $settings = $this->currentSettings();
        $preview = $this->preview($event, $vars);
        $normalized = MobileValidator::normalize($mobile);
        if ($normalized === null) {
            throw new SmsTemplateException('CLINIC_MOBILE_INVALID', 'شماره موبایل معتبر نیست');
        }

        $result = $this->sendEvent($settings->clinicId(), $event, $normalized, $vars, null, null, inline: true, priority: 6);
        $row = $this->fetchMessage((int) $result['message_id']);

        $this->auditSms('SMS_TEST_SENT', $userId, ['event' => $event, 'status' => (string) $result['status']]);

        return [
            'status' => (string) $result['status'],
            'preview' => (string) $preview['preview'],
            'provider_msg_id' => $row['provider_msg_id'] ?? null,
        ];
    }

    /**
     * لیست الگوها + وضعیت Templateها (الزام §11/§16).
     *
     * @return array<string, mixed>
     */
    public function templates(): array
    {
        $settings = $this->currentSettings();
        $stored = (array) $settings->get('sms.templates', []);
        $provider = $this->activeProvider($settings);
        $supportsTemplate = $provider !== null && !empty($provider->capabilities()['template']);

        $events = [];
        foreach (SmsEvents::all() as $id => $info) {
            $templateId = (string) ($stored[$id]['template_id'] ?? '');
            $events[$id] = [
                'label' => $info['label'],
                'variables' => $info['variables'],
                'required' => $info['required'],
                'variable_labels' => array_intersect_key(SmsEvents::VARIABLES, array_flip($info['variables'])),
                'default_text' => $info['default_text'],
                'enabled'                => $this->event_enabled( $settings, $id ),
                'local_text'             => (string) ( $stored[ $id ]['local_text'] ?? '' ),
                'template_id' => $templateId,
                'uses_provider_template' => $supportsTemplate && $templateId !== '',
                'validation' => $this->validateTemplate($settings, $templateId, $supportsTemplate),
                // CPMS-20261224-052 (box B5): these four events go out as an
                // approved pattern only. With no pattern code the send is refused
                // and the Persian warning below is shown with a link to here.
                'pattern_required' => \ClinicCore\Application\Sms\PatternGuard::needs_pattern( $id ), // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- the neighbouring entries in this legacy array keep their own spacing.
                'pattern_warning'  => \ClinicCore\Application\Sms\PatternGuard::needs_pattern( $id ) && $templateId === '' // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- the neighbouring entries keep their own spacing; $templateId is the existing local of this method.
                    ? \ClinicCore\Application\Sms\PatternGuard::warning_text( (string) $info['label'] )
                    : '',
            ];
        }

        return [
            'events'                     => $events,
            'provider_supports_template' => $supportsTemplate, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established capability local.
            'lead_hours'                 => $settings->get( 'appt.reminder_before_hours', 24 ),
            'window_start'               => $settings->get( 'notif.quiet_hours_start', '08:00' ),
            'window_end'                 => $settings->get( 'notif.quiet_hours_end', '21:00' ),
        ];
    }

    /**
     * ذخیره Template یک رویداد (الزام §11/§15).
     *
     * @return array{ok: bool}
     *
     * @throws SmsTemplateException
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- preserve the public method and named parameter API.
    public function saveTemplate( string $event, string $templateId, int $userId, ?bool $enabled = null, ?string $local_text = null ): array
    {
        if ( $this->settings_write_blocked() ) {
            throw new SmsTemplateException( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.' );
        }
        $settings = $this->currentSettings();
        $info = SmsEvents::info($event);
        if ($info === null) {
            throw new SmsTemplateException('CLINIC_SMS_EVENT_UNKNOWN', 'رویداد شناخته‌شده نیست');
        }
        if ( SmsEvents::OTP === $event && false === $enabled ) {
            throw new SmsTemplateException( 'CLINIC_SMS_OTP_REQUIRED', 'پیامک کد ورود باید فعال باشد.' );
        }
        if ( null !== $local_text && mb_strlen( $local_text ) > 1000 ) {
            throw new SmsTemplateException( 'CLINIC_SMS_MESSAGE_INVALID', 'متن الگو بیش از ۱۰۰۰ نویسه است.' );
        }
        if ( null !== $local_text && '' === trim( $local_text ) ) {
            $local_text = '';
        }
        if ( null !== $local_text && '' !== $local_text ) {
            $remainder = preg_replace( '/\{\{\s*[a-z0-9_]+\s*\}\}/i', '', $local_text );
            if ( null === $remainder || str_contains( $remainder, '{' ) || str_contains( $remainder, '}' ) ) {
                throw new SmsTemplateException( 'CLINIC_SMS_TEMPLATE_INVALID', 'ساختار متغیرهای الگو معتبر نیست.' );
            }
            $names = SmsTemplateRenderer::findVariables( $local_text );
            if ( array_diff( $names, $info['variables'] ) ) {
                throw new SmsTemplateException( 'CLINIC_SMS_UNKNOWN_VARIABLE', 'متغیر الگو مجاز نیست.' );
            }
            if ( array_diff( $info['required'], $names ) ) {
                throw new SmsTemplateException( 'CLINIC_SMS_MISSING_VARIABLE', 'متغیر ضروری در متن الگو وجود ندارد.' );
            }
            $probe = array_fill_keys( $info['variables'], 'نمونه' );
            SmsTemplateRenderer::render( $local_text, $probe, $info['variables'], $info['required'] );
        }
        $templateId = trim($templateId);
        if (mb_strlen($templateId) > 80) {
            throw new SmsTemplateException('CLINIC_SMS_TEMPLATE_INVALID', 'Template ID بسیار طولانی است');
        }

        $provider = $this->activeProvider($settings);
        $supportsTemplate = $provider !== null && !empty($provider->capabilities()['template']);
        if ($templateId !== '' && !$supportsTemplate) {
            throw new SmsTemplateException('CLINIC_SMS_TEMPLATE_NOT_SUPPORTED', 'Provider فعلی از Template/Pattern پشتیبانی نمی‌کند');
        }

        // Read-modify-write of the whole template map: merge against a
        // verified snapshot so a transient read failure cannot drop the
        // other events' templates.
        $settings->require_verified_snapshot();
        $stored = (array) $settings->get('sms.templates', []);
        $previous         = (array) ( $stored[ $event ] ?? [] );
        $default_enabled  = ! in_array( $event, SmsEvents::DEFAULT_DISABLED, true );
        $stored[ $event ] = [ 'template_id' => $templateId, 'updated_at' => gmdate( 'c' ), 'enabled' => $enabled ?? $default_enabled, 'local_text' => $local_text ?? (string) ( $previous['local_text'] ?? '' ) ]; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established provider pattern local.
        $settings->set('sms.templates', $stored, $userId);

        $this->auditSms('SMS_TEMPLATE_CHANGED', $userId, ['event' => $event, 'has_template' => $templateId !== '']);

        return ['ok' => true];
    }

    /**
     * Log عملیاتی (الزام §22) — موبایل Mask، بدون Secret/OTP خام، با Pagination.
     *
     * لاگ پیامک — C6‑F (Class A repair): لاگ **Clinic‑owned** است و predicate
     * tenant داخل خودِ SQL می‌نشیند (نه post‑filter در PHP پس از بارگذاری همهٔ
     * ردیف‌ها)؛ هم COUNT و هم SELECT با `clinic_id = %d` فیلتر می‌شوند.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function logs( int $clinicId, ?string $status, int $page, int $perPage, ?int $own_clinician_id = null ): array // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameters
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $table = $this->db->table('cpms_sms_messages');

        $where = ' WHERE clinic_id = %d';
        $params = [$clinicId];
        if ($status !== null && $status !== '' && SmsMessageStatus::isValid($status)) {
            $where .= ' AND status = %s';
            $params[] = $status;
        }
		if ( null !== $own_clinician_id ) {
			// A limited doctor reads rows sent to their own patients' numbers alone.
			list( $own_sql, $own_params ) = App::doctor_patient_scope()->patient_condition( $own_clinician_id, $clinicId, 'p.id' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameters
			$where                       .= ' AND recipient IN (SELECT p.mobile FROM ' . $this->db->table( 'cpms_patients' ) . ' p WHERE p.clinic_id = %d AND ' . $own_sql . ')';
			$params                       = array_merge( $params, array( $clinicId ), $own_params ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameters
		}

        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM {$table} {$where}", $params);
        $rows = $this->db->fetchAll(
            "SELECT id, event, recipient, message, provider, status, attempts, provider_msg_id, failure_code, created_at
             FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        );

        $items = [];
        foreach ($rows as $r) {
            $item = [
                'id' => (int) $r['id'],
                'event' => (string) $r['event'],
                'message' => mb_substr((string) $r['message'], 0, 120),
                'provider' => (string) ($r['provider'] ?? ''),
                'status' => (string) $r['status'],
                'attempts' => (int) $r['attempts'],
                'provider_msg_id' => $r['provider_msg_id'],
                'failure_code' => $r['failure_code'],
                'created_at' => (string) $r['created_at'],
            ];
            // Archive (v1.1): the recipient is shown in full. The masking helper stays
            // in place for audit surfaces; this list is the clinic's own outbox.
            $item['recipient'] = (string) $r['recipient'];
            $items[]           = $item;
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * اعتبار حساب (الزام §23) — Optional.
     *
     * @return array{balance: int|string, currency: string}|null
     */
    public function balance(): ?array
    {
        $settings = $this->currentSettings();
        $provider = $this->activeProvider($settings);
        if ($provider === null || empty($provider->capabilities()['balance'])) {
            return null;
        }

        return $provider->fetchBalance($this->plaintextCredentials($settings));
    }

    /**
     * خطوط فعال (الزام §7) — Optional.
     *
     * @return list<array{sender: string, label: string}>|null
     */
    public function senders(): ?array
    {
        $settings = $this->currentSettings();
        $provider = $this->activeProvider($settings);
        if ($provider === null || empty($provider->capabilities()['sender_list'])) {
            return null;
        }

        return $provider->fetchSenders($this->plaintextCredentials($settings));
    }

    // =========================================================
    // زیرساخت‌ها
    // =========================================================

    /**
     * Provider فعالِ **یک Clinic مشخص** — نه Provider فعالِ process.
     */
    private function activeProvider(Settings $settings): ?SmsProviderInterface
    {
        $id = (string) $settings->get('sms.provider', '');

        return $this->providers->get($id === '' ? 'log' : $id);
    }

    /**
     * @return array{method: string, fields: array<string, array{sealed: array<string, string>, last4: string}>}
     */
    private function storedAuth(Settings $settings): array
    {
        $raw = (array) $settings->get('sms.auth', []);
        $fields = [];
        foreach ((array) ($raw['fields'] ?? []) as $field => $sealed) {
            if (is_array($sealed) && isset($sealed['sealed']) && is_array($sealed['sealed'])) {
                $fields[(string) $field] = [
                    'sealed' => (array) $sealed['sealed'],
                    'last4' => (string) ($sealed['last4'] ?? ''),
                ];
            }
        }

        return ['method' => (string) ($raw['method'] ?? ''), 'fields' => $fields];
    }

    /**
     * Credentials به‌صورت plain — فقط در لحظه Call به Provider (هرگز در Log/Response/Audit).
     *
     * Phase 2 (§5-D-2): کلیدِ Vault **سطحِ نصب** است، پس رمزگشاییِ credentialِ
     * Clinicِ اشتباه بی‌صدا موفق می‌شود. سدِ ایزولاسیون، **همین پارامترِ
     * `$settings`** است: caller باید Clinicِ اعتبارسنجی‌شدهٔ همان عملیات را
     * داده باشد. هیچ مسیرِ رمزگشاییِ «پیش‌فرض» یا بدونِ Clinic وجود ندارد.
     *
     * @return array<string, string>
     */
    private function plaintextCredentials(Settings $settings): array
    {
        $stored = $this->storedAuth($settings);
        $out = [];
        foreach ($stored['fields'] as $field => $data) {
            $plain = $this->vault->decrypt($data['sealed']);
            if ($plain !== null) {
                $out[$field] = $plain;
            }
        }

        return $out;
    }

    /**
     * ترکیب Credentials ذخیره‌شده + مقادیر ورودی (تست‌ها) — ورودی خالی = حفظ ذخیره.
     *
     * @param array<string, mixed> $inputFields
     * @return array<string, string>
     */
    private function mergedCredentials(SmsProviderInterface $provider, array $inputFields, Settings $settings): array
    {
        $stored = $this->plaintextCredentials($settings);
        foreach ($provider->authFields() as $field => $spec) {
            $input = (string) ($inputFields[$field] ?? '');
            if ($input !== '') {
                $stored[$field] = $input;
            }
        }

        return $stored;
    }

    /**
     * @return list<string>
     */
    private function fieldsForMethod(SmsProviderInterface $provider, string $method): array
    {
        $all = array_keys($provider->authFields());
        if ($method === '' || $provider->authMethods() === []) {
            return [];
        }

        return match ($method) {
            'api_key' => array_values(array_intersect($all, ['api_key'])),
            'bearer' => array_values(array_intersect($all, ['bearer_token'])),
            'username_password' => array_values(array_intersect($all, ['username', 'password'])),
            default => [],
        };
    }

    private function credentialsComplete(?SmsProviderInterface $provider, string $method, array $storedFields): bool
    {
        if ($provider === null) {
            return false;
        }
        $needed = $this->fieldsForMethod($provider, $method);
        if ($needed === []) {
            return true; // بدون نیاز به اعتبار (log)
        }
        foreach ($needed as $field) {
            if (!in_array($field, $storedFields, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return bool
     */
    private function event_enabled( Settings $settings, string $event ): bool {
        if ( SmsEvents::OTP === $event ) {
            return true;
        }
        try {
            $settings->require_verified_snapshot();
        } catch ( \RuntimeException ) {
            throw new SmsTemplateException( 'CLINIC_SMS_SETTINGS_UNAVAILABLE', 'تنظیمات پیامک موقتاً در دسترس نیست.' );
        }
        $map = (array) $settings->get( 'sms.templates', [] );
        if ( ! array_key_exists( 'enabled', (array) ( $map[ $event ] ?? [] ) ) ) {
            return ! in_array( $event, SmsEvents::DEFAULT_DISABLED, true );
        }

        return (bool) $map[ $event ]['enabled'];
    }

    private function event_text( Settings $settings, string $event, string $default_text ): string {
        $map  = (array) $settings->get( 'sms.templates', [] );
        $text = (string) ( $map[ $event ]['local_text'] ?? '' );
        return '' !== trim( $text ) ? $text : $default_text;
    }

    public function save_sending_window( string $start, string $end, int $user_id, ?int $lead_hours = null ): array {
        if ( $this->settings_write_blocked() ) {
            throw new SmsTemplateException( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ تغییر را نمی‌دهد.' );
        }
        if ( 1 !== preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start ) || 1 !== preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end ) || $start === $end ) {
            throw new SmsTemplateException( 'CLINIC_SMS_WINDOW_INVALID', 'بازهٔ ارسال باید دو ساعت متفاوت با قالب HH:MM باشد.' );
        }
        if ( null !== $lead_hours && ( $lead_hours < 1 || $lead_hours > 168 ) ) {
            throw new SmsTemplateException( 'CLINIC_SMS_LEAD_INVALID', 'فاصله باید عدد صحیح بین ۱ و ۱۶۸ ساعت باشد.' );
        }
        $values = [ 'notif.quiet_hours_start' => $start, 'notif.quiet_hours_end' => $end ];
        if ( null !== $lead_hours ) {
            $values['appt.reminder_before_hours'] = $lead_hours;
        }
        $this->currentSettings()->set_many( $values, $user_id );
        return [ 'ok' => true ];
    }

    public function send_to_patient( int $patient_id, string $message, int $user_id ): array {
        if ( $this->settings_write_blocked() ) {
            throw new SmsTemplateException( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ ارسال را نمی‌دهد.' );
        }
        $settings = $this->currentSettings();
        $patient  = $this->db->fetchRow( 'SELECT id, mobile FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d AND status = %s', [ $patient_id, $settings->clinicId(), 'active' ] );
        if ( null === $patient || ! \ClinicCore\Bootstrap\App::doctor_patient_scope()->allows_patient( $user_id, $settings->clinicId(), $patient_id ) ) {
            throw new SmsTemplateException( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد.' );
        }
        $message = trim( $message );
        if ( '' === $message || mb_strlen( $message ) > 350 ) {
            throw new SmsTemplateException( 'CLINIC_SMS_MESSAGE_INVALID', 'متن باید ۱ تا ۳۵۰ نویسه باشد.' );
        }
        if ( null === MobileValidator::normalize( (string) $patient['mobile'] ) ) {
            throw new SmsTemplateException( 'CLINIC_MOBILE_INVALID', 'شمارهٔ بیمار معتبر نیست.' );
        }
        $membership  = \ClinicCore\Bootstrap\App::membership_service()->active_membership_for( $settings->clinicId(), $user_id );
        $meta        = [ 'patient_id' => $patient_id, 'event' => self::EVENT_MANUAL, 'text_length' => mb_strlen( $message ), 'status' => 'pending' ];
        $audit_actor = [ 'wp_user_id' => $user_id, 'role' => (string) ( $membership['role_key'] ?? 'unknown' ) ];
        try {
            $this->audit->log( 'SMS_PATIENT_SEND_INTENT', $audit_actor, 'sms_settings', null, $patient_id, null, null, $meta, $settings->clinicId() );
        } catch ( \Throwable ) {
            throw new SmsTemplateException( 'CLINIC_SMS_DELIVERY_FAILED', 'ارسال پیامک انجام نشد.' );
        }
        try {
            $result = $this->sendEvent( $settings->clinicId(), self::EVENT_MANUAL, (string) $patient['mobile'], [], inline: true, overrideText: $message );
        } catch ( SmsTemplateException $error ) {
            if ( 'CLINIC_SMS_SETTINGS_UNAVAILABLE' === $error->apiCode() ) {
                throw $error;
            }
            $result = [ 'status' => SmsMessageStatus::FAILED ];
        } catch ( \Throwable ) {
            $result = [ 'status' => SmsMessageStatus::FAILED ];
        }
        $meta['status'] = $result['status'];
        try {
            $this->audit->log( 'SMS_PATIENT_SENT', $audit_actor, 'sms_settings', null, $patient_id, null, null, $meta, $settings->clinicId() );
        } catch ( \Throwable ) {
            // The durable intent remains; a delivered request keeps its delivery response.
            $this->op->warning( 'sms.manual_outcome_audit_failed', [ 'patient_id' => $patient_id ] );
        }
        if ( SmsMessageStatus::SENT !== $result['status'] ) {
            throw new SmsTemplateException( 'CLINIC_SMS_DELIVERY_FAILED', 'ارسال پیامک انجام نشد.' );
        }
        return [ 'ok' => true, 'status' => SmsMessageStatus::SENT ];
    }

    private function templateConfig(Settings $settings, string $event): array
    {
        $stored = (array) $settings->get('sms.templates', []);

        return ['template_id' => (string) ($stored[$event]['template_id'] ?? '')];
    }

    /**
     * اعتبارسنجی Template قبل از فعال شدن (الزام §15).
     *
     * @return array{ok: bool, message: string}
     */
    private function validateTemplate(Settings $settings, string $templateId, bool $providerSupportsTemplate): array
    {
        if ($templateId === '') {
            return ['ok' => true, 'message' => 'متن پیش‌فرض داخلی استفاده می‌شود.'];
        }
        if (!$providerSupportsTemplate) {
            return ['ok' => false, 'message' => 'Provider فعلی از Template/Pattern پشتیبانی نمی‌کند.'];
        }
        if ($this->activeProvider($settings) === null) {
            return ['ok' => false, 'message' => 'Provider تنظیم نشده است.'];
        }

        return ['ok' => true, 'message' => 'Template در پنل Provider مرجع است.'];
    }

    /**
     * @param array<string, mixed> $in
     *
     * @throws SmsTemplateException
     */
    private function prepare_generic_config( array $in ): array {
        $current = (array) $this->currentSettings()->get( 'sms.generic', [] );
        $next = $current;

        if (isset($in['endpoint'])) {
            $endpoint = trim((string) $in['endpoint']);
            if ($endpoint !== '') {
                SsrfGuard::assertSafe($endpoint);
            }
            $next['endpoint'] = $endpoint;
        }
        if (isset($in['http_method'])) {
            $m = strtoupper((string) $in['http_method']);
            if (!in_array($m, ['GET', 'POST'], true)) {
                throw new SmsTemplateException('CLINIC_SMS_MAPPING_INVALID', 'HTTP Method فقط GET یا POST مجاز است');
            }
            $next['http_method'] = $m;
        }
        if (isset($in['auth_header'])) {
            $next['auth_header'] = trim((string) $in['auth_header']);
        }
        if (isset($in['auth_format'])) {
            $format = (string) $in['auth_format'];
            if (!str_contains($format, '{key}')) {
                throw new SmsTemplateException('CLINIC_SMS_MAPPING_INVALID', 'auth_format باید حاوی {key} باشد');
            }
            $next['auth_format'] = $format;
        }
        if (isset($in['request_json'])) {
            $template = (string) $in['request_json'];
            if (preg_match('/<\?|eval\s*\(|function\s*\(/i', $template)) {
                throw new SmsTemplateException('CLINIC_SMS_MAPPING_INVALID', 'Request Mapping بدون Code — محتوای ارسالی مجاز نیست');
            }
            $next['request_json'] = $template;
        }
        if (isset($in['response']) && is_array($in['response'])) {
            $response = (array) ($current['response'] ?? []);
            foreach (['success_field', 'id_field', 'error_field', 'status_field'] as $k) {
                if (isset($in['response'][$k])) {
                    $response[$k] = trim((string) $in['response'][$k]);
                }
            }
            if (isset($in['response']['success_values'])) {
                $values = array_map('strval', (array) $in['response']['success_values']);
                $response['success_values'] = array_values(array_filter($values, static fn (string $v): bool => $v !== ''));
            }
            $next['response'] = $response;
        }

        return $next;
    }

    private function safe_connection_error( SmsSendException $ex ): string {
        return match ( $ex->apiCode() ) {
            'CLINIC_SSRF_BLOCKED' => 'اتصال به آدرس داخلی/خصوصی مجاز نیست (SSRF)',
            'CLINIC_SMS_ENDPOINT_INVALID' => 'نشانی پنل پیامک معتبر نیست',
            'CLINIC_SMS_ENDPOINT_UNRESOLVABLE' => 'نشانی پنل پیامک قابل شناسایی نیست',
            default => 'تست اتصال پیامک ناموفق بود. تنظیمات اتصال را بررسی کنید.',
        };
    }

    private function sanitizeSender(string $sender): string
    {
        $sender = trim($sender);
        if (mb_strlen($sender) > 20) {
            return '';
        }

        return preg_match('/^[0-9+A-Za-z.\-]*$/', $sender) === 1 ? $sender : '';
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function updateMessage(int $id, array $fields): void
    {
        $sets = [];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, self::UPDATE_COLUMNS, true)) {
                continue; // Whitelist — فقط ستون‌های شناخته‌شده
            }
            $sets[] = "`{$column}` = %s";
            $params[] = $value;
        }
        if ($sets === []) {
            return;
        }
        $params[] = $this->db->nowUtcSql();
        $params[] = $id;

        $this->db->query(
            'UPDATE ' . $this->db->table('cpms_sms_messages') .
            ' SET ' . implode(', ', $sets) . ", updated_at = %s WHERE id = %d",
            $params
        );
    }

    /**
     * Mask NID-shaped digit runs in SMS variables before they are persisted.
     * @param array<string, string> $vars
     * @return array<string, string>
     */
    private function redact_vars( array $vars ): array {
        $safe = [];
        foreach ( $vars as $key => $value ) {
            $safe[ NationalIdValidator::redact_digits( (string) $key ) ] = NationalIdValidator::redact_digits( (string) $value );
        }

        return $safe;
    }

    /**
     * @param mixed $varsJson
     * @return array<string, string>
     */
    private function templateVariables($varsJson): array
    {
        if (!is_string($varsJson) || $varsJson === '') {
            return [];
        }
        $decoded = json_decode($varsJson, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_map('strval', $decoded);
    }

    /**
     * Whether this dispatch still holds the live OTP code in process memory.
     *
     * The code is never at rest (masked message, NULL vars_json), so only the
     * immediate inline dispatch can satisfy this. A queued/re-driven OTP after
     * the request ended fails the dispatch guard instead of being sent masked.
     *
     * @param array<string, string>|null $live_vars
     */
    private function has_live_otp_code( ?array $live_vars ): bool {
        return is_array( $live_vars )
            && isset( $live_vars['otp_code'] )
            && is_string( $live_vars['otp_code'] )
            && trim( $live_vars['otp_code'] ) !== '';
    }

    /**
     * Render the real OTP message text for an in-memory plain-text dispatch.
     *
     * The rendered string exists only for the provider call in this request;
     * it is never written back to cpms_sms_messages/vars_json and never logged.
     * The fail-closed dispatch guard guarantees the live code is present, so
     * the renderer's required-variable check cannot trip on this path.
     *
     * @param array<string, string> $live_vars
     */
    private function render_live_otp_text( array $live_vars, Settings $settings ): string {
        $info = SmsEvents::info( SmsEvents::OTP );
        if ( $info === null ) {
            // The OTP event is a compile-time registry constant; its absence is
            // a configuration defect and must fail closed rather than send a mask.
            throw new SmsSendException( 'OTP event is not registered', false, self::OTP_NO_RETRY_CODE );
        }

        return SmsTemplateRenderer::render(
            $this->event_text( $settings, SmsEvents::OTP, $info['default_text'] ),
            $live_vars,
            $info['variables'],
            $info['required']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchMessage(int $id): array
    {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_sms_messages') . ' WHERE id = %d',
            [$id]
        );

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function auditSms(string $action, int $userId, array $meta): void
    {
        $this->audit->log(
            $action,
            ['wp_user_id' => $userId, 'role' => 'admin'],
            'sms_settings',
            null,
            null,
            null,
            null,
            $meta
        );
    }
}
