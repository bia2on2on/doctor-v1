<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Bootstrap\App;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * تحویلِ عمومی و فقط-خواندنیِ عکسِ پزشک — یک مسیر، یک تصویر.
 *
 * قرارداد:
 *  - مسیر `/public/clinics/{clinic_id}/clinicians/{id}/photo` — عمومی، بدونِ
 *    Nonce و بدونِ نشست، چون عکس روی سطحِ عمومیِ نوبت‌دهی دیده می‌شود.
 *  - شناسهٔ درمانگاه و پزشک از **مسیر** خوانده می‌شوند و ردیف باید به همان
 *    درمانگاه تعلق داشته باشد؛ عکسِ پزشکِ درمانگاهِ دیگر، پزشکِ غیرفعال و پزشکِ
 *    بدونِ عکس هر سه ۴۰۴ می‌گیرند (بدونِ افشای تفاوت).
 *  - مسیرِ فایل از درخواست نمی‌آید: کلیدِ نسبی از ستونِ `photo_key` همان ردیف
 *    خوانده می‌شود و پیش از خواندن با گاردِ `ClinicianPhotoService::key_belongs_to()`
 *    به درمانگاهِ همان ردیف محدود می‌شود. پس این مسیر هیچ فایلِ دیگری از پوشهٔ
 *    `clinic-files` را سرو نمی‌کند.
 *  - پاسخ تصویرِ خام است (نه Envelope JSON) با همان الگوی
 *    `FilesController::stream():153-160`: نوعِ محتوا از محتوای تأییدشده،
 *    `X-Content-Type-Options: nosniff`، و کشِ کوتاه.
 */
final class ClinicianPhotoController extends RestBase {

    /** کشِ کوتاهِ عمومی — عکس با جایگزینی حداکثر همین مدت دیرتر به‌روز می‌شود. */
    private const CACHE_SECONDS = 300;

    public function __construct( private readonly ClinicianPhotoService $photos ) {
    }

    public function register_routes(): void {
        register_rest_route(
            self::NS,
            '/public/clinics/(?P<clinic_id>\d+)/clinicians/(?P<id>\d+)/photo',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => fn ( WP_REST_Request $r ) => $this->photo( $r ),
                    // عمداً عمومی، ولی نه با `__return_true`: گاردِ
                    // `RestPermissionCallbackTest` هیچ Routeِ clinic/v1 را با
                    // `__return_true` نمی‌پذیرد، پس تصمیمِ عمومی بودن یک متدِ
                    // نام‌دار و قابلِ بازبینی است.
                    'permission_callback' => [ $this, 'public_read' ],
                    'args'                => [
                        'clinic_id' => [ 'required' => true, 'type' => 'integer' ],
                        'id'        => [ 'required' => true, 'type' => 'integer' ],
                    ],
                ],
            ]
        );
    }

    /**
     * مجوزِ خواندنِ عمومی — همین سطح از دسترسی، و نه بیشتر.
     *
     * عکسِ پزشکِ فعال روی همان صفحهٔ عمومیِ نوبت‌دهی دیده می‌شود؛ این مسیر فقط
     * بایت‌های همان تصویر را برمی‌گرداند، هیچ نوشتنی ندارد، هیچ شناسه‌ای از
     * درخواست به مسیرِ فایل تبدیل نمی‌شود و برای هر حالتِ دیگر ۴۰۴ می‌دهد.
     */
    public function public_read( WP_REST_Request $request ): bool {
        unset( $request );

        return true;
    }

    /**
     * پاسخِ باینریِ عکس یا ۴۰۴ یکسان برای هر حالتِ رد.
     */
    private function photo( WP_REST_Request $r ): WP_REST_Response|WP_Error {
        $clinic_id    = (int) $r['clinic_id'];
        $clinician_id = (int) $r['id'];

        if ( $clinic_id <= 0 || $clinician_id <= 0 ) {
            return $this->not_found();
        }

        // Predicate روی درمانگاهِ مسیر: ردیفِ درمانگاهِ دیگر همان ۴۰۴ است، پس
        // وجود یا نبودِ عکسِ درمانگاهِ دیگر از این مسیر قابلِ کاوش نیست.
        $row = App::clinicianRepository()->findForClinic( $clinician_id, $clinic_id );
        if ( $row === null ) {
            return $this->not_found();
        }
        if ( (int) ( $row['is_active'] ?? 0 ) !== 1 ) {
            return $this->not_found();
        }

        $key = (string) ( $row['photo_key'] ?? '' );
        if ( $key === '' ) {
            return $this->not_found();
        }

        $bytes = $this->photos->read( $clinic_id, $key );
        if ( $bytes === null || $bytes === '' ) {
            return $this->not_found();
        }

        $response = new WP_REST_Response( $bytes, 200 );
        $response->header( 'Content-Type', ClinicianPhotoService::mime_type( $bytes ) );
        $response->header( 'Content-Length', (string) strlen( $bytes ) );
        $response->header( 'Cache-Control', 'public, max-age=' . self::CACHE_SECONDS );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        RawDownload::arm( $response, $bytes );

        return $response;
    }

    /**
     * ۴۰۴ یکسان — پیامِ فارسی، بدونِ بایتِ فایل و بدونِ جزئیاتِ مسیر.
     */
    private function not_found(): WP_Error {
        return $this->error( 'CLINIC_NOT_FOUND', 404, 'عکس یافت نشد' );
    }
}
