<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Appearance\ClinicLogoService;
use ClinicCore\Application\Clinical\PracticeFileSettingsService;
use ClinicCore\Application\Finance\PracticeReportSettingsService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Application\Settings\PracticeSettingsException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * P2-028 — پرونده و فایل‌ها / مالی / ظاهر: چه کسی اجازه دارد و چه کسی رد می‌شود.
 *
 * قاعدهٔ مالک (جعبهٔ CPMS-20261224-028):
 *   «چه کسی تغییر می‌دهد: مدیرِ مطب، برای مطبِ خودش (عضویت فعال، اختیارِ پیکربندی،
 *    nonce). رد: منشی، پزشک، دستیار، مدیرِ ساختمان پزشکان، مدیرِ مطبی دیگر، کاربرِ
 *    بدون مطب.»
 *
 * این کلاس همان فهرست را روی هر سه کنترلِ این بسته اجرا می‌کند و برای هر «رد» دو
 * چیز را می‌سنجد: هم خطای دامنه، هم اینکه **هیچ مقداری نوشته نشده است** (ردِ بدونِ
 * اثرِ جانبی). هیچ تستی skip یا ضعیف نشده و هیچ چیزی mock نشده است؛ کاربران،
 * عضویت‌ها و مطب‌ها همه در پایگاه‌داده ساخته می‌شوند.
 *
 * طراحیِ fixture: یک Organization صریح، دو Clinic پویا (شناسه‌های پایگاه‌داده، هرگز
 * Clinic ۱) و کاربرانِ پویا با عضویت‌های پایدار.
 */
final class PracticeSettingsP2AuthorizationTest extends WP_UnitTestCase {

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
		self::assertNotSame( $this->clinic_a, $this->clinic_b, 'پیش‌شرط: دو مطبِ متمایزِ پویا' );
		self::assertGreaterThan( 1, min( $this->clinic_a, $this->clinic_b ), 'fixture نباید به Clinic ۱ وابسته باشد' );

		foreach ( array( $this->clinic_a, $this->clinic_b ) as $clinic_id ) {
			App::replaceExplicitScope( ClinicScope::forClinic( $clinic_id ) );
			App::settings()->set( 'files.max_upload_bytes', 10485760 );
			App::settings()->set( 'files.allowed_types', array( 'pdf', 'jpg', 'png', 'webp' ) );
			App::settings()->set( 'reports.max_range_days', 366 );
			App::settings()->set( 'reports.export_max_rows', 5000 );
			App::settings()->set( 'reports.export_retention_days', 7 );
		}
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );
	}

	protected function tearDown(): void {
		App::replaceExplicitScope( null );
		Settings::flushCache();
		App::resetScope();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// =====================================================================
	// ALLOW — مدیرِ مطبِ خودش
	// =====================================================================

	/** مدیرِ مطبِ خودش: سقفِ بارگذاری ذخیره و خوانده می‌شود. */
	public function test_allow_own_manager_changes_file_upload_limit(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		self::assertTrue(
			PracticeSettingsAuthority::may_change( $manager, $this->clinic_a ),
			'پیش‌شرط: مدیرِ مطبِ خودش باید مجاز باشد'
		);

		$saved = PracticeFileSettingsService::create()->save(
			$manager,
			$this->clinic_a,
			array( 'max_bytes' => 2 * 1048576 )
		);

		self::assertSame(
			2 * 1048576,
			(int) $saved['values'][ PracticeFileSettingsService::KEY_MAX_BYTES ],
			'سقفِ اعلام‌شده باید همان مقدارِ ذخیره‌شده باشد'
		);
		self::assertSame(
			2 * 1048576,
			PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ),
			'مقدارِ ذخیره‌شده باید از تنظیماتِ همان مطب خوانده شود'
		);
	}

	/** مدیرِ مطبِ خودش: زیرمجموعهٔ نوع‌های مجاز ذخیره و در خواندن اعمال می‌شود. */
	public function test_allow_own_manager_reduces_allowed_file_types(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		PracticeFileSettingsService::create()->save( $manager, $this->clinic_a, array( 'types' => array( 'pdf', 'png' ) ) );

		$service = PracticeFileSettingsService::create();
		self::assertSame(
			array(
				'application/pdf' => 'pdf',
				'image/png'      => 'png',
			),
			$service->allowed_types( $this->clinic_a ),
			'زیرمجموعهٔ انتخابی باید همان باشد (MIME => پسوند)'
		);
		self::assertTrue( $service->is_allowed_type( $this->clinic_a, 'application/pdf' ), 'pdf باید مجاز بماند' );
		self::assertTrue( $service->is_allowed_type( $this->clinic_a, 'image/png' ), 'png باید مجاز بماند' );
		self::assertFalse( $service->is_allowed_type( $this->clinic_a, 'image/webp' ), 'webp که انتخاب نشده باید رد شود' );
		self::assertFalse( $service->is_allowed_type( $this->clinic_a, 'image/jpeg' ), 'jpg که انتخاب نشده باید رد شود' );
	}

	/** مدیرِ مطبِ خودش: کران‌های «مالی» (فقط گزارش/خروجی) ذخیره می‌شود. */
	public function test_allow_own_manager_changes_report_and_export_bounds(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		$saved = PracticeReportSettingsService::for_clinic( $this->clinic_a )->save(
			$manager,
			$this->clinic_a,
			array(
				'max_range_days'        => 30,
				'export_max_rows'       => 500,
				'export_retention_days' => 3,
			)
		);

		self::assertSame( 30, (int) $saved['values'][ PracticeReportSettingsService::KEY_MAX_RANGE_DAYS ] );
		self::assertSame( 500, (int) $saved['values'][ PracticeReportSettingsService::KEY_EXPORT_MAX_ROWS ] );
		self::assertSame( 3, (int) $saved['values'][ PracticeReportSettingsService::KEY_EXPORT_RETENTION_DAYS ] );

		$current = PracticeReportSettingsService::for_clinic( $this->clinic_a )->current();
		self::assertSame(
			30,
			(int) $current[ PracticeReportSettingsService::KEY_MAX_RANGE_DAYS ]['value'],
			'مقدارِ ذخیره‌شده باید در خواندن بیاید'
		);
	}

	/** تغییرِ مدیرِ مطبِ A هرگز روی تنظیماتِ مطبِ B نمی‌نشیند. */
	public function test_allow_own_manager_write_stays_inside_the_own_practice(): void {
		$manager_a = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		PracticeFileSettingsService::create()->save( $manager_a, $this->clinic_a, array( 'max_bytes' => 3 * 1048576 ) );

		self::assertSame( 3 * 1048576, PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_a ) );
		self::assertSame(
			10485760,
			PracticeFileSettingsService::create()->practice_max_bytes( $this->clinic_b ),
			'نوشتن در مطبِ A نباید تنظیمِ مطبِ B را تغییر داده باشد'
		);
	}

	// =====================================================================
	// REFUSAL — فهرستِ صریحِ مالک
	// =====================================================================

	/** رد: منشی. */
	public function test_refuse_secretary(): void {
		$this->assert_every_control_refuses(
			$this->user_with_membership( RolesAndCapabilities::ROLE_SECRETARY, $this->clinic_a ),
			'منشی'
		);
	}

	/** رد: پزشک. */
	public function test_refuse_doctor(): void {
		$this->assert_every_control_refuses(
			$this->user_with_membership( RolesAndCapabilities::ROLE_DOCTOR, $this->clinic_a ),
			'پزشک'
		);
	}

	/** رد: دستیار (نقشِ عضویتِ assistant). */
	public function test_refuse_assistant(): void {
		$this->assert_every_control_refuses( $this->user_with_membership( 'assistant', $this->clinic_a ), 'دستیار' );
	}

	/** رد: مدیرِ مطبی دیگر روی این مطب. */
	public function test_refuse_manager_of_another_practice(): void {
		$manager_b = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_b );

		self::assertTrue(
			PracticeSettingsAuthority::may_change( $manager_b, $this->clinic_b ),
			'پیش‌شرط: همین کاربر برای مطبِ خودش مجاز است'
		);
		$this->assert_every_control_refuses( $manager_b, 'مدیرِ مطبی دیگر' );
	}

	/** رد: کاربرِ بدون مطب (بدونِ هیچ عضویتی). */
	public function test_refuse_user_without_any_practice(): void {
		$outsider = self::factory()->user->create( array( 'role' => RolesAndCapabilities::ROLE_MANAGER ) );

		self::assertSame(
			array(),
			App::membership_service()->active_memberships_for_user( $outsider ),
			'پیش‌شرط: این کاربر هیچ عضویتِ فعالی ندارد'
		);
		$this->assert_every_control_refuses( $outsider, 'کاربرِ بدون مطب' );
	}

	/** رد: مدیرِ ساختمان پزشکان، حتی وقتی در همین مطب عضویتِ فعال هم دارد. */
	public function test_refuse_medical_building_manager_even_with_clinic_membership(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		$this->make_building_manager( $manager );

		global $wpdb;
		self::assertNotSame(
			array(),
			App::membership_service()->active_membership_for( $this->clinic_a, $manager ),
			'پیش‌شرط: عضویتِ فعالِ همین مطب برقرار است'
		);
		// --- TEMP DEBUG ---
		global $wpdb;
		$t = App::db()->table( 'cpms_organization_memberships' );
		$this->assert_every_control_refuses( $manager, 'مدیرِ ساختمان پزشکان' );
	}

	/** رد: عضویتِ غیرفعال (تعلیق‌شده) — «عضویت فعال» شرطِ صریحِ مالک است. */
	public function test_refuse_suspended_membership(): void {
		$manager      = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		$membership   = App::membership_service()->active_membership_for( $this->clinic_a, $manager );
		$membershipId = (int) ( $membership['id'] ?? 0 );
		self::assertGreaterThan( 0, $membershipId, 'پیش‌شرط: عضویتِ پایدار ساخته شده است' );
		App::membership_service()->suspend_membership( $membershipId );

		self::assertEmpty(
			App::membership_service()->active_membership_for( $this->clinic_a, $manager ),
			'پیش‌شرط: عضویتِ فعالی باقی نمانده است'
		);
		$this->assert_every_control_refuses( $manager, 'عضویتِ تعلیق‌شده' );
	}

	/** رد: عضویتِ فعال هست ولی اختیارِ پیکربندی صریحاً سلب شده است. */
	public function test_refuse_when_configuration_right_is_explicitly_denied(): void {
		$manager      = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		$membership   = App::membership_service()->active_membership_for( $this->clinic_a, $manager );
		$membershipId = (int) ( $membership['id'] ?? 0 );
		self::assertGreaterThan( 0, $membershipId );
		App::membership_service()->set_capability( $membershipId, RolesAndCapabilities::CONFIG, 'deny' );

		self::assertFalse(
			App::authorization_service()->can( $manager, $this->clinic_a, RolesAndCapabilities::CONFIG ),
			'پیش‌شرط: اختیارِ پیکربندی صریحاً سلب شده است'
		);
		$this->assert_every_control_refuses( $manager, 'سلبِ صریحِ اختیارِ پیکربندی' );
	}

	/** رد: کاربرِ ناشناس (شناسهٔ صفر). */
	public function test_refuse_anonymous_actor(): void {
		self::assertFalse( PracticeSettingsAuthority::may_change( 0, $this->clinic_a ), 'کاربرِ ناشناس نباید مجاز باشد' );
		$this->assert_every_control_refuses( 0, 'کاربرِ ناشناس' );
	}

	// =====================================================================
	// «مالی» برای مدیر فقط‌خواندنی می‌ماند (تصمیمِ صریحِ مالک)
	// =====================================================================

	/**
	 * نوشتن‌های مالی همچنان برای مدیر بسته است: ذخیرهٔ کران‌های گزارش هیچ اختیارِ
	 * مالیِ نوشتنی به او نمی‌دهد و فهرستِ اختیارهای نوشتنیِ مدیر دست‌نخورده می‌ماند.
	 */
	public function test_finance_writes_remain_denied_to_the_practice_manager(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		PracticeReportSettingsService::for_clinic( $this->clinic_a )->save(
			$manager,
			$this->clinic_a,
			array( 'max_range_days' => 45 )
		);

		foreach ( array( 'cpms_invoice_create', 'cpms_invoice_adjust', 'cpms_invoice_void', 'cpms_payment_create', 'cpms_payment_void', 'cpms_payment_refund' ) as $cap ) {
			self::assertNotContains(
				$cap,
				RolesAndCapabilities::MANAGER_CAPS,
				'نقشِ مدیر نباید اختیارِ نوشتنِ مالی داشته باشد: ' . $cap
			);
		}

		self::assertFalse(
			App::authorization_service()->can( $manager, $this->clinic_a, 'cpms_invoice_create' ),
			'مدیر نباید بتواند فاکتور بسازد'
		);
		self::assertFalse(
			App::authorization_service()->can( $manager, $this->clinic_a, 'cpms_payment_create' ),
			'مدیر نباید بتواند پرداخت ثبت کند'
		);
	}

	/** جمع‌های دوره در «مالی» هیچ هویتِ بیماری برنمی‌گرداند. */
	public function test_aggregate_report_rows_never_carry_patient_identity(): void {
		$dirty = array(
			'patient_name'  => 'بیمار نمونه',
			'patient_id'    => 7,
			'mrn'           => 'M-1',
			'national_id'   => '0012345678',
			'mobile'        => '09120000000',
			'full_name'     => 'نام کامل',
			'first_name'    => 'نام',
			'last_name'     => 'نام خانوادگی',
			'total'         => 120000,
			'payment_count' => 3,
		);

		$clean = PracticeReportSettingsService::without_patient_identity( $dirty );

		foreach ( array( 'patient_name', 'patient_id', 'mrn', 'national_id', 'mobile', 'full_name', 'first_name', 'last_name' ) as $key ) {
			self::assertArrayNotHasKey( $key, $clean, 'هویتِ بیمار نباید در جمعِ دوره بماند: ' . $key );
		}
		self::assertSame( 120000, $clean['total'], 'عددِ تجمیعی باید دست‌نخورده بماند' );
		self::assertSame( 3, $clean['payment_count'], 'شمارش باید دست‌نخورده بماند' );

		$nested = PracticeReportSettingsService::without_patient_identity( array( 'rows' => array( $dirty ) ) );
		self::assertArrayNotHasKey( 'national_id', $nested['rows'][0], 'پالایش باید بازگشتی باشد' );
	}

	// =====================================================================
	// اعتبارسنجیِ سرورور — «فقط زیرمجموعهٔ فهرستِ امنِ موجود»
	// =====================================================================

	/** نوعِ فایلِ بیرون از فهرستِ امن پذیرفته نمی‌شود — و هیچ چیزی نوشته نمی‌شود. */
	public function test_file_types_are_limited_to_the_existing_safe_list(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		self::assertSame(
			array(
				'application/pdf' => 'pdf',
				'image/jpeg'    => 'jpg',
				'image/png'      => 'png',
				'image/webp'     => 'webp',
			),
			PracticeFileSettingsService::safe_types(),
			'پیش‌شرط: فهرستِ امنِ موجود همان چهار نوع است'
		);

		$this->assert_validation_refused( $manager, array( 'types' => array( 'exe' ) ), 'نوعِ ناشناخته باید رد شود' );
		$this->assert_validation_refused( $manager, array( 'types' => array( 'svg' ) ), 'svg در فهرستِ امن نیست' );
		$this->assert_validation_refused( $manager, array( 'types' => array() ), 'فهرستِ خالی پذیرفته نیست' );

		self::assertSame(
			PracticeFileSettingsService::safe_types(),
			PracticeFileSettingsService::create()->allowed_types( $this->clinic_a ),
			'هیچ‌کدام از ورودی‌های ردشده نباید چیزی نوشته باشند'
		);
	}

	/** سقفِ بارگذاری به کران‌های مجاز محدود است و پیام، عددِ واقعی را می‌گوید. */
	public function test_upload_limit_is_bounded_and_the_message_names_the_real_limit(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );

		$this->assert_validation_refused(
			$manager,
			array( 'max_bytes' => PracticeFileSettingsService::MIN_BYTES - 1 ),
			'کمتر از کرانِ پایین پذیرفته نیست'
		);
		$this->assert_validation_refused(
			$manager,
			array( 'max_bytes' => PracticeFileSettingsService::MAX_BYTES + 1 ),
			'بیشتر از کرانِ بالا پذیرفته نیست'
		);

		// کوچک‌ترینِ «مقدارِ مطب» و «سقفِ میزبان» برنده است و محدودکننده نام برده می‌شود.
		$by_host = PracticeFileSettingsService::clamp_to_host( 50 * 1048576, 8 * 1048576 );
		self::assertSame( 8 * 1048576, (int) $by_host['bytes'], 'سقفِ میزبان باید برنده باشد' );
		self::assertSame( 'host', (string) $by_host['limited_by'], 'محدودکننده باید میزبان اعلام شود' );
		$message = PracticeFileSettingsService::limit_message( $by_host );
		self::assertStringContainsString( 'میزبان', $message, 'پیام باید بگوید میزبان محدود کرده است' );

		$by_practice = PracticeFileSettingsService::clamp_to_host( 4 * 1048576, 0 );
		self::assertSame( 4 * 1048576, (int) $by_practice['bytes'] );
		self::assertSame( 'practice', (string) $by_practice['limited_by'], 'بدونِ سقفِ میزبان، مقدارِ مطب حاکم است' );
		self::assertStringContainsString( '۴ مگابایت', PracticeFileSettingsService::limit_message( $by_practice ), 'پیام باید عددِ واقعی را بگوید' );
	}

	/** کران‌های «مالی» بیرون از بازه پذیرفته نمی‌شوند و چیزی نوشته نمی‌شود. */
	public function test_report_bounds_are_validated_server_side(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		$service = PracticeReportSettingsService::for_clinic( $this->clinic_a );

		$before = $service->current();

		foreach ( array(
			array( 'max_range_days' => 0 ),
			array( 'max_range_days' => 367 ),
			array( 'export_max_rows' => 99 ),
			array( 'export_max_rows' => 100001 ),
			array( 'export_retention_days' => 0 ),
			array( 'export_retention_days' => 31 ),
		) as $input ) {
			$refused = false;
			try {
				$service->save( $manager, $this->clinic_a, $input );
			} catch ( PracticeSettingsException $e ) {
				$refused = true;
				self::assertSame( PracticeSettingsException::VALIDATION_FAILED, $e->error_code() );
			}
			self::assertTrue( $refused, 'ورودیِ بیرون از بازه باید رد شود: ' . wp_json_encode( $input ) );
		}

		self::assertSame( $before, $service->current(), 'هیچ‌کدام از ورودی‌های ردشده نباید چیزی نوشته باشند' );
	}

	// =====================================================================
	// اجرای واقعی — تنظیمِ ذخیره‌شده واقعاً اعمال می‌شود
	// =====================================================================

	/**
	 * سقفِ ذخیره‌شدهٔ مطب در مسیرِ واقعیِ بارگذاری اعمال می‌شود: فایلِ بزرگ‌تر از
	 * سقفِ مطب رد و فایلِ کوچک‌تر پذیرفته می‌شود، با کد و پیامِ موجود.
	 */
	public function test_saved_practice_limit_is_enforced_by_the_real_upload_path(): void {
		$manager = $this->user_with_membership( RolesAndCapabilities::ROLE_MANAGER, $this->clinic_a );
		// بارگذار باید واقعاً مجوزِ cpms_file_upload داشته باشد؛ مدیرِ مطب این اختیار را
		// ندارد و سرویس عمداً با پاسخِ «یافت نشد» رد می‌کند. پس سقف را مدیر تعیین می‌کند
		// و بارگذاری را پزشکِ همان مطب انجام می‌دهد.
		$uploader = $this->user_with_membership( RolesAndCapabilities::ROLE_DOCTOR, $this->clinic_a );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic_a ) );

		self::assertTrue(
			App::authorization_service()->can( $uploader, $this->clinic_a, RolesAndCapabilities::FILE_UPLOAD ),
			'پیش‌شرط: بارگذار اختیارِ scoped بارگذاری دارد'
		);

		PracticeFileSettingsService::create()->save(
			$manager,
			$this->clinic_a,
			array(
				'max_bytes' => 1048576,
				'types'     => array( 'pdf' ),
			)
		);

		$patient = $this->create_patient( $this->clinic_a );

		// کوچک‌تر از سقف و با نوعِ مجاز → پذیرفته.
		$accepted = $this->upload( $uploader, $patient, 'small.pdf', "%PDF-1.4\n" . str_repeat( 'a', 2048 ) );
		self::assertSame( 201, $accepted['status'], 'فایلِ کوچکِ با نوعِ مجاز باید پذیرفته شود' );

		// بزرگ‌تر از سقفِ مطب → رد، با همان کدِ موجود.
		$too_big = $this->upload( $uploader, $patient, 'big.pdf', "%PDF-1.4\n" . str_repeat( 'b', 1048576 + 4096 ) );
		self::assertSame( 400, $too_big['status'], 'فایلِ بزرگ‌تر از سقفِ مطب باید رد شود' );
		self::assertSame( 'CLINIC_FILE_INVALID', $too_big['code'], 'کدِ خطا باید همان کدِ موجود بماند' );

		// نوعی که مدیر انتخاب نکرده → رد در سرور، حتی با MIME درست.
		$wrong_type = $this->upload( $uploader, $patient, 'pic.png', $this->png_bytes() );
		self::assertSame( 400, $wrong_type['status'], 'نوعِ خارج از انتخابِ مطب باید در سرور رد شود' );
		self::assertSame( 'CLINIC_FILE_INVALID', $wrong_type['code'] );
	}

	// =====================================================================
	// کمک‌کارها
	// =====================================================================

	/**
	 * هر سه کنترل باید این کاربر را رد کنند و هیچ مقداری ننویسند.
	 */
	private function assert_every_control_refuses( int $actor, string $who ): void {
		$files  = PracticeFileSettingsService::create();
		$report = PracticeReportSettingsService::for_clinic( $this->clinic_a );

		$before_max   = $files->practice_max_bytes( $this->clinic_a );
		$before_types = $files->allowed_types( $this->clinic_a );
		$before_rep   = $report->current();
		$before_logo  = $this->stored_logo_key( $this->clinic_a );

		self::assertFalse(
			PracticeSettingsAuthority::may_change( $actor, $this->clinic_a ),
			'این کاربر نباید مجاز باشد: ' . $who
		);

		$clinic_a = $this->clinic_a;
		$cases    = array(
			'پرونده و فایل‌ها' => static fn() => $files->save( $actor, $clinic_a, array( 'max_bytes' => 5 * 1048576 ) ),
			'نوع‌های فایل'    => static fn() => $files->save( $actor, $clinic_a, array( 'types' => array( 'pdf' ) ) ),
			'مالی'            => static fn() => $report->save( $actor, $clinic_a, array( 'max_range_days' => 11 ) ),
			'ظاهر'            => static fn() => ClinicLogoService::create()->save_upload( $actor, $clinic_a, array() ),
			'برداشتنِ نشان'   => static fn() => ClinicLogoService::create()->remove( $actor, $clinic_a ),
		);

		foreach ( $cases as $label => $call ) {
			$refused = false;
			$code    = '';
			try {
				$call();
			} catch ( PracticeSettingsException $e ) {
				$refused = true;
				$code    = $e->error_code();
			}
			self::assertTrue( $refused, 'باید رد شود — ' . $who . ' / ' . $label );
			self::assertContains(
				$code,
				array(
					PracticeSettingsException::PERMISSION_DENIED,
					PracticeSettingsException::AUTH_REQUIRED,
					PracticeSettingsException::SCOPE_REQUIRED,
				),
				'کدِ رد باید یکی از کدهای مجوز باشد — ' . $who . ' / ' . $label . ' (دریافت شد: ' . $code . ')'
			);
		}

		self::assertSame( $before_max, $files->practice_max_bytes( $this->clinic_a ), 'نباید چیزی نوشته شده باشد — ' . $who );
		self::assertSame( $before_types, $files->allowed_types( $this->clinic_a ), 'نباید چیزی نوشته شده باشد — ' . $who );
		self::assertSame( $before_rep, $report->current(), 'نباید چیزی نوشته شده باشد — ' . $who );
		self::assertSame( $before_logo, $this->stored_logo_key( $this->clinic_a ), 'نباید نشانی نوشته شده باشد — ' . $who );
	}

	/** کلیدِ نشانِ ذخیره‌شدهٔ همین مطب — از کارخانهٔ تنظیمات، با Clinicِ صریح. */
	private function stored_logo_key( int $clinic_id ): string {
		$stored = App::settingsFactory()->forClinic( $clinic_id )->get( ClinicLogoService::SETTING_KEY, '' );

		return is_string( $stored ) ? $stored : '';
	}

	private function assert_validation_refused( int $actor, array $input, string $why ): void {
		$refused = false;
		$code    = '';
		try {
			PracticeFileSettingsService::create()->save( $actor, $this->clinic_a, $input );
		} catch ( PracticeSettingsException $e ) {
			$refused = true;
			$code    = $e->error_code();
		}
		self::assertTrue( $refused, $why );
		self::assertSame( PracticeSettingsException::VALIDATION_FAILED, $code, 'کد باید خطای اعتبارسنجی باشد — ' . $why );
	}

	private function create_organization(): int {
		global $wpdb;
		$now    = App::db()->nowUtcSql();
		$unique = bin2hex( random_bytes( 4 ) );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
				 VALUES (%s, %s, %s, %s, %s)',
				'P2 Org ' . $unique,
				'p2-org-' . $unique,
				'active',
				$now,
				$now
			)
		);
		$id = (int) $wpdb->insert_id;
		self::assertGreaterThan( 0, $id, 'پیش‌شرط: Organization صریح' );

		return $id;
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
				'P2 Clinic ' . $tag . ' ' . $unique,
				'p2-clinic-' . strtolower( $tag ) . '-' . $unique,
				'Asia/Tehran',
				$now,
				$now
			)
		);
		$id = (int) $wpdb->insert_id;
		self::assertGreaterThan( 1, $id, 'پیش‌شرط: شناسهٔ پویای مطب (هرگز Clinic ۱)' );
		App::resetScope();

		return $id;
	}

	private function user_with_membership( string $role_key, int $clinic_id ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		if ( RolesAndCapabilities::ROLE_MANAGER === $role_key ) {
			// نقشِ وردپرسیِ متناظر هم داده می‌شود تا «مدیرِ مطب» واقعی باشد.
			( new \WP_User( $user_id ) )->set_role( RolesAndCapabilities::ROLE_MANAGER );
		}
		$membership_id = App::membership_service()->create_membership( $clinic_id, $user_id, $role_key );
		self::assertGreaterThan( 0, $membership_id, 'پیش‌شرط: عضویتِ پایدار' );

		return $user_id;
	}

	/**
	 * کاربر را مدیرِ فعالِ ساختمان پزشکان می‌کند — در همان جدولی که
	 * `PracticeSettingsAuthority::is_building_manager()` می‌خواند
	 * (`cpms_organization_memberships` با role_key='organization_manager' و status='active').
	 */
	private function make_building_manager( int $user_id ): void {
		global $wpdb;
		$table = App::db()->table( 'cpms_organization_memberships' );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $table . ' (organization_id, wp_user_id, role_key, status, created_at, updated_at)
				 VALUES (%d, %d, %s, %s, %s, %s)',
				$this->org_id,
				$user_id,
				'organization_manager',
				'active',
				App::db()->nowUtcSql(),
				App::db()->nowUtcSql()
			)
		);

		self::assertSame( '', (string) $wpdb->last_error, 'پیش‌شرط: درجِ مدیرِ ساختمان بدونِ خطا' );
		self::assertNotSame(
			array(),
			App::db()->fetch_all_strict(
				'SELECT id FROM ' . $table . ' WHERE wp_user_id = %d AND role_key = %s AND status = %s LIMIT 1',
				array( $user_id, 'organization_manager', 'active' )
			),
			'پیش‌شرط: عضویتِ فعالِ مدیرِ ساختمان پزشکان پایدار است'
		);
	}

	private function create_patient( int $clinic_id ): int {
		global $wpdb;
		$now    = App::db()->nowUtcSql();
		$unique = bin2hex( random_bytes( 4 ) );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
					 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
				 VALUES (%d, %s, %s, %s, %s, %s, %s, %s)',
				$clinic_id,
				'P2-' . $unique,
				'بیمار',
				'آزمایشی',
				'0912' . str_pad( (string) random_int( 0, 9999999 ), 7, '0', STR_PAD_LEFT ),
				'active',
				$now,
				$now
			)
		);
		$id = (int) $wpdb->insert_id;
		self::assertGreaterThan( 0, $id, 'پیش‌شرط: بیمارِ پویا' );

		return $id;
	}

	/** بارگذاریِ واقعی از مسیرِ سرویسِ فایل، با همان قراردادِ خطا. */
	private function upload( int $actor, int $patient_id, string $name, string $bytes ): array {
		$tmp = wp_tempnam( $name );
		file_put_contents( $tmp, $bytes );
		$svc = App::medicalFileService();
		$file = array(
			'name'     => $name,
			'type'     => '',
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $bytes ),
		);

		try {
			App::medicalFileService()->upload(
				$actor,
				$file,
				$patient_id,
				null,
				'other',
				'patient_visible'
			);
			$result = array(
				'status' => 201,
				'code'   => '',
			);
		} catch ( \ClinicCore\Application\Clinical\ClinicalException $e ) {
			$result = array(
				'status' => $e->httpStatus,
				'code'   => $e->errorCode,
			);
		} finally {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp );
			}
		}

		return $result;
	}

	private function png_bytes(): string {
		// یک PNG معتبرِ ۱×۱ پیکسل.
		return base64_decode(
			'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
			true
		);
	}
}
