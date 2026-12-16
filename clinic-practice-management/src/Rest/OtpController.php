<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Auth\OtpException;
use ClinicCore\Application\Auth\OtpService;
use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Bootstrap\RuntimeSchemaGate;
use ClinicCore\Settings\SettingsUnavailableException;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Security\ClientIp;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Endpointهای Public احراز هویت — API Contract A2/A3.
 *
 * امنیت: Public (بدون Nonce) — به همین دلیل Rate Limit سخت‌گیرانه
 * (otp-day, otp-hour, otp-ip) + محدودیت‌های OtpPolicy.
 */
final class OtpController extends RestBase
{
    public function __construct(private readonly OtpService $otp)
    {
    }

    public function register_routes(): void
    {
        register_rest_route(self::NS, '/otp/request', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->requestCode($request),
                'permission_callback' => fn () => $this->permPublic(),
                'args' => [
                    'mobile' => ['required' => true, 'type' => 'string'],
                    'purpose' => ['required' => false, 'type' => 'string', 'enum' => OtpService::PURPOSES, 'default' => OtpService::PURPOSE_LOGIN],
                    // Phase 8 Slice 2 — انتخابِ preserved (SELECTORS ONLY):
                    // هیچ‌کدام از این‌ها authority مستقیم Clinic نیستند؛ سرور
                    // فقط از دادهٔ persisted (clinician/slot) Clinic را مشتق
                    // می‌کند. بدون انتخاب، رفتار تثبیت‌شده حفظ می‌شود.
                    'clinician_id' => ['required' => false, 'type' => 'integer'],
                    'slot_id' => ['required' => false, 'type' => 'integer'],
                    'slot_date' => ['required' => false, 'type' => 'string'],
                    'slot_time' => ['required' => false, 'type' => 'string'],

                    'clinic_id'    => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/otp/verify', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->verifyCode($request),
                'permission_callback' => fn () => $this->permPublic(),
                'args' => [
                    'mobile'    => ['required' => true, 'type' => 'string'],
                    'code'      => ['required' => true, 'type' => 'string'],
                    'purpose'   => ['required' => false, 'type' => 'string', 'enum' => OtpService::PURPOSES, 'default' => OtpService::PURPOSE_LOGIN],
                    'clinic_id' => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);
    }

    private function requestCode(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            // Phase 8 Slice 2 — Clinicِ Challenge فقط از دادهٔ persisted مشتق
            // می‌شود (A2 با انتخابِ preserved). Tamper/ناسازگاری: 404/422
            // تثبیت‌شده، صفر Challenge، صفر SMS.
            $clinic_id = $this->resolveSelectionClinic( $request );

            // Clinic lifecycle policy - new-demand initiation boundary. A challenge
            // derived from a persisted booking selection (clinician/slot) exists only
            // to start a NEW booking, so a suspended Clinic must not initiate it.
            // A challenge WITHOUT a selection (login / mobile verification used to
            // reach existing appointments and records) is continuity and stays
            // allowed: suspension never blocks access to existing care.
            if ( $clinic_id !== null && $clinic_id > 0 ) {
                $clinic_status = App::db()->fetchValue(
                    'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [ $clinic_id ]
                );
                if ( $clinic_status !== null && (string) $clinic_status === 'suspended' ) {
                    return $this->error(
                        'CLINIC_SUSPENDED',
                        409,
                        'این مرکز موقتاً غیرفعال است و نوبت جدید پذیرفته نمی‌شود'
                    );
                }
            }

            $result = $this->otp->request(
                (string) $request->get_param('mobile'),
                (string) $request->get_param('purpose'),
                null,
                $this->clientIp($request),
                $clinic_id
            );

            if ( ! $result['sms_sent'] && ! $result['retry_enqueued'] ) {
                return $this->error(
                    'CLINIC_OTP_DELIVERY_FAILED',
                    503,
                    'ارسال کد پیامکی انجام نشد. پس از مدت اعلام‌شده دوباره تلاش کنید یا با پذیرش تماس بگیرید.',
                    ['sms_sent' => false, 'retry_enqueued' => false, 'retry_after' => $result['retry_after']]
                );
            }

            return $this->success($result, 200);
        } catch ( SettingsUnavailableException $e ) {
            // Unreadable OTP rate-limit settings: fail closed with the
            // established neutral service-unavailable envelope (503) —
            // never a raw internal error, never weakened limits.
            unset( $e );

            return $this->error( RuntimeSchemaGate::PUBLIC_ERROR_CODE, 503, RuntimeSchemaGate::NEUTRAL_MESSAGE );
        } catch (OtpException $e) {
            return $this->error($e->apiCode(), $e->httpStatus(), $e->getMessage(), $e->getData());
        } catch (BookingException $e) {
            return $this->error($e->errorCode, $e->httpStatus, $e->getMessage(), $e->data);
        } catch (ScopeRequiredException $e) {
            // بدون انتخاب، روی نصب چند-Clinic: fail-closed صریح با پاکت
            // محصول — هرگز استثنای فراری، هرگز 500.
            return $this->error(
                'CLINIC_SCOPE_REQUIRED',
                400,
                'برای دریافت کد، ابتدا پزشک و نوبت موردنظر را انتخاب کنید'
            );
        }
    }

    private function verifyCode(WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            $purpose            = (string) $request->get_param( 'purpose' );
            $expected_clinic_id = null;

            if ( OtpService::PURPOSE_VERIFY_MOBILE === $purpose ) {
                $raw_clinic_param = $request->get_param( 'clinic_id' );
                if ( self::hasValue( $raw_clinic_param ) ) {
                    $candidate_clinic_id = (int) $raw_clinic_param;
                    if ( ! $this->isTrustedPublicRegistrationClinic( $candidate_clinic_id ) ) {
                        return $this->error( 'CLINIC_NOT_FOUND', 404, 'مرکز درمانی یافت نشد' );
                    }
                    $expected_clinic_id = $candidate_clinic_id;
                }
            }

            $result = $this->otp->verify(
                (string) $request->get_param('mobile'),
                (string) $request->get_param('code'),
                $purpose,
                $this->clientIp( $request ),
                $expected_clinic_id
            );

            return $this->success($result, 200);
        } catch ( SettingsUnavailableException $e ) {
            // Same controlled 503 envelope as the request route; the
            // challenge is not consumed and no session is issued.
            unset( $e );

            return $this->error( RuntimeSchemaGate::PUBLIC_ERROR_CODE, 503, RuntimeSchemaGate::NEUTRAL_MESSAGE );
        } catch (OtpException $e) {
            return $this->error($e->apiCode(), $e->httpStatus(), $e->getMessage(), $e->getData());
        } catch (ScopeRequiredException $e) {
            // Challenge تاریخیِ بدون Clinic روی نصب چند-Clinic: fail-closed
            // صریح با پاکت محصول — هرگز استثنای فراری، هرگز 500.
            return $this->error(
                'CLINIC_SCOPE_REQUIRED',
                400,
                'امکان تعیین مرکزِ این کد وجود ندارد — درخواست کد با انتخاب نوبت را تکرار کنید'
            );
        }
    }

    /**
     * Phase 8 Slice 2 — مشتق‌سازی Clinicِ چالش از «فقط» دادهٔ persisted.
     *
     * وقتی مراجعِ انتخاب (clinician_id, slot_id, slot_date, slot_time) ارائه
     * شده باشند:
     *  ۱. clinicianِ فعالِ persisted؛  ۲. Clinic از clinicianِ persisted؛
     *  ۳. slot داخل همان Clinic؛  ۴. اثباتِ رابطهٔ slot/clinician/date/time؛
     *  ۵. بازگشت Clinicِ ناشی از رابطهٔ persisted نوبت‌دهی.
     *
     * Tamper/ناسازگاری → همان واژگان fail-closed مسیرهای booking:
     * CLINIC_NOT_FOUND/404 (clinician ناموجود/غیرفعال یا slot بیرون از
     * Clinic)، CLINIC_VALIDATION_FAILED/422 (ناهمخوانی tuple یا انتخابِ
     * ناقص). هیچ Challenge و هیچ SMS در این مسیرها ساخته نمی‌شود.
     *
     * بدون انتخاب → null (رفتار تثبیت‌شده: resolver تک-Clinic/Scope محیطی).
     *
     * @throws BookingException
     */
    private function resolveSelectionClinic(WP_REST_Request $request): ?int
    {
        $clinician_id = $request->get_param( 'clinician_id' );
        $slot_id      = $request->get_param( 'slot_id' );
        $slot_date    = $request->get_param( 'slot_date' );
        $slot_time    = $request->get_param( 'slot_time' );

        $has_selection = self::hasValue( $clinician_id ) || self::hasValue( $slot_id )
            || self::hasValue( $slot_date ) || self::hasValue( $slot_time );
        if ( ! $has_selection ) {
            if ( in_array( (string) $request->get_param( 'purpose' ), [ OtpService::PURPOSE_VERIFY_MOBILE, OtpService::PURPOSE_LOGIN ], true ) ) {
                $raw_clinic_param = $request->get_param( 'clinic_id' );
                if ( self::hasValue( $raw_clinic_param ) ) {
                    $raw_clinic_id = (int) $raw_clinic_param;
                    if ( ! $this->isTrustedPublicRegistrationClinic( $raw_clinic_id ) ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'مرکز درمانی یافت نشد', 404 );
                    }

                    return $raw_clinic_id;
                }
            }

            return null;
        }

        // انتخابِ ناقص = ورودی نامعتبر (نه حدس، نه fallback).
        if ( ! self::hasValue( $clinician_id ) || ! self::hasValue( $slot_id )
            || ! self::hasValue( $slot_date ) || ! self::hasValue( $slot_time ) ) {
            throw BookingException::of(
                'CLINIC_VALIDATION_FAILED',
                'برای ادامهٔ رزرو، انتخاب نوبت ناقص است — دوباره پزشک و نوبت را انتخاب کنید',
                422
            );
        }

        $clinician_id = (int) $clinician_id;
        $slot_id      = (int) $slot_id;
        $slot_date    = (string) $slot_date;
        $slot_time    = (string) $slot_time;
        if ( $clinician_id <= 0 || $slot_id <= 0 || $slot_date === '' || $slot_time === '' ) {
            throw BookingException::of(
                'CLINIC_VALIDATION_FAILED',
                'برای ادامهٔ رزرو، انتخاب نوبت ناقص است — دوباره پزشک و نوبت را انتخاب کنید',
                422
            );
        }

        // ۱+۲) clinicianِ فعالِ persisted — Clinic فقط از ردیفِ persisted.
        $clinician = App::db()->fetchRow(
            'SELECT clinic_id, is_active FROM ' . App::db()->table('cpms_clinicians') . ' WHERE id = %d LIMIT 1',
            [ $clinician_id ]
        );
        if ($clinician === null || (int) $clinician['is_active'] !== 1) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404 );
        }
        $clinic_id = (int) $clinician['clinic_id'];

        // Phase 8 Slice 4 — the PERSISTED slot owns the Clinic. A clinician who
        // legitimately participates in more than one Clinic therefore binds the
        // challenge to the slot's Clinic, while any client-supplied clinic_id is
        // ignored entirely (never authority, never a selector).
        $slot = App::db()->fetchRow(
            'SELECT clinic_id, clinician_id, slot_date, slot_time FROM ' . App::db()->table( 'cpms_schedule_slots' ) .
            ' WHERE id = %d AND clinician_id = %d LIMIT 1',
            [ $slot_id, $clinician_id ]
        );
        if ($slot === null) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404);
        }
        $slot_clinic_id = (int) $slot['clinic_id'];
        if ( $slot_clinic_id <= 0 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404 );
        }
        if ( $slot_clinic_id !== $clinic_id ) {
            // A slot persisted in ANOTHER Clinic is only usable when the
            // clinician holds an ACTIVE durable participation there.
            if ( ! ( new MembershipRepository( App::db() ) )->clinician_participates_in( $clinician_id, $slot_clinic_id ) ) {
                throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404 );
            }
            $clinic_id = $slot_clinic_id;
        }

        // A selected public booking must not confirm the existence of a private slot.
        if ( ! ( new PublicClinicDirectory() )->may_see_clinic( $clinic_id, $request->get_header( 'X-WP-Nonce' ) ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404 );
        }

        // ۴) اثباتِ رابطهٔ slot/clinician/date/time (نرمال‌سازی H:i ↔ H:i:s —
        // همان الگوی مسیر B1).
        $time_matches = substr( (string) $slot['slot_time'], 0, 8 ) === substr( $slot_time, 0, 8 );
        if ( (int) $slot['clinician_id'] !== $clinician_id
            || (string) $slot['slot_date'] !== $slot_date
            || ! $time_matches ) {
            $norm_requested = substr( $slot_date . ' ' . $slot_time, 0, 19 );
            $norm_slot      = (string) $slot['slot_date'] . ' ' . substr( (string) $slot['slot_time'], 0, 8 );
            if ( (int) $slot['clinician_id'] !== $clinician_id
                || substr( $norm_requested, 0, 16 ) !== substr( $norm_slot, 0, 16 ) ) {
                throw BookingException::of(
                    'CLINIC_VALIDATION_FAILED',
                    'انتخاب نوبت با رکورد زمان‌بندی همخوانی ندارد — دوباره نوبت را انتخاب کنید',
                    422
                );
            }
        }

        // ۵) Clinicِ ناشی از رابطهٔ persisted نوبت‌دهی.
        return $clinic_id;
    }

    private static function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    private function isTrustedPublicRegistrationClinic( int $clinic_id ): bool {
        if ( $clinic_id <= 0 ) {
            return false;
        }

        $db  = App::db();
        $row = $db->fetchRow(
            'SELECT c.id FROM ' . $db->table( 'cpms_clinics' ) . ' c'
            . ' INNER JOIN ' . $db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
            . " WHERE c.id = %d AND c.status = 'active' AND o.status = 'active' LIMIT 1",
            [ $clinic_id ]
        );
        if ( null === $row ) {
            return false;
        }

        return ( new PublicClinicDirectory() )->is_listed( $clinic_id );
    }

    /**
     * IP کلاینت برای Rate Limit.
     *
     * Phase 1A: پیش از این مستقیماً `$_SERVER['REMOTE_ADDR']` خوانده
     * می‌شد. رفتار پیش‌فرض تغییری نکرده (هدرهای Forwarded همچنان
     * بی‌اعتبارند)، اما حالا صریح و پیکربندی‌پذیر است: پشت Proxy معتمدِ
     * اعلام‌شده، IP واقعی کلاینت استخراج می‌شود، وگرنه هدر نادیده گرفته
     * می‌شود. جزئیات در ClientIp.
     */
    private function clientIp(WP_REST_Request $request): ?string
    {
        return ClientIp::resolve();
    }
}
