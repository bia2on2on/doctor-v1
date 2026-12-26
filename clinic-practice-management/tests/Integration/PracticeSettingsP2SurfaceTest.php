<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PracticeSettingsP2;
use ClinicCore\Application\Appearance\ClinicLogoService;
use ClinicCore\Application\Clinical\PracticeFileSettingsService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Rest\PracticeLogoController;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * P2-028 — سطحِ ادمین و مسیرِ نشانِ مطب: nonce، «همان مطبِ خودت»، و اینکه این مسیر
 * **عمومی نیست**.
 *
 * قراردادِ آزمون:
 *  ۱. ذخیره بدونِ nonce معتبر هرگز نمی‌نویسد؛
 *  ۲. ذخیره با nonce معتبر ولی کاربرِ ردشده هم نمی‌نویسد؛
 *  ۳. «ظاهر» فقط نشانِ همین مطب را می‌خواند و می‌نویسد؛
 *  ۴. مسیرِ نشان برای کاربرِ ناشناس true برنمی‌گرداند، پس در مجموعهٔ Routeهای عمومی
 *     قرار نمی‌گیرد (پینِ `RestPermissionCallbackTest::testPublicRouteCountIsPinned`
 *     دست‌نخورده می‌ماند)؛
 *  ۵. پاسخِ رد، افشاگر نیست: همان ۴۰۳/۴۰۴ یکسان.
 *
 * هیچ تستی skip نشده و هیچ چیزی mock نشده است.
 */
final class PracticeSettingsP2SurfaceTest extends WP_UnitTestCase {

	private int $org_id = 0;

	private int $clinic_a = 0;

	private int $clinic_b = 0;

	protected function setUp(): void {
		parent::setUp();
		App::migrations()->migrate();
		Settings::flushCache();
		App::resetScope();

		$this->org_id  = $this->create_organization();
		$this->clinic_a = $this->create_clinic( $this->org_id, 'A' );
		$this->clinic_b = $this->create_clinic( $this->org_id, 'B' );

		foreach ( array( $this->clinic_a, $this->clinic_b ) as $clinic_id ) {
			App::replaceExplicitScope( ClinicScope::forClinic( $clinic_id ) );
			App::settings()->set( 'files.max_upload_bytes', 10485760 );
			App::settings()->set( 'files.allowed_types', array( 'pdf', 'jpg', 'png', 'webp' ) );
			App::settings()->set( 'files.storage_path', $this->storage_path() );
		}
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );
		rest_get_server();
		do_action( 'rest_api_init' );
	}

	protected function tearDown(): void {
		App::replaceExplicitScope( null );
		Settings::flushCache();
		App::resetScope();
		wp_set_current_user( 0 );
		$_POST = array();
		$_FILES = array();
		parent::tearDown();
	}

	// =====================================================================
	// دامنهٔ بخش‌ها — همین سه، نه بیشتر
	// =====================================================================

	/** فقط همین سه بخش به کلاسِ تازه سپرده می‌شوند؛ بقیه دست‌نخورده می‌مانند. */
	public function test_only_the_three_own_sections_are_handled(): void {
		self::assertSame( array( 'files', 'fees', 'appearance' ), PracticeSettingsP2::SECTIONS );
		foreach ( array( 'files', 'fees', 'appearance' ) as $section ) {
			self::assertTrue( PracticeSettingsP2::handles( $section ), 'باید سپرده شود: ' . $section );
		}
		foreach ( array( 'practice', 'booking', 'retention', 'sms', 'owned', 'codes', '' ) as $section ) {
			self::assertFalse( PracticeSettingsP2::handles( $section ), 'نباید سپرده شود: ' . $section );
		}
	}

	/** قلابِ ذخیره ثبت می‌شود و کنشِ آن همان کنشِ اعلام‌شده است. */
	public function test_save_hook_is_registered_under_admin_post(): void {
		PracticeSettingsP2::register();
		self::assertSame( 10, has_action( 'admin_post_' . PracticeSettingsP2::ACTION, array( PracticeSettingsP2::class, 'handle_save' ) ) );
	}

	// =====================================================================
	// ذخیره: nonce + «همان مطبِ خودت»
	// =====================================================================

	/** بدونِ nonce معتبر، هیچ مقداری نوشته نمی‌شود و درخواست متوقف می‌شود. */
	public function test_save_without_valid_nonce_writes_nothing_and_stops(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		$before = PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a );

		$this->expect_stopped_request();
		$_POST = array(
			PracticeSettingsP2::FIELD  => 'files',
			'cpms_p2_clinic'           => (string) $this->clinic_a,
			'cpms_p2_max_mb'           => '2',
			'_wpnonce'                 => 'not-a-real-nonce',
		);
		try {
			PracticeSettingsP2::handle_save();
		} catch ( \WPDieException $e ) {
			// انتظار می‌رود: درخواست پیش از هر نوشتن متوقف شود.
			unset( $e );
		}

		$this->restore_die_handler();
		self::assertSame(
			$before,
			PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ),
			'بدونِ nonce معتبر نباید چیزی نوشته شده باشد'
		);
	}

	/** با nonce معتبر و مدیرِ خودِ همان مطب، مقدار واقعاً نوشته می‌شود. */
	public function test_save_with_valid_nonce_by_own_manager_really_writes(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		self::assertSame( 10485760, PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ), 'پیش‌شرط: مقدارِ اولیه' );

		$notice = $this->call_handle_save(
			$manager,
			$this->clinic_a,
			'files',
			array(
				'cpms_p2_max_mb' => '2',
				'cpms_p2_types'  => array( 'pdf', 'png' ),
			)
		);

		self::assertSame( 'saved', $notice, 'نشانکِ نتیجه باید ذخیرهٔ موفق باشد' );
		self::assertSame( 2 * 1048576, PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ), 'سقفِ تازه باید ذخیره شده باشد' );
		self::assertSame(
			array(
				'application/pdf' => 'pdf',
				'image/png'      => 'png',
			),
			PracticeFileSettingsService::create()->allowed_types( $this->clinic_a ),
			'زیرمجموعهٔ نوع‌ها باید ذخیره شده باشد'
		);
	}

	/** با nonce معتبر ولی کاربرِ ردشده، هیچ مقداری نوشته نمی‌شود. */
	public function test_save_with_valid_nonce_by_refused_user_writes_nothing(): void {
		$secretary = $this->user_with_membership( RolesAndCapabilities::ROLE_SECRETARY, $this->clinic_a );
		wp_set_current_user( $secretary );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		$before = PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a );

		$this->expect_stopped_request();
		try {
			$this->call_handle_save( $secretary, $this->clinic_a, 'files', array( 'cpms_p2_max_mb' => '3' ) );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->restore_die_handler();

		self::assertSame(
			$before,
			PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ),
			'منشی با nonce معتبر هم نباید بتواند بنویسد'
		);
	}

	/** مدیرِ مطبِ B با nonce معتبر نمی‌تواند تنظیمِ مطبِ A را بنویسد. */
	public function test_manager_of_another_practice_cannot_write_this_practice(): void {
		$manager_b = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_b );
		wp_set_current_user( $manager_b );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		$before = PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a );

		$this->expect_stopped_request();
		try {
			$this->call_handle_save( $manager_b, $this->clinic_a, 'files', array( 'cpms_p2_max_mb' => '4' ) );
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->restore_die_handler();

		self::assertSame(
			$before,
			PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ),
			'مدیرِ مطبی دیگر نباید بتواند روی این مطب بنویسد'
		);
	}

	// =====================================================================
	// نمایش: کنترل‌های واقعی، و پاسخِ رد برای کاربرِ ردشده
	// =====================================================================

	/** مدیرِ خودِ مطب فرم را با nonce و کنترل‌های واقعی می‌بیند. */
	public function test_own_manager_sees_real_controls_with_nonce(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );

		$html = $this->render( 'files', $this->clinic_a, $manager );

		self::assertStringContainsString( 'name="cpms_p2_max_mb"', $html, 'کنترلِ سقفِ بارگذاری باید باشد' );
		self::assertStringContainsString( 'name="cpms_p2_types[]"', $html, 'کنترلِ نوع‌های فایل باید باشد' );
		self::assertStringContainsString( 'name="cpms_p2_nonce"', $html, 'فرم باید nonce داشته باشد' );
		self::assertStringContainsString( 'value="cpms_practice_settings_p2"', $html, 'کنشِ فرم باید همان کنشِ ثبت‌شده باشد' );
		self::assertStringContainsString( 'data-cpms-p2-form', $html, 'فرمِ همین بسته باید باشد' );
	}

	/** بخشِ «مالی» هیچ کنترلِ نوشتنِ مالی ندارد — فقط کران‌های گزارش. */
	public function test_fees_section_offers_no_finance_write_control(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );

		$html = $this->render( 'fees', $this->clinic_a, $manager );

		self::assertStringContainsString( 'name="cpms_p2_max_range_days"', $html );
		self::assertStringContainsString( 'name="cpms_p2_export_max_rows"', $html );
		self::assertStringContainsString( 'name="cpms_p2_export_retention_days"', $html );
		foreach ( array( 'price', 'invoice', 'payment', 'amount', 'cpms_service_price' ) as $forbidden ) {
			self::assertStringNotContainsString(
				'name="' . $forbidden,
				$html,
				'«مالی» نباید کنترلِ نوشتنِ مالی داشته باشد: ' . $forbidden
			);
		}
	}

	/** بخشِ «ظاهر» فقط کنترلِ نشانِ مطب دارد. */
	public function test_appearance_section_offers_the_logo_controls(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );

		$html = $this->render( 'appearance', $this->clinic_a, $manager );

		self::assertStringContainsString( 'enctype="multipart/form-data"', $html, 'بارگذاریِ تصویر باید ممکن باشد' );
		self::assertStringContainsString( 'name="cpms_p2_logo"', $html );
		self::assertStringContainsString( 'data-cpms-p2-logo-empty', $html, 'بدونِ نشان، باید همین گفته شود' );
	}

	/** کاربرِ ردشده فرم و دکمهٔ ذخیره نمی‌بیند. */
	public function test_refused_user_gets_no_form_and_no_save_button(): void {
		foreach ( array( RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_DOCTOR ) as $role ) {
			$user = $this->user_with_membership( $role, $this->clinic_a );
			wp_set_current_user( $user );

			foreach ( PracticeSettingsP2::SECTIONS as $section ) {
				$html = $this->render( $section, $this->clinic_a, $user );
				self::assertStringNotContainsString( 'data-cpms-p2-form', $html, 'نباید فرم ببیند — ' . $role . '/' . $section );
				self::assertStringNotContainsString( 'name="cpms_p2_nonce"', $html, 'نباید nonce ببیند — ' . $role . '/' . $section );
				self::assertStringNotContainsString( 'ذخیره', $html, 'نباید دکمهٔ ذخیره ببیند — ' . $role . '/' . $section );
			}
		}
	}

	/** مدیرِ مطبی دیگر هم برای این مطب فرم نمی‌بیند. */
	public function test_manager_of_another_practice_sees_no_form_here(): void {
		$manager_b = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_b );
		wp_set_current_user( $manager_b );

		foreach ( PracticeSettingsP2::SECTIONS as $section ) {
			$html = $this->render( $section, $this->clinic_a, $manager_b );
			self::assertStringNotContainsString( 'data-cpms-p2-form', $html, 'نباید فرم ببیند — ' . $section );
		}
	}

	// =====================================================================
	// مسیرِ نشان — عمومی نیست، و فقط برای مجازِ همان مطب
	// =====================================================================

	/**
	 * مسیرِ نشان برای کاربرِ ناشناس true برنمی‌گرداند، پس در مجموعهٔ Routeهای عمومی
	 * قرار نمی‌گیرد. پینِ `RestPermissionCallbackTest` دقیقاً همین مجموعه را قفل کرده است.
	 */
	public function test_logo_route_is_not_public(): void {
		wp_set_current_user( 0 );
		$routes = rest_get_server()->get_routes();
		$route  = '/clinic/v1/practice/logo/(?P<clinic_id>\d+)';

		self::assertArrayHasKey( $route, $routes, 'مسیرِ نشان باید ثبت شده باشد' );

		foreach ( $routes[ $route ] as $handler ) {
			$request = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
			$result  = call_user_func( $handler['permission_callback'], $request );
			self::assertNotSame( true, $result, 'مسیرِ نشان نباید برای کاربرِ ناشناس true برگرداند' );
		}
	}

	/** مسیرِ نشان با nonce معتبر و مدیرِ خودِ مطب، بایت‌های همان نشان را می‌دهد. */
	public function test_logo_route_serves_bytes_to_the_own_manager(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		$this->store_logo( $manager, $this->clinic_a );

		$request = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$request->set_param( 'clinic_id', $this->clinic_a );
		$request->set_param( '_wpnonce', wp_create_nonce( 'wp_rest' ) );

		$controller = new PracticeLogoController( ClinicLogoService::create() );
		self::assertTrue( $controller->read_logo( $request ), 'مدیرِ خودِ مطب با nonce باید مجاز باشد' );

		$response = $this->call_logo_callback( $controller, $request );
		self::assertNotWPError( $response, 'پاسخ نباید خطا باشد' );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'image/png', $response->get_headers()['Content-Type'] ?? '' );
		self::assertSame( 'nosniff', $response->get_headers()['X-Content-Type-Options'] ?? '' );
		self::assertSame( $this->png_bytes(), $response->get_data(), 'بایت‌ها باید همان نشانِ ذخیره‌شده باشند' );
	}

	/** بدونِ nonce معتبر، مسیرِ نشان رد می‌شود. */
	public function test_logo_route_rejects_missing_or_invalid_nonce(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );

		$controller = new PracticeLogoController( ClinicLogoService::create() );

		$missing = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$missing->set_param( 'clinic_id', $this->clinic_a );
		$result = $controller->read_logo( $missing );
		self::assertWPError( $result );
		self::assertSame( 'CLINIC_INVALID_NONCE', $result->get_error_code() );

		$bad = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$bad->set_param( 'clinic_id', $this->clinic_a );
		$bad->set_param( '_wpnonce', 'not-a-real-nonce' );
		$result = $controller->read_logo( $bad );
		self::assertWPError( $result );
		self::assertSame( 'CLINIC_INVALID_NONCE', $result->get_error_code() );
	}

	/** کاربرِ ردشده و مدیرِ مطبی دیگر، نشانِ این مطب را نمی‌خوانند. */
	public function test_logo_route_denies_refused_users_and_other_practice_managers(): void {
		$controller = new PracticeLogoController( ClinicLogoService::create() );

		$secretary = $this->user_with_membership( RolesAndCapabilities::ROLE_SECRETARY, $this->clinic_a );
		wp_set_current_user( $secretary );
		$request = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$request->set_param( 'clinic_id', $this->clinic_a );
		$request->set_param( '_wpnonce', wp_create_nonce( 'wp_rest' ) );
		$result = $controller->read_logo( $request );
		self::assertWPError( $result, 'منشی نباید نشان را بخواند' );
		self::assertSame( 'CLINIC_PERMISSION_DENIED', $result->get_error_code() );
		self::assertSame( 403, $result->get_error_data()['status'] ?? 0 );

		$manager_b = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_b );
		wp_set_current_user( $manager_b );
		$request = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$request->set_param( 'clinic_id', $this->clinic_a );
		$request->set_param( '_wpnonce', wp_create_nonce( 'wp_rest' ) );
		$result = $controller->read_logo( $request );
		self::assertWPError( $result, 'مدیرِ مطبی دیگر نباید نشانِ این مطب را بخواند' );
		self::assertSame( 'CLINIC_PERMISSION_DENIED', $result->get_error_code() );
	}

	/** وقتی نشانی ثبت نشده، پاسخ ۴۰۴ یکسان است — بدونِ افشای چیز دیگری. */
	public function test_logo_route_answers_uniform_404_when_no_logo_is_stored(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		wp_set_current_user( $manager );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		$request = new WP_REST_Request( 'GET', '/clinic/v1/practice/logo/' . $this->clinic_a );
		$request->set_param( 'clinic_id', $this->clinic_a );
		$request->set_param( '_wpnonce', wp_create_nonce( 'wp_rest' ) );

		$controller = new PracticeLogoController( ClinicLogoService::create() );
		$response   = $this->call_logo_callback( $controller, $request );

		self::assertWPError( $response );
		self::assertSame( 'CLINIC_NOT_FOUND', $response->get_error_code() );
		self::assertSame( 404, $response->get_error_data()['status'] ?? 0 );
	}

	// =====================================================================
	// کمک‌کارها
	// =====================================================================

	private ?string $die_message = null;

	private function expect_stopped_request(): void {
		$this->die_message = null;
		add_filter(
			'wp_die_handler',
			function () {
				return function ( $message ) {
					$this->die_message = is_string( $message ) ? $message : wp_json_encode( $message );
					throw new \WPDieException( (string) $this->die_message );
				};
			},
			PHP_INT_MAX
		);
	}

	private function restore_die_handler(): void {
		remove_all_filters( 'wp_die_handler' );
	}

	/**
	 * فراخوانیِ واقعیِ handle_save با nonce معتبرِ همین بخش و همین مطب.
	 *
	 * `handle_save` در پایان `wp_safe_redirect()` و سپس `exit` دارد؛ فیلترِ
	 * `wp_redirect` **پیش از** `exit` اجرا می‌شود، پس با پرتابِ یک استثنا همان‌جا
	 * متوقف می‌شویم و نشانکِ داخلِ نشانیِ مقصد را هم می‌خوانیم. هیچ چیزی mock
	 * نمی‌شود: کدِ واقعی تا لحظهٔ اجرای redirect پیش می‌رود.
	 *
	 * @return string نشانکِ نتیجه ('saved' یا 'error:…')
	 */
	private function call_handle_save( int $actor, int $clinic_id, string $section, array $fields ): string {
		wp_set_current_user( $actor );
		$_POST                             = $fields;
		$_POST[ PracticeSettingsP2::FIELD ] = $section;
		$_POST['cpms_p2_clinic']           = (string) $clinic_id;
		$_POST['cpms_p2_nonce']            = wp_create_nonce( PracticeSettingsP2::nonce_action( $section, $clinic_id ) );

		$captured = '';
		$filter   = static function ( $location ) use ( &$captured ) {
			$captured = (string) $location;
			throw new \RuntimeException( 'CPMS_TEST_REDIRECT' );
		};
		add_filter( 'wp_redirect', $filter, PHP_INT_MAX );
		try {
			PracticeSettingsP2::handle_save();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'CPMS_TEST_REDIRECT', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $filter, PHP_INT_MAX );
		}

		$parts = array();
		wp_parse_str( (string) wp_parse_url( $captured, PHP_URL_QUERY ), $parts );

		return (string) ( $parts['cpms_p2_notice'] ?? '' );
	}

	private function render( string $section, int $clinic_id, int $actor ): string {
		ob_start();
		PracticeSettingsP2::render( $section, $clinic_id, $actor );

		return (string) ob_get_clean();
	}

	/** صدا زدنِ callback خصوصیِ مسیر — همان کاری که سرورِ REST می‌کند. */
	private function call_logo_callback( PracticeLogoController $controller, WP_REST_Request $request ) {
		$method = new \ReflectionMethod( $controller, 'logo' );
		$method->setAccessible( true );

		return $method->invoke( $controller, $request );
	}

	private function store_logo( int $actor, int $clinic_id ): void {
		$tmp = wp_tempnam( 'logo.png' );
		file_put_contents( $tmp, $this->png_bytes() );
		$result = ClinicLogoService::create()->save_upload(
			$actor,
			$clinic_id,
			array(
				'name'     => 'logo.png',
				'type'     => 'image/png',
				'tmp_name' => $tmp,
				'error'    => 0,
				'size'     => strlen( $this->png_bytes() ),
			)
		);
		if ( is_file( $tmp ) ) {
			@unlink( $tmp );
		}
		self::assertNotSame( '', (string) ( $result['key'] ?? '' ), 'پیش‌شرط: نشان ذخیره شده است' );
	}

	/**
	 * یک PNG واقعیِ ۱۲۰×۱۲۰ — سرویسِ عکس ابعادِ بین ۱۰۰ تا ۴۰۰۰ پیکسل را
	 * می‌پذیرد، پس تصویر باید واقعاً سالم و در همان بازه باشد (ساخت با GD، بدونِ
	 * هیچ فایلِ بیرونی).
	 */
	private function png_bytes(): string {
		$image = imagecreatetruecolor( 120, 120 );
		$back  = imagecolorallocate( $image, 255, 255, 255 );
		$ink   = imagecolorallocate( $image, 16, 96, 160 );
		imagefilledrectangle( $image, 0, 0, 119, 119, $back );
		imagefilledrectangle( $image, 20, 20, 100, 100, $ink );
		ob_start();
		imagepng( $image );
		$bytes = (string) ob_get_clean();
		imagedestroy( $image );

		self::assertSame( 120, (int) ( ClinicLogoService::inspect( $bytes )['width'] ?? 0 ), 'پیش‌شرط: PNG معتبر و در بازهٔ مجاز' );

		return $bytes;
	}

	private function storage_path(): string {
		$path = sys_get_temp_dir() . '/cpms-p2-logo-' . get_current_blog_id();
		if ( ! is_dir( $path ) ) {
			mkdir( $path, 0777, true );
		}

		return $path;
	}

	private function create_organization(): int {
		global $wpdb;
		$now    = App::db()->nowUtcSql();
		$unique = bin2hex( random_bytes( 4 ) );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
				 VALUES (%s, %s, %s, %s, %s)',
				'P2S Org ' . $unique,
				'p2s-org-' . $unique,
				'active',
				$now,
				$now
			)
		);
		self::assertSame( '', (string) $wpdb->last_error );

		return (int) $wpdb->insert_id;
	}

	private function create_clinic( int $organization_id, string $tag ): int {
		global $wpdb;
		$now    = App::db()->nowUtcSql();
		$unique = bin2hex( random_bytes( 4 ) );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
					 (organization_id, name, slug, timezone, created_at, updated_at)
				 VALUES (%d, %s, %s, %s, %s, %s)',
				$organization_id,
				'P2S Clinic ' . $tag . ' ' . $unique,
				'p2s-clinic-' . strtolower( $tag ) . '-' . $unique,
				'Asia/Tehran',
				$now,
				$now
			)
		);
		$id = (int) $wpdb->insert_id;
		self::assertSame( '', (string) $wpdb->last_error );
		self::assertGreaterThan( 1, $id );
		App::resetScope();

		return $id;
	}

	private function user_with_membership( string $role_key, int $clinic_id ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		if ( RolesAndCapabilities::ROLE_MANAGER === $role_key ) {
			( new \WP_User( $user_id ) )->set_role( RolesAndCapabilities::ROLE_MANAGER );
		}
		$membership_id = App::membership_service()->create_membership( $clinic_id, $user_id, $role_key );
		self::assertGreaterThan( 0, $membership_id );

		return $user_id;
	}
}
