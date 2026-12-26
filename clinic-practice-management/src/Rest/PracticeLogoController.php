<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Appearance\ClinicLogoService;
use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Bootstrap\App;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * تحویلِ نشانِ (لوگوی) مطب برای پیش‌نمایش در تنظیمات — یک مسیر، یک تصویر.
 *
 * چرا مسیرِ تازه و نه مسیرِ عمومیِ عکسِ پزشک: مجموعهٔ Routeهای **عمومی** با تستِ
 * `RestPermissionCallbackTest::testPublicRouteCountIsPinned` قفل شده است
 * («نیازمند تصمیم صریح امنیتی»). این مسیر عمداً عمومی نیست:
 *
 *  - پارامتری است، پس مشمولِ تستِ «هیچ Route برای کاربر ناشناس باز نباشد» نیست و
 *    همان تست هم آن را نمی‌شکند؛
 *  - `permission_callback` برای کاربرِ ناشناس false/WP_Error برمی‌گرداند، پس در
 *    مجموعهٔ Routeهای عمومی قرار نمی‌گیرد و پینِ مذکور دست‌نخورده می‌ماند؛
 *  - مجوز دقیقاً همان مجوزِ تغییرِ تنظیماتِ مطب است (عضویت فعال + CONFIG همان مطب)،
 *    به‌علاوهٔ nonce؛ پس هیچ کاربرِ دیگری — از جمله مدیرِ مطبی دیگر — نمی‌تواند
 *    نشانِ این مطب را بخواند.
 *
 * کلیدِ فایل از درخواست نمی‌آید: از تنظیمِ `appearance.logo_key` همان مطب خوانده و با
 * گاردِ `ClinicianPhotoService::key_belongs_to()` به همان مطب محدود می‌شود.
 * پاسخ، بایتِ خام است با `X-Content-Type-Options: nosniff` و کشِ خصوصیِ کوتاه.
 */
final class PracticeLogoController extends RestBase {

	/** کشِ خصوصی و کوتاه — نشان خصوصی است و نباید در کشِ مشترک بنشیند. */
	private const CACHE_SECONDS = 60;

	public function __construct( private readonly ClinicLogoService $logos ) {
	}

	public function register_routes(): void {
		register_rest_route(
			self::NS,
			'/practice/logo/(?P<clinic_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $request ) => $this->logo( $request ),
					'permission_callback' => fn( WP_REST_Request $request ) => $this->read_logo( $request ),
					'args'                => array(
						'clinic_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
					),
				),
			)
		);
	}

	/**
	 * مجوزِ خواندن: nonce + کاربرِ واردشده + اختیارِ تغییرِ تنظیماتِ همان مطب.
	 *
	 * nonce هم از هدرِ `X-WP-Nonce` و هم از پارامترِ `_wpnonce` خوانده می‌شود، چون
	 * نشانهٔ `<img>` نمی‌تواند هدر بفرستد (همان نیازی که مسیرهای دانلودِ موجود دارند).
	 */
	public function read_logo( WP_REST_Request $request ): bool|WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! is_string( $nonce ) || '' === $nonce ) {
			$from_query = $request->get_param( '_wpnonce' );
			$nonce      = is_string( $from_query ) ? $from_query : '';
		}
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return $this->error( 'CLINIC_INVALID_NONCE', 403, 'Nonce نامعتبر است (CSRF)' );
		}

		$actor = (int) get_current_user_id();
		if ( $actor <= 0 ) {
			return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید' );
		}

		$clinic_id = (int) $request->get_param( 'clinic_id' );
		if ( $clinic_id <= 0 || ! PracticeSettingsAuthority::may_change( $actor, $clinic_id ) ) {
			// همان پاسخِ یکسانِ ۴۰۳ — بدونِ افشای وجود یا نبودِ مطب و نشان.
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}

		return true;
	}

	/** بایت‌های نشان، یا ۴۰۴ یکسان برای هر حالتِ نبود. */
	private function logo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$clinic_id = (int) $request->get_param( 'clinic_id' );
		$bytes     = $clinic_id > 0 ? $this->logos->read( $clinic_id ) : null;
		if ( null === $bytes || '' === $bytes ) {
			return $this->error( 'CLINIC_NOT_FOUND', 404, 'نشانی ثبت نشده است' );
		}

		$response = new WP_REST_Response( $bytes, 200 );
		$response->header( 'Content-Type', ClinicLogoService::mime_type( $bytes ) );
		$response->header( 'Content-Length', (string) strlen( $bytes ) );
		$response->header( 'Cache-Control', 'private, max-age=' . self::CACHE_SECONDS );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		RawDownload::arm( $response, $bytes );

		return $response;
	}
}
