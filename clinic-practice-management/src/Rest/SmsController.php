<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Notifications\SmsService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Sms\SmsTemplateException;
use ClinicCore\Infrastructure\Sms\SmsSendException;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Endpointهای ماژول پیامک (ADR-0025) — Settings → SMS/پیامک.
 *
 * امنیت (Phase 3 Slice 3):
 *  - Capability: cpms_sms_config (فنی) — coarse, defense in depth
 *  - Nonce (CSRF) در همه Endpointها
 *  - Clinic-scoped SMS_CONFIG via AuthorizationService (App::scope()->clinicId trusted, never payload)
 *  - Rate Limit برای Testهای ارسال‌کننده
 *  - هیچ Response حاوی Secret/Credential plaintext نیست
 */
final class SmsController extends RestBase
{
    public function __construct(private readonly SmsService $sms)
    {
    }

    public function register_routes(): void
    {
        register_rest_route(
            self::NS,
            '/sms/send-to-patient',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => fn ( WP_REST_Request $request ) => $this->send_to_patient( $request ),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->permCap( $request, RolesAndCapabilities::PATIENT_UPDATE ),
            ]
        );
        register_rest_route(
            self::NS,
            '/sms/sending-window',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => fn ( WP_REST_Request $request ) => $this->save_sending_window( $request ),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->permCap( $request, RolesAndCapabilities::SMS_CONFIG ),
            ]
        );
        register_rest_route(self::NS, '/sms/status', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => $this->status($r), 'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG)],
        ]);
        register_rest_route(self::NS, '/sms/providers', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => $this->providers($r), 'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG)],
        ]);
        register_rest_route(self::NS, '/sms/settings', [
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => $this->saveSettings($r), 'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG)],
        ]);
        register_rest_route(self::NS, '/sms/test-connection', [
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => $this->testConnection($r), 'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG)],
        ]);
        register_rest_route(self::NS, '/sms/test-send', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => $this->testSend($r),
                'permission_callback' => fn (WP_REST_Request $r)
                    => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG),
                'args' => [
                    'mobile' => ['required' => true, 'type' => 'string'],
                    'message' => ['required' => true, 'type' => 'string'],
                ],
            ],
        ]);
        register_rest_route(self::NS, '/sms/templates', [
            [
                'methods' => [WP_REST_Server::READABLE, WP_REST_Server::CREATABLE],
                'callback' => fn (WP_REST_Request $r) => $r->get_method() === 'POST' ? $this->saveTemplate($r) : $this->templates($r),
                'permission_callback' => fn (WP_REST_Request $r)
                    => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG),
            ],
        ]);
        register_rest_route(self::NS, '/sms/templates/test', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => $this->testTemplate($r),
                'permission_callback' => fn (WP_REST_Request $r)
                    => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG),
                'args' => [
                    'event' => ['required' => true, 'type' => 'string'],
                    'mobile' => ['required' => true, 'type' => 'string'],
                    'vars' => ['required' => false, 'type' => 'object', 'default' => []],
                ],
            ],
        ]);
        register_rest_route(self::NS, '/sms/logs', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $r) => $this->logs($r),
                'permission_callback' => fn (WP_REST_Request $r)
                    => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG),
            ],
        ]);
        register_rest_route(self::NS, '/sms/balance', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => $this->balance($r), 'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::SMS_CONFIG)],
        ]);
    }

    private function save_sending_window( WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $nonce = $this->requireNonce( $request );
        if ( is_wp_error( $nonce ) ) {
            return $nonce;
        }
        $access = $this->requireClinicSmsAuth( true );
        if ( is_wp_error( $access ) ) {
            return $access;
        }
        $body = $request->get_json_params();
        $body = is_array( $body ) ? $body : [];
        if ( ! is_string( $body['start'] ?? null ) || ! is_string( $body['end'] ?? null ) || ( array_key_exists( 'lead_hours', $body ) && ! is_int( $body['lead_hours'] ) ) ) {
            return $this->error( 'CLINIC_SMS_LEAD_INVALID', 400, 'ساعت‌ها و فاصلهٔ صحیح لازم است.' );
        }
        try {
            return $this->success( $this->sms->save_sending_window( (string) ( $body['start'] ?? '' ), (string) ( $body['end'] ?? '' ), $this->userId(), $body['lead_hours'] ?? null ) );
        } catch ( SmsTemplateException $error ) {
            return $this->error( $error->apiCode(), 400, $error->getMessage() );
        }
    }

    private function send_to_patient( WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $nonce = $this->requireNonce( $request );
        if ( is_wp_error( $nonce ) ) {
            return $nonce;
        }
        $access = $this->requireClinicPermission( RolesAndCapabilities::PATIENT_UPDATE );
        if ( is_wp_error( $access ) ) {
            return $access;
        }
        $rate = $this->rateLimit( $request, 'sms-patient-' . $this->userId(), 10, 3600 );
        if ( is_wp_error( $rate ) ) {
            return $rate;
        }
        $body = $request->get_json_params();
        $body = is_array( $body ) ? $body : [];
        if ( ! is_int( $body['patient_id'] ?? null ) || ! is_string( $body['message'] ?? null ) ) {
            return $this->error( 'CLINIC_VALIDATION_FAILED', 400, 'شناسهٔ بیمار و متن در بدنه لازم است.' );
        }
        try {
            return $this->success( $this->sms->send_to_patient( $body['patient_id'], $body['message'], $this->userId() ) );
        } catch ( SmsTemplateException $error ) {
            $status = 'CLINIC_NOT_FOUND' === $error->apiCode() ? 404 : 400;
            return $this->error( $error->apiCode(), $status, $error->getMessage() );
        }
    }

    // ===== Clinic-scoped Authorization (Phase 3 Slice 3) =====

    /**
     * Clinic-scoped SMS_CONFIG authorization — fail closed.
     *
     * Invariants:
     *  - Trusted Clinic from App::scope() (established by RestClinicContext), never from request payload.
     *  - Global WP capability alone insufficient — durable ACTIVE membership + scoped permission required.
     *  - Explicit deny overrides grant/preset, suspended/non-member fails closed.
     *  - On denial: no settings/template/last_test mutation, no SMS side effect, no credential disclosure.
     *
     * Error contract: generic CLINIC_PERMISSION_DENIED 403 to avoid clinic existence leak.
     * Existing coarse WP capability + nonce checks remain as defense in depth (checked before this helper).
     */
    private function requireClinicSmsAuth( bool $practice_write = false ): bool|\WP_Error
    {
        $user_id = (int) get_current_user_id();
        if ( $user_id <= 0 ) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        try {
            $clinic_id = App::scope()->clinicId;
        } catch (\Throwable $e) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        if ( $clinic_id <= 0 ) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        try {
            App::authorization_service()->authorize( $user_id, $clinic_id, RolesAndCapabilities::SMS_CONFIG );
        } catch (\ClinicCore\Application\Authorization\AuthorizationException $ex) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        if ( $practice_write && ! \ClinicCore\Admin\P3PracticeSettings::permitted( $clinic_id ) ) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'فقط مدیر همین مطب می‌تواند تنظیمات را تغییر دهد.', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        return true;
    }

    // ===== Handlers =====

    private function status(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }

        return $this->success($this->sms->status());
    }

    private function providers(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }

        return $this->success($this->smsProvidersList());
    }

    private function saveSettings(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth( true );
        if ($a instanceof \WP_Error) {
            return $a;
        }
        try {
            return $this->success($this->sms->saveSettings($request->get_json_params() ?: [], $this->userId()));
        } catch ( SmsTemplateException $ex ) {
            return $this->error( $ex->apiCode(), 400, $ex->getMessage() );
        } catch ( SmsSendException $ex ) {
            $message = $ex->apiCode() === 'CLINIC_SSRF_BLOCKED'
                ? 'اتصال به آدرس داخلی/خصوصی مجاز نیست (SSRF)'
                : 'تنظیمات اتصال پیامک معتبر نیست؛ نشانی و روش اتصال را بررسی کنید.';
            return $this->error( $ex->apiCode(), 400, $message );
        }
    }

    private function testConnection(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }
        $rl = $this->rateLimit($request, 'sms-test-' . $this->userId(), 10, 3600);
        if (is_wp_error($rl)) {
            return $rl;
        }

        try {
            $params = $request->get_json_params();
            return $this->success( $this->sms->testConnection( $params ? $params : [], $this->userId() ) );
        } catch ( SmsTemplateException $ex ) {
            return $this->error( $ex->apiCode(), 400, $ex->getMessage() );
        } catch ( SmsSendException $ex ) {
            return $this->error( $ex->apiCode(), 400, 'تست اتصال پیامک ناموفق بود. تنظیمات اتصال را بررسی کنید.' );
        }
    }

    private function testSend(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }
        $rl = $this->rateLimit($request, 'sms-send-' . $this->userId(), 10, 3600);
        if (is_wp_error($rl)) {
            return $rl;
        }
        try {
            return $this->success(
                $this->sms->testSend(
                    (string) $request->get_param('mobile'),
                    (string) $request->get_param('message'),
                    $this->userId()
                )
            );
        } catch ( SmsTemplateException $ex ) {
            return $this->error( $ex->apiCode(), 400, $ex->getMessage() );
        }
    }

    private function templates(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }

        return $this->success($this->sms->templates());
    }

    private function saveTemplate(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth( true );
        if ($a instanceof \WP_Error) {
            return $a;
        }
        $params = $request->get_json_params() ?: [];
        $event = (string) ($params['event'] ?? '');
        $templateId = (string) ($params['template_id'] ?? '');
        try {
            if ( array_key_exists( 'enabled', $params ) && ! is_bool( $params['enabled'] ) ) {
                return $this->error( 'CLINIC_SMS_ENABLED_INVALID', 400, 'فعال بودن باید مقدار منطقی باشد.' );
            }
            if ( array_key_exists( 'local_text', $params ) && ! is_string( $params['local_text'] ) ) {
                return $this->error( 'CLINIC_SMS_MESSAGE_INVALID', 400, 'متن الگو معتبر نیست.' );
            }
            return $this->success( $this->sms->saveTemplate( $event, $templateId, $this->userId(), $params['enabled'] ?? null, $params['local_text'] ?? null ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established provider pattern local.
        } catch ( SmsTemplateException $ex ) {
            return $this->error( $ex->apiCode(), 400, $ex->getMessage() );
        }
    }

    private function testTemplate(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }
        $rl = $this->rateLimit($request, 'sms-tmpl-' . $this->userId(), 20, 3600);
        if (is_wp_error($rl)) {
            return $rl;
        }
        try {
            return $this->success(
                $this->sms->testTemplate(
                    (string) $request->get_param('event'),
                    (string) $request->get_param('mobile'),
                    (array) $request->get_param('vars'),
                    $this->userId()
                )
            );
        } catch ( SmsTemplateException $ex ) {
            return $this->error( $ex->apiCode(), 400, $ex->getMessage() );
        }
    }

    private function logs(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }

		$own_limit = App::doctor_patient_scope()->clinician_limit( get_current_user_id(), App::scope()->clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope property.

        return $this->success(
            $this->sms->logs(
                // Trusted Scope (مرز C6) — هیچ clinic_id قابل‌اعتمادی از کلاینت وجود ندارد.
                App::scope()->clinicId,
                $request->get_param('status') !== null ? (string) $request->get_param('status') : null,
                (int) $request->get_param('page'),
                (int) $request->get_param( 'per_page' ),
				$own_limit
            )
        );
    }

    private function balance(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $e = $this->requireNonce($request);
        if ($e instanceof \WP_Error) {
            return $e;
        }
        $p = $this->requireCap(RolesAndCapabilities::SMS_CONFIG);
        if ($p instanceof \WP_Error) {
            return $p;
        }
        $a = $this->requireClinicSmsAuth();
        if ($a instanceof \WP_Error) {
            return $a;
        }

        return $this->success($this->sms->balance());
    }

    // ===== Helpers =====

    private function userId(): int
    {
        return (int) get_current_user_id();
    }

    /**
     * @return array<int, mixed>
     */
    /**
     * CPMS-20261224-052 (box B6) — the provider list the settings screen reads.
     *
     * Each entry keeps the fields the screen already used and gains three more:
     *   `verified_live`      whether a real account has delivered through it;
     *   `verified_label`     the Persian label the box asks for, which is
     *                        «آزمایش‌نشده» until a real account delivers;
     *   `documentation_url`  the official page the adapter was built from, so
     *                        the buyer can check it.
     *
     * @return list<array<string, mixed>>
     */
    private function smsProvidersList(): array
    {
        $list = \ClinicCore\Bootstrap\App::providers()->all();

        foreach ( $list as $index => $provider ) {
            $id       = (string) ( $provider['id'] ?? '' );
            $adapter  = \ClinicCore\Bootstrap\App::providers()->get( $id );
            $verified = false;
            $doc_url  = '';
            if ( $adapter instanceof \ClinicCore\Infrastructure\Sms\Providers\AbstractHttpSmsProvider ) {
                $verified = $adapter->verifiedLive();
                $doc_url  = $adapter->documentationUrl();
            }

            $list[ $index ]['verified_live']     = $verified;
            $list[ $index ]['verified_label']    = $verified ? 'تأییدشده با حساب واقعی' : 'آزمایش‌نشده';
            $list[ $index ]['documentation_url'] = $doc_url;
        }

        return $list;
    }
}
