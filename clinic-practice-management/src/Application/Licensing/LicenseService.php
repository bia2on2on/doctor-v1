<?php

declare(strict_types=1);

namespace ClinicCore\Application\Licensing;

use ClinicCore\Domain\Licensing\EntitlementRegistry;
use ClinicCore\Domain\Licensing\LicenseDomain;
use ClinicCore\Domain\Licensing\LicensePolicy;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Domain\Licensing\LicenseStateMachine;
use ClinicCore\Domain\Licensing\LicenseStateProvider;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Infrastructure\Licensing\LicenseGatewayException;
use ClinicCore\Infrastructure\Licensing\VendorGateway;
use ClinicCore\Infrastructure\Repository\LicenseRepository;
use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * سرویس لایسنس (F10 / ADR-0023) — وضعیت محلیِ امضاشده + همگام‌سازی با
 * سرویس فروشنده (فقط از Job refresh؛ هرگز در مسیر درخواست).
 *
 * Provider پیاده‌سازی LicenseStateProvider برای SignedLicenseGate.
 * هیچ PHI وارد payloadها/جدول لایسنس نمی‌شود (ADR-0028).
 */
final class LicenseService implements LicenseStateProvider
{
    private const PRODUCT = 'cpms';

    /**
     * Phase 16 Slice 2 — علتِ محدودکنندهٔ «عدم‌تطابقِ دامنهٔ امضاشده».
     *
     * دامنه هویتِ مجوز نیست و جای install_id را نمی‌گیرد؛ فقط یک قیدِ
     * فعال‌سازیِ امضاشده است. علت عمداً محدود/مشخص است تا Gate آن را
     * مسدودکننده بداند (فقط `expired` استثنای Phase 16 Slice 1 را دارد).
     */
    private const REASON_BINDING_MISMATCH = 'binding_mismatch';

    /**
     * علتِ «انقضای عادی تجاری» — همان استثنای Phase 16 Slice 1 در
     * `SignedLicenseGate::assert()`. برای اینکه قیدِ دامنه از آن استثنا عبور
     * نکند، این‌جا صریحاً شناخته می‌شود (تطبیقِ دقیق، بدون prefix/contains).
     */
    private const REASON_ORDINARY_EXPIRATION = 'expired';

    public function __construct(
        private readonly LicenseRepository $repo,
        private readonly VendorGateway $gateway,
        private readonly CpmsDb $db,
        private readonly LicensePolicy $policy = new LicensePolicy()
    ) {
    }

    public function installId(): string
    {
        return $this->repo->installId();
    }

    // ================= LicenseStateProvider =================

    public function currentState(): array
    {
        // حالت توسعه/تست — فقط مکانیسم صریحِ مستند (ثابت CPMS_DEV_MODE یا
        // فیلتر cpms_license_dev_mode). هرگز تشخیص خودکارِ محیط/دامنه/localhost.
        if (self::devModeEnabled()) {
            return [
                'status' => LicenseStatus::DEVELOPMENT,
                'reason' => 'dev_mode',
                'expires_at' => null,
                'needs_renewal' => false,
            ];
        }

        $row = $this->stateRowSafe();
        if ($row !== null) {
            $payload = $this->decodePayload((string) ($row['payload_json'] ?? ''));
            $verdict = ($row['last_refresh_error'] === null || $row['last_refresh_error'] === '')
                ? LicenseStateMachine::VERIFIED
                : LicenseStateMachine::UNREACHABLE;

            $out = LicenseStateMachine::compute($payload, $verdict, time(), $this->policy);
            $out = $this->applyDomainBinding( $out, $payload );

            return [
                'status' => $out['status'],
                'reason' => $out['reason'],
                'expires_at' => $out['expires_at'],
                'needs_renewal' => $out['needs_renewal'],
            ];
        }

        // بدون سند معتبر → وضعیتِ پنجرهٔ فعال‌سازی (تصمیم کارفرما):
        //   fresh (نصب تازه، ۷ روز) → ACTIVATION_PENDING → RESTRICTED
        //   migration (pre-F10، ۳۰ روز) → ACTIVATION_GRACE → RESTRICTED
        // هرگز UNREACHABLE نیست — «قطع شبکه با داشتن سند» جای خودش است.
        return $this->activationWindowState(time());
    }

    /**
     * @return array{status:string, reason:string, expires_at:int|null, needs_renewal:bool, renewal_in_sec:int|null}
     */
    private function activationWindowState(int $now): array
    {
        try {
            $win = $this->repo->activationWindow();
        } catch (\Throwable) {
            $win = null; // قبل از Migration / جدول ناقص — دفاعی
        }
        $startedAt = null;
        $type = 'fresh';
        if (is_array($win) && isset($win['activation_window_started_at']) && $win['activation_window_started_at'] !== null) {
            $ts = strtotime((string) $win['activation_window_started_at']);
            if ($ts !== false) {
                $startedAt = $ts;
            }
        }
        if (is_array($win) && ($win['activation_window_type'] ?? '') === 'migration') {
            $type = 'migration';
        }

        return LicenseStateMachine::computeActivationWindow($startedAt, $type, $now, $this->policy);
    }

    /**
     * حالت توسعه/تست صریح — ثابت `CPMS_DEV_MODE` (wp-config.php) یا
     * فیلتر `cpms_license_dev_mode`. هیچ تشخیص خودکار محیط/دامنه وجود ندارد
     * و هیچ unlock مخفی/جهانی در package نیست (ADR-0023؛ مستند).
     */
    public static function devModeEnabled(): bool
    {
        $declared = defined('CPMS_DEV_MODE') && CPMS_DEV_MODE;
        if (function_exists('apply_filters')) {
            return (bool) apply_filters('cpms_license_dev_mode', $declared);
        }

        return $declared;
    }

    /**
     * آیا یک سند مجوزِ امضاشده در همین نصب ذخیره شده است؟
     *
     * فقط وجود ردیف وضعیت را می‌خواند (بدونِ ساخت install id، بدونِ I/O) تا
     * گیت‌های Feature بتوانند «بدونِ سند» را از «سندِ بدونِ کلید» جدا کنند.
     */
    public function has_signed_document(): bool {
        return null !== $this->stateRowSafe();
    }

    public function entitlements(): EntitlementRegistry
    {
        $row = $this->stateRowSafe();
        if ($row === null) {
            return new EntitlementRegistry();
        }
        $payload = $this->decodePayload((string) ($row['payload_json'] ?? ''));
        $raw = isset($payload['entitlements']) && is_array($payload['entitlements'])
            ? $payload['entitlements']
            : null;

        return new EntitlementRegistry($raw);
    }

    /**
     * Phase 16 Slice 6B — مرزِ امضاشدهٔ «حقوقِ نسخه» از همان payloadِ تأییدشدهٔ
     * ذخیره‌شده (بدونِ ستون/جدول/ابردادهٔ تازه).
     *
     * فقط عددِ صحیحِ مثبتِ v2 مرز است؛ غیبت/legacy/نامعتبر = null (بدون‌مرز) و
     * صفحهٔ به‌روزرسانی رفتارِ فعلی را نگه می‌دارد. هیچ ساعتِ محلی در این تصمیم
     * دخالت ندارد و مقدار هرگز به سرویس مرکزی/درخواست‌ها برنمی‌گردد.
     */
    public function update_rights_until(): ?int {
        $row = $this->stateRowSafe();
        if ( $row === null ) {
            return null;
        }
        $payload = $this->decodePayload( (string) ( $row['payload_json'] ?? '' ) );
        if ( $payload === null ) {
            return null;
        }
        $claim = $payload['update_rights_until'] ?? null;

        return is_int( $claim ) && $claim > 0 ? $claim : null;
    }

    /**
     * وضعیت کامل برای UI/Health (بدون کلید حساس).
     *
     * @return array<string, mixed>
     */
    public function statusMeta(): array
    {
        $row = $this->stateRowSafe();
        $state = $this->currentState();
        $install = $this->installId();
        $winType = null;
        try {
            $win = $this->repo->activationWindow();
            if (is_array($win)) {
                $winType = ($win['activation_window_type'] ?? '') === 'migration' ? 'migration' : 'fresh';
            }
        } catch (\Throwable) {
            $winType = null;
        }

        return [
            'configured' => $row !== null,
            'install_id' => $install,
            'install_id_masked' => substr($install, 0, 8) . '…',
            'license_id' => $row !== null ? (string) ($row['license_id'] ?? '') : '',
            'status' => $state['status'],
            'reason' => $state['reason'],
            'expires_at' => $state['expires_at'],
            'needs_renewal' => $state['needs_renewal'],
            'activation_window_type' => $winType,
            'verified_at' => $row !== null ? (string) ($row['verified_at'] ?? '') : null,
            'last_refresh_attempt_at' => $row !== null ? (string) ($row['last_refresh_attempt_at'] ?? '') : null,
            'last_refresh_error' => $row !== null ? (string) ($row['last_refresh_error'] ?? '') : null,
            'refresh_fail_count' => $row !== null ? (int) ($row['refresh_fail_count'] ?? 0) : 0,
            'gateway_configured' => $this->gateway->isConfigured(),
            'signature_available' => LicenseSignature::available(),
        ];
    }

    // ================= Activation / Refresh =================

    /**
     * فعال‌سازی از سرویس فروشنده با license key.
     */
    public function activateWithKey(string $licenseKey): array
    {
        if (!$this->gateway->isConfigured()) {
            throw new LicenseGatewayException('License server not configured', false, 'CLINIC_LICENSE_NOT_CONFIGURED');
        }
        $doc = $this->gateway->activate([
            'install_id' => $this->installId(),
            'environment' => $this->environment(),
            'license_key' => $licenseKey,
            'version' => defined('CPMS_VERSION') ? CPMS_VERSION : 'dev',
            'wp_version' => function_exists('get_bloginfo') ? (string) get_bloginfo('version') : '',
            'php_version' => PHP_VERSION,
            'domain' => $this->domain(),
        ]);
        $this->verifyAndStore($doc['payload'], $doc['signature_b64']);

        return $this->statusMeta();
    }

    /**
     * فعال‌سازی دستی/آفلاین با فایل سند امضاشده (بدون نیاز به سرور).
     */
    public function activateWithDocument(
        string $payload_json,
        string $signature_b64
    ): array {
        $payload = $this->decodeDocument( $payload_json );
        $this->verifyAndStore( $payload, $signature_b64 );

        return $this->statusMeta();
    }

    /**
     * درجِ سند چسبانده‌شده در صفحهٔ «CPMS (سیستم)» با نگهبانِ ضدِ عقب‌گرد.
     *
     * ترتیبِ قطعی (تصمیم‌های مالک LICENSE-RENEW-1 — D2/D3):
     *   ۱) سندِ ورودی با همان اعتبارسنجیِ موجود و همان بررسیِ امضای Ed25519
     *      پذیرفته می‌شود؛
     *   ۲) تنها پس از آن سندِ ذخیره‌شده خوانده و با همان بررسی (محصول،
     *      install_id، امضا در برابر حلقهٔ کلیدِ مورداعتماد) دوباره تأیید می‌شود؛
     *   ۳) اگر سندِ ذخیره‌شده معتبر باشد و هر دو تاریخِ صدور مثبت باشند و
     *      تاریخِ صدورِ سندِ تازه کمتر باشد → با کدِ اختصاصی رد می‌شود و هیچ
     *      نوشتنی انجام نمی‌شود؛
     *   ۴) اگر سندِ ذخیره‌شده موجود نباشد، یا دوباره تأیید نشود، یا
     *      issued_at آن مثبت نباشد → مقایسه انجام نمی‌شود و سندِ تازه ذخیره
     *      می‌شود (مقایسه هرگز بر دادهٔ تأییدنشده انجام نمی‌شود)؛
     *   ۵) اگر سندِ ذخیره‌شده تأییدشده با issued_at مثبت باشد و issued_at سندِ
     *      تازه غایب/غیرمثبت باشد → همان کدِ رد؛
     *   ۶) issued_at برابر پذیرفته می‌شود (اعمال مجددِ همان سند بی‌خطر است و
     *      همان ردیفِ تک را در جای خود به‌روز می‌کند — D4).
     *
     * فقط مسیرِ چسباندنِ دستی از این متد می‌گذرد؛ مسیرهای فعال‌سازیِ سرور و
     * refresh رفتارِ پیشینِ خود را نگه می‌دارند.
     */
    public function activateWithPastedDocument(
        string $payload_json,
        string $signature_b64
    ): array {
        $payload = $this->decodeDocument( $payload_json );

        // ۱) سندِ ورودی: اعتبارسنجی + امضا (پیش از هر خواندنِ سندِ جاری).
        $this->assert_document_acceptable( $payload, $signature_b64 );

        // ۲) سندِ جاری: فقط اگر خودش با همان بررسی تأیید شود مبنای مقایسه است.
        $current_issued_at = $this->verified_stored_issued_at();
        if ( $current_issued_at !== null ) {
            $incoming_issued_at = isset( $payload['issued_at'] ) ? (int) $payload['issued_at'] : 0;
            // ۵) سندِ تازه بدونِ تاریخِ صدورِ مثبت در برابر سندِ تأییدشدهٔ مورّخ.
            if ( $incoming_issued_at <= 0 || $incoming_issued_at < $current_issued_at ) {
                throw new LicenseGatewayException(
                    'Pasted license document is older than the stored one',
                    false,
                    'CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT',
                    [ 'stored_issued_at' => $current_issued_at ]
                );
            }
        }

        // ۳/۴/۶) تنها نقطهٔ نوشتن؛ رد شدن‌ها هرگز به این‌جا نمی‌رسند.
        $this->repo->saveVerified( $payload, $signature_b64, (string) ( $payload['license_id'] ?? '' ) );

        return $this->statusMeta();
    }

    /**
     * درجِ سند چسبانده‌شده در صفحهٔ «CPMS (سیستم)» با نگهبانِ ضدِ عقب‌گرد.
     *
     * ترتیبِ قطعی (تصمیم‌های مالک LICENSE-RENEW-1 — D2/D3):
     *   ۱) سندِ ورودی با همان اعتبارسنجیِ موجود و همان بررسیِ امضای Ed25519
     *      پذیرفته می‌شود؛
     *   ۲) تنها پس از آن سندِ ذخیره‌شده خوانده و با همان بررسی (محصول،
     *      install_id، امضا در برابر حلقهٔ کلیدِ مورداعتماد) دوباره تأیید می‌شود؛
     *   ۳) اگر سندِ ذخیره‌شده معتبر باشد و هر دو تاریخِ صدور مثبت باشند و
     *      تاریخِ صدورِ سندِ تازه کمتر باشد → با کدِ اختصاصی رد می‌شود و هیچ
     *      نوشتنی انجام نمی‌شود؛
     *   ۴) اگر سندِ ذخیره‌شده موجود نباشد، یا دوباره تأیید نشود، یا
     *      issued_at آن مثبت نباشد → مقایسه انجام نمی‌شود و سندِ تازه ذخیره
     *      می‌شود (مقایسه هرگز بر دادهٔ تأییدنشده انجام نمی‌شود)؛
     *   ۵) اگر سندِ ذخیره‌شده تأییدشده با issued_at مثبت باشد و issued_at سندِ
     *      تازه غایب/غیرمثبت باشد → همان کدِ رد؛
     *   ۶) issued_at برابر پذیرفته می‌شود (اعمال مجددِ همان سند بی‌خطر است و
     *      همان ردیفِ تک را در جای خود به‌روز می‌کند — D4).
     *
     * فقط مسیرِ چسباندنِ دستی از این متد می‌گذرد؛ مسیرهای فعال‌سازیِ سرور و
     * refresh رفتارِ پیشینِ خود را نگه می‌دارند.
     */
    public function activateWithPastedDocument(string $payloadJson, string $signatureB64): array
    {
        $payload = $this->decodeDocument($payloadJson);

        // ۱) سندِ ورودی: اعتبارسنجی + امضا (پیش از هر خواندنِ سندِ جاری).
        $this->assert_document_acceptable($payload, $signatureB64);

        // ۲) سندِ جاری: فقط اگر خودش با همان بررسی تأیید شود مبنای مقایسه است.
        $currentIssuedAt = $this->verified_stored_issued_at();
        if ($currentIssuedAt !== null) {
            $incomingIssuedAt = isset($payload['issued_at']) ? (int) $payload['issued_at'] : 0;
            // ۵) سندِ تازه بدونِ تاریخِ صدورِ مثبت در برابر سندِ تأییدشدهٔ مورّخ.
            if ($incomingIssuedAt <= 0 || $incomingIssuedAt < $currentIssuedAt) {
                throw new LicenseGatewayException(
                    'Pasted license document is older than the stored one',
                    false,
                    'CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT',
                    ['stored_issued_at' => $currentIssuedAt]
                );
            }
        }

        // ۳/۴/۶) تنها نقطهٔ نوشتن؛ رد شدن‌ها هرگز به این‌جا نمی‌رسند.
        $this->repo->saveVerified($payload, $signatureB64, (string) ($payload['license_id'] ?? ''));

        return $this->statusMeta();
    }

    /**
     * Refresh (فقط Job — Backoff بیرونی).
     */
    public function refresh(): array
    {
        $row = $this->stateRowSafe();
        if ($row === null) {
            throw new LicenseGatewayException('No license to refresh — activate first', false, 'CLINIC_LICENSE_NOT_ACTIVATED');
        }
        if (!$this->gateway->isConfigured()) {
            // بدون سرور پیکربندی‌شده: manual activation است؛ refresh لازم نیست
            return $this->statusMeta();
        }
        try {
            // Phase 16 Slice 2 — دامنهٔ canonical جاری سایت در همان قراردادِ
            // موجود (ابردادهٔ مجازِ ADR-0028 §2؛ از قبل در allowlistِ
            // HttpVendorGateway) تا سندِ تازه به همین دامنه مقید بماند. آیتمِ
            // `domain` با هم‌ترازیِ دقیقِ WPCS اضافه شده است.
            $doc = $this->gateway->refresh([
                'install_id' => (string) ($row['install_id'] ?? $this->installId()),
                'license_id' => (string) ($row['license_id'] ?? ''),
                'environment' => $this->environment(),
                'version' => defined('CPMS_VERSION') ? CPMS_VERSION : 'dev',
                'domain'      => $this->domain(),
            ]);
            $this->verifyAndStore($doc['payload'], $doc['signature_b64']);

            return $this->statusMeta();
        } catch (LicenseGatewayException $e) {
            if ($e->retryable) {
                $this->repo->recordRefreshFailure($e->apiCode() . ': ' . $e->getMessage());
            } else {
                $this->repo->recordRefreshFailure($e->apiCode());
            }
            throw $e;
        }
    }

    /**
     * آیا Job refresh الان لازم است؟ (Backoff: شکست‌ها با فاصله‌ی فزاینده)
     */
    public function refreshDue(int $now = 0): bool
    {
        $now = $now > 0 ? $now : time();
        $row = $this->stateRowSafe();
        if ($row === null || !$this->gateway->isConfigured()) {
            return false;
        }
        $lastAttempt = $row['last_refresh_attempt_at'] !== null
            ? (int) strtotime((string) $row['last_refresh_attempt_at'])
            : 0;
        $fails = (int) ($row['refresh_fail_count'] ?? 0);
        // Backoff: 1h پایه × 2^min(fails,5) + jitter — سقف ~32h
        $delay = min($this->policy->renewIntervalSeconds(), 3600) * (1 << min($fails, 5));
        $state = $this->currentState();

        return $state['needs_renewal'] || ($lastAttempt > 0 && ($now - $lastAttempt) >= $delay);
    }

    // ================= Private =================

    /**
     * اعتبارسنجی ساختار + انطباق نصب + امضا، سپس ذخیره (تنها نقطه‌ی ورود doc).
     *
     * @param array<string, mixed> $payload
     */
    private function verifyAndStore(
        array $payload,
        string $signature_b64
    ): void {
        $this->assert_document_acceptable( $payload, $signature_b64 );
        $this->repo->saveVerified( $payload, $signature_b64, (string) ( $payload['license_id'] ?? '' ) );
    }

    /**
     * اعتبارسنجیِ همان مسیرِ موجود: محصول، install_id دقیق، شناسهٔ غیرخالی،
     * انقضای مثبت، ترتیبِ تاریخ‌ها (وقتی issued_at مثبت است) و امضای Ed25519.
     *
     * خالص از نظرِ ذخیره‌سازی: هیچ نوشتنی انجام نمی‌دهد، تا نگهبانِ
     * ضدِ عقب‌گرد بتواند ترتیبِ D3 را دقیق نگه دارد.
     *
     * @param array<string, mixed> $payload
     */
    private function assert_document_acceptable(
        array $payload,
        string $signature_b64
    ): void {
        if (($payload['product'] ?? '') !== self::PRODUCT) {
            throw new LicenseGatewayException('License document is not for CPMS', false, 'CLINIC_LICENSE_INVALID');
        }
        if (($payload['install_id'] ?? '') !== $this->installId()) {
            throw new LicenseGatewayException('License document install mismatch', false, 'CLINIC_LICENSE_INVALID');
        }
        $licenseId = (string) ($payload['license_id'] ?? '');
        $expiresAt = isset($payload['expires_at']) ? (int) $payload['expires_at'] : 0;
        $issuedAt = isset($payload['issued_at']) ? (int) $payload['issued_at'] : 0;
        if ($licenseId === '' || $expiresAt <= 0 || ($issuedAt > 0 && $expiresAt < $issuedAt)) {
            throw new LicenseGatewayException('License document has invalid dates', false, 'CLINIC_LICENSE_INVALID');
        }

        if ( ! LicenseSignature::verify_license_document( $payload, $signature_b64 ) ) {
            throw new LicenseGatewayException('License signature verification failed', false, 'CLINIC_LICENSE_INVALID');
        }
    }

    /**
     * تاریخِ صدورِ سندِ ذخیره‌شده — فقط وقتی خودِ سند با همان بررسی دوباره
     * تأیید شود (محصول، install_id دقیق، امضا در برابر حلقهٔ کلیدِ مورداعتماد).
     *
     * هر حالتِ دیگر (بدونِ ردیف، payload خوانا نبودن، شکستِ تأیید، issued_at
     * غیرمثبت) = null؛ یعنی «مبنای مقایسه وجود ندارد» و نگهبان مقایسه را رد
     * می‌کند — مقایسه هرگز بر اطلاعاتِ تأییدنشده انجام نمی‌شود (D3).
     */
    private function verified_stored_issued_at(): ?int
    {
        $row = $this->stateRowSafe();
        if ( null === $row ) {
            return null;
        }
        $stored_payload = $this->decodePayload( (string) ( $row['payload_json'] ?? '' ) );
        if ( null === $stored_payload ) {
            return null;
        }
        $stored_signature = (string) ( $row['signature_b64'] ?? '' );
        if ( '' === $stored_signature ) {
            return null;
        }
        try {
            $this->assert_document_acceptable( $stored_payload, $stored_signature );
        } catch ( LicenseGatewayException ) {
            return null;
        }
        $stored_issued_at = isset( $stored_payload['issued_at'] ) ? (int) $stored_payload['issued_at'] : 0;

        return $stored_issued_at > 0 ? $stored_issued_at : null;
    }

    /**
     * رمزگشاییِ متنِ سندِ چسبانده‌شده — همان قراردادِ موجود (JSON object).
     *
     * @return array<string, mixed>
     */
    private function decodeDocument( string $payload_json ): array
    {
        $payload = json_decode( $payload_json, true );
        if ( ! is_array( $payload ) ) {
            throw new LicenseGatewayException( 'Malformed license document', false, 'CLINIC_LICENSE_MALFORMED' );
        }

        return $payload;
    }

    /**
     * خواندن امن state — قبل از اجرای Migration (اولین درخواست‌ها) یا در
     * محیط‌های ناقص، جدول نبودن نباید مسیر کاری را بشکند (NOT_CONFIGURED).
     *
     * @return array<string, mixed>|null
     */
    private function stateRowSafe(): ?array
    {
        try {
            return $this->repo->state();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(string $json): ?array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function environment(): string
    {
        if (defined('WP_ENVIRONMENT_TYPE')) {
            return (string) WP_ENVIRONMENT_TYPE;
        }

        return 'production';
    }

    /**
     * دامنهٔ canonical محلی — تنها مشتقِ مجاز از `home_url()` است و با
     * استفاده از همان seamِ مشترک (`LicenseDomain`)، یکی‌بودنِ
     * canonicalizationِ سند و سایت تضمین می‌شود (lower-case + حذفِ `www.`).
     */
    private function domain(): string
    {
        if (!function_exists('home_url')) {
            return '';
        }
        $host = (string) parse_url((string) home_url(), PHP_URL_HOST);

        return LicenseDomain::canonicalize( $host );
    }

    /**
     * Phase 16 Slice 2 — قیدِ دامنهٔ امضاشده (signed domain binding).
     *
     * - سندِ بدونِ ادعای `domain` = legacy/unbound ⇒ وضعیتِ محاسبه‌شده دست‌نخورده
     *   می‌ماند (سازگاریِ عقب‌رو).
     * - ادعای حاضرِ منطبق (پس از canonicalizationِ مشترک) ⇒ دست‌نخورده.
     * - ادعای حاضرِ نامنطبق یا غیرقابلِ استفاده ⇒ RESTRICTED با علتِ محدودِ
     *   `binding_mismatch` — مگر آنکه وضعیت به‌خودیِ خود مسدودکننده‌تر باشد
     *   (SUSPENDED/REVOKED/INVALID/UNREACHABLE یا RESTRICTED با علتی جز
     *   انقضای عادیِ تجاری) که در آن صورت علتِ شدیدتر حفظ می‌شود.
     * - استثنای «انقضای عادی تجاری» (reason دقیقاً 'expired') از قیدِ دامنه
     *   عبور نمی‌کند: سندِ منقضیِ متصل به دامنهٔ دیگر مسدود می‌ماند.
     *
     * @param array{status:string, reason:string, expires_at:int|null, needs_renewal:bool} $outcome
     * @param array<string, mixed>|null $payload
     * @return array{status:string, reason:string, expires_at:int|null, needs_renewal:bool}
     */
    private function applyDomainBinding( array $outcome, ?array $payload ): array {
        if ( $payload === null || ! array_key_exists( 'domain', $payload ) ) {
            return $outcome;
        }
        $claim = LicenseDomain::canonicalize( $payload['domain'] );
        if ( $claim !== '' && $claim === $this->domain() ) {
            return $outcome;
        }
        if ( $this->isSelfBlocking( $outcome ) ) {
            return $outcome;
        }

        return [
            'status'        => LicenseStatus::RESTRICTED,
            'reason'        => self::REASON_BINDING_MISMATCH,
            'expires_at'    => $outcome['expires_at'],
            'needs_renewal' => true,
        ];
    }

    /**
     * آیا وضعیتِ محاسبه‌شده به‌خودیِ خود (بدون قیدِ دامنه) مسدودکننده است؟
     *
     * @param array{status:string, reason:string, expires_at:int|null, needs_renewal:bool} $outcome
     */
    private function isSelfBlocking( array $outcome ): bool {
        if ( LicenseStatus::allowsNewBusiness( $outcome['status'] ) ) {
            return false;
        }
        if ( $outcome['status'] === LicenseStatus::RESTRICTED && $outcome['reason'] === self::REASON_ORDINARY_EXPIRATION ) {
            return false;
        }

        return true;
    }
}
