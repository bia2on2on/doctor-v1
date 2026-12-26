<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Appearance\ClinicLogoService;
use ClinicCore\Application\Clinical\PracticeFileSettingsService;
use ClinicCore\Application\Finance\PracticeReportSettingsService;
use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Application\Settings\PracticeSettingsException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Settings\Settings;
use Throwable;

/**
 * کنترل‌های نوشتنیِ «پرونده و فایل‌ها»، «مالی» و «ظاهر» در هابِ تنظیمات.
 *
 * تا امروز این سه بخش فقط‌خواندنی بودند (`MenuNavigation::settings()`، افزودهٔ ۰۲۴):
 * «محدودیت فعلی فایل … را ببینید». این کلاس همان بخش‌ها را — و فقط همان‌ها را —
 * نوشتنی می‌کند و منطقش بیرون از فایل‌های مشترک می‌ماند.
 *
 * قواعدِ این کلاس:
 *  - هیچ `$_GET`ی خوانده نمی‌شود: بخش، مطب و کاربرِ جاری از قبل توسطِ هابِ تنظیمات
 *    (`AdminClinicSelector::establish`) مجاز و به اینجا داده شده‌اند. پس این فایل نه
 *    به استثنای سبک‌نویسی نیاز دارد و نه Clinicی حدس می‌زند.
 *  - نوشتن فقط از مسیرِ `admin_post` با nonce (`check_admin_referer`) و سپس همان
 *    دروازهٔ `PracticeSettingsAuthority` (عضویت فعال + CONFIG همین مطب + مجوزِ
 *    سه‌مرحله‌ای + سدِ بازیابی).
 *  - هر خروجی escape می‌شود و هر عدد با `PersianDigits` فارسی می‌شود.
 */
final class PracticeSettingsP2 {

	/** بخش‌هایی که این کلاس مالکِ رندر و ذخیرهٔ آن‌هاست. */
	public const SECTIONS = array( 'files', 'fees', 'appearance' );

	/** نامِ اکشنِ admin_post (پیشوندِ مجازِ افزونه). */
	public const ACTION = 'cpms_practice_settings_p2';

	/** فیلدِ مخفیِ تشخیصِ فرم. */
	public const FIELD = 'cpms_p2_section';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_save' ) );
	}

	/** آیا این بخش را این کلاس رندر می‌کند؟ */
	public static function handles( string $section ): bool {
		return in_array( $section, self::SECTIONS, true );
	}

	/** آدرسِ بازگشت پس از ذخیره. */
	public static function section_url( string $section, int $clinic_id ): string {
		return add_query_arg(
			array(
				'page'      => 'cpms-settings',
				'section'   => $section,
				'clinic_id' => $clinic_id,
			),
			admin_url( 'admin.php' )
		);
	}

	// ================= رندر =================

	/**
	 * بدنهٔ یکی از سه بخش.
	 *
	 * @param string $section       files | fees | appearance
	 * @param int    $clinic_id     Clinicِ **مجاز** که هابِ تنظیمات ساخته است
	 * @param int    $actor_user_id کاربرِ واردشدهٔ همان درخواست
	 */
	public static function render( string $section, int $clinic_id, int $actor_user_id ): void {
		if ( ! self::handles( $section ) || $clinic_id <= 0 ) {
			return;
		}

		$may_change = PracticeSettingsAuthority::may_change( $actor_user_id, $clinic_id );

		if ( ! $may_change ) {
			echo '<div class="notice notice-info inline" data-cpms-p2-denied><p>';
			echo esc_html( 'تغییر این تنظیم فقط برای مدیرِ همین مطب با عضویت فعال و اختیار پیکربندی مجاز است. مقادیر فعلی در ادامه فقط نمایش داده می‌شوند.' );
			echo '</p></div>';
		}

		if ( 'files' === $section ) {
			self::render_files( $clinic_id, $may_change );
		} elseif ( 'fees' === $section ) {
			self::render_fees( $clinic_id, $actor_user_id, $may_change );
		} else {
			self::render_appearance( $clinic_id, $may_change );
		}
	}

	// ---- پرونده و فایل‌ها ----

	private static function render_files( int $clinic_id, bool $may_change ): void {
		$service   = PracticeFileSettingsService::create();
		$effective = $service->effective_max_bytes( $clinic_id );
		$practice  = $service->practice_max_bytes( $clinic_id );
		$allowed   = $service->allowed_types( $clinic_id );
		$host      = PracticeFileSettingsService::host_limits();

		echo '<h2>پرونده و فایل‌ها</h2>';
		echo '<p class="description">' . esc_html( 'سقفِ حجم و نوع‌های مجازِ فایلِ پروندهٔ بیمار، برای همین مطب. سقفِ مؤثر همیشه کوچک‌ترِ مقدارِ مطب و سقفِ میزبان است.' ) . '</p>';

		echo '<table class="form-table" role="presentation" data-cpms-p2-files>';
		echo '<tr><th>' . esc_html( 'سقفِ مؤثرِ آپلود' ) . '</th><td><strong data-cpms-p2-effective>';
		echo esc_html( PracticeFileSettingsService::format_mb( (int) $effective['bytes'] ) );
		echo '</strong> ';
		echo esc_html( '(' . PersianDigits::format_int( (int) $effective['bytes'] ) . ' بایت)' );
		if ( 'host' === $effective['limited_by'] ) {
			echo '<p class="description" data-cpms-p2-limited-by="host">';
			echo esc_html( 'این سقف را میزبانِ سامانه تعیین می‌کند (upload_max_filesize / post_max_size) و افزونه آن را تغییر نمی‌دهد.' );
			echo '</p>';
		}
		echo '</td></tr>';

		$host_upload = null === $host['upload'] ? 'نامشخص' : ( 0 === $host['upload'] ? 'بی‌سقف' : PracticeFileSettingsService::format_mb( (int) $host['upload'] ) );
		$host_post   = null === $host['post'] ? 'نامشخص' : ( 0 === $host['post'] ? 'بی‌سقف' : PracticeFileSettingsService::format_mb( (int) $host['post'] ) );
		echo '<tr><th>' . esc_html( 'سقفِ میزبان' ) . '</th><td data-cpms-p2-host>';
		echo esc_html( 'upload_max_filesize = ' . $host_upload . ' — post_max_size = ' . $host_post );
		echo '</td></tr>';
		echo '</table>';

		if ( ! $may_change ) {
			echo '<p data-cpms-p2-readonly-types>' . esc_html( 'نوع‌های مجاز: ' . implode( '، ', array_values( $allowed ) ) ) . '</p>';

			return;
		}

		self::open_form( 'files', $clinic_id );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th><label for="cpms_p2_max_mb">' . esc_html( 'سقفِ حجمِ انتخابیِ مطب (مگابایت)' ) . '</label></th><td>';
		echo '<input type="number" min="1" max="64" step="1" id="cpms_p2_max_mb" name="cpms_p2_max_mb" value="';
		echo esc_attr( (string) max( 1, (int) round( $practice / 1048576 ) ) );
		echo '" class="small-text" />';
		echo '<p class="description">' . esc_html( 'اگر میزبان سقفِ کمتری داشته باشد، همان سقفِ کمتر اعمال می‌شود و در پیامِ خطا نام برده می‌شود.' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th>' . esc_html( 'نوع‌های مجاز' ) . '</th><td><fieldset data-cpms-p2-types>';
		foreach ( PracticeFileSettingsService::TYPE_LABELS as $extension => $label ) {
			$mime    = array_search( $extension, PracticeFileSettingsService::safe_types(), true );
			$checked = false !== $mime && isset( $allowed[ (string) $mime ] );
			$id      = 'cpms_p2_type_' . $extension;
			echo '<label for="' . esc_attr( $id ) . '" style="margin-inline-end:1em">';
			echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="cpms_p2_types[]" value="' . esc_attr( $extension ) . '" ' . checked( $checked, true, false ) . ' /> ';
			echo esc_html( $label . ' (' . $extension . ')' );
			echo '</label>';
		}
		echo '<p class="description">' . esc_html( 'فقط زیرمجموعهٔ همین فهرستِ امن پذیرفته می‌شود؛ نوعِ تازه‌ای افزوده نمی‌شود و محتوای فایل همچنان با finfo بررسی می‌شود.' ) . '</p>';
		echo '</fieldset></td></tr>';
		echo '</table>';
		self::close_form( 'ذخیرهٔ تنظیم فایل‌ها', true );
	}

	// ---- مالی ----

	private static function render_fees( int $clinic_id, int $actor_user_id, bool $may_change ): void {
		$service = PracticeReportSettingsService::for_clinic( $clinic_id );
		$current = $service->current();

		echo '<h2>مالی</h2>';
		echo '<p class="description">' . esc_html( 'مرزهای گزارش‌گیری و خروجیِ این مطب. ثبتِ فاکتور، پرداخت و تعرفه در همین صفحه انجام نمی‌شود؛ مالی برای نقشِ مدیر فقط‌خواندنی است.' ) . '</p>';

		// نمای فقط‌خواندنی: مجموع‌های دوره، بدونِ نامِ بیمار (ReportService، قراردادِ D-8).
		echo '<h3>' . esc_html( 'مجموع‌های این ماه (بدونِ نامِ بیمار)' ) . '</h3>';
		$from   = gmdate( 'Y-m-01' );
		$to     = gmdate( 'Y-m-d' );
		$totals = array();
		foreach ( PracticeReportSettingsService::AGGREGATE_TYPES as $type ) {
			$totals[ $type ] = $service->period_totals( $actor_user_id, $type, $from, $to );
		}
		echo '<table class="widefat striped" data-cpms-p2-totals><tbody>';
		foreach ( $totals as $type => $result ) {
			$label = self::aggregate_label( (string) $type );
			echo '<tr><th>' . esc_html( $label ) . '</th><td>';
			if ( isset( $result['error'] ) ) {
				echo '<em>' . esc_html( 'در دسترس نیست' ) . '</em>';
			} else {
				echo '<code>' . esc_html( (string) wp_json_encode( $result, JSON_UNESCAPED_UNICODE ) ) . '</code>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		if ( ! $may_change ) {
			echo '<p data-cpms-p2-readonly-reports>' . esc_html(
				'سقفِ بازهٔ گزارش: ' . PersianDigits::format_int( (int) $current[ PracticeReportSettingsService::KEY_MAX_RANGE_DAYS ]['value'] ) . ' روز — '
				. 'سقفِ ردیفِ خروجی: ' . PersianDigits::format_int( (int) $current[ PracticeReportSettingsService::KEY_EXPORT_MAX_ROWS ]['value'] ) . ' — '
				. 'نگهداریِ فایلِ خروجی: ' . PersianDigits::format_int( (int) $current[ PracticeReportSettingsService::KEY_EXPORT_RETENTION_DAYS ]['value'] ) . ' روز'
			) . '</p>';

			return;
		}

		self::open_form( 'fees', $clinic_id );
		echo '<table class="form-table" role="presentation">';
		$rows = array(
			array( 'max_range_days', 'بیشترین بازهٔ گزارش (روز)', PracticeReportSettingsService::KEY_MAX_RANGE_DAYS ),
			array( 'export_max_rows', 'بیشترین ردیفِ یک خروجی', PracticeReportSettingsService::KEY_EXPORT_MAX_ROWS ),
			array( 'export_retention_days', 'نگهداریِ فایلِ خروجی (روز)', PracticeReportSettingsService::KEY_EXPORT_RETENTION_DAYS ),
		);
		foreach ( $rows as $row ) {
			list( $field, $label, $key ) = $row;
			$meta                        = $current[ $key ];
			$id                          = 'cpms_p2_' . $field;
			echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<input type="number" id="' . esc_attr( $id ) . '" name="cpms_p2_' . esc_attr( $field ) . '" value="' . esc_attr( (string) $meta['value'] ) . '" min="' . esc_attr( (string) $meta['min'] ) . '" max="' . esc_attr( (string) $meta['max'] ) . '" class="small-text" />';
			echo '<p class="description">' . esc_html( 'بازهٔ مجاز: ' . PersianDigits::format_int( (int) $meta['min'] ) . ' تا ' . PersianDigits::format_int( (int) $meta['max'] ) ) . '</p>';
			echo '</td></tr>';
		}
		// 067 — واحدِ نمایشِ مبلغ («ui.currency»): فقط نمایش و ورودیِ فرم را عوض
		// می‌کند؛ مبلغِ ذخیره‌شده و payloadهای REST ریال می‌مانند (۱ تومان = ۱۰ ریال).
		$unit_raw = '';
		try {
			$unit_raw = (string) App::settingsFactory()->forClinic( $clinic_id )->get( 'ui.currency' );
		} catch ( \Throwable ) {
			$unit_raw = '';
		}
		$unit = 'toman' === $unit_raw ? 'toman' : 'rial';
		echo '<tr><th><label for="cpms_p2_currency_rial">واحد نمایش مبالغ</label></th><td><fieldset>';
		echo '<label for="cpms_p2_currency_rial" style="margin-inline-end:1em">';
		echo '<input type="radio" id="cpms_p2_currency_rial" name="cpms_p2_currency" value="rial" ' . checked( 'rial', $unit, false ) . ' /> ریال</label> ';
		echo '<label for="cpms_p2_currency_toman">';
		echo '<input type="radio" id="cpms_p2_currency_toman" name="cpms_p2_currency" value="toman" ' . checked( 'toman', $unit, false ) . ' /> تومان</label>';
		echo '<p class="description">' . esc_html( 'نمایش و ورودِ مبالغ در صفحه‌های مالی و اسناد چاپی همین مطب. مبلغِ ذخیره‌شده و خروجیِ سامانه به ریال می‌ماند؛ ۱ تومان = ۱۰ ریال.' ) . '</p>';
		echo '</fieldset></td></tr>';
		echo '</table>';
		self::close_form( 'ذخیرهٔ تنظیم مالی', true );
	}

	// ---- ظاهر ----

	private static function render_appearance( int $clinic_id, bool $may_change ): void {
		$logos    = ClinicLogoService::create();
		$has_logo = $logos->has_logo( $clinic_id );
		$bytes    = $has_logo ? $logos->read( $clinic_id ) : null;

		echo '<h2>ظاهر</h2>';
		echo '<p class="description">' . esc_html( 'نشانِ (لوگوی) همین مطب. انتخابِ پوسته و رنگ در این نسخه ساخته نشده و به‌عنوان «بدهی» ثبت شده است.' ) . '</p>';

		echo '<table class="form-table" role="presentation" data-cpms-p2-appearance>';
		echo '<tr><th>' . esc_html( 'نشانِ فعلی' ) . '</th><td>';
		if ( null !== $bytes && '' !== $bytes ) {
			// پیش‌نمایش از مسیرِ محافظت‌شدهٔ REST خوانده می‌شود، نه با data-URI: هم
			// بایت‌های تصویر در HTML صفحه درج نمی‌شود و هم همان مجوزِ همین بخش
			// (عضویت فعال + CONFIG همین مطب + nonce) روی خواندن هم اعمال می‌شود.
			echo '<img data-cpms-p2-logo src="' . esc_url( self::logo_url( $clinic_id ) ) . '" alt="' . esc_attr( 'نشانِ مطب' ) . '" style="max-height:64px;background:#fff;padding:4px;border:1px solid #c3c4c7" />';
			echo '<p class="description" data-cpms-p2-logo-meta>' . esc_html( self::logo_meta( $bytes ) ) . '</p>';
		} else {
			echo '<span data-cpms-p2-logo-empty>' . esc_html( 'هنوز نشانی ثبت نشده است.' ) . '</span>';
		}
		echo '</td></tr>';
		echo '</table>';

		if ( ! $may_change ) {
			return;
		}

		self::open_form( 'appearance', $clinic_id, true );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th><label for="cpms_p2_logo">' . esc_html( 'بارگذاری نشان' ) . '</label></th><td>';
		echo '<input type="file" id="cpms_p2_logo" name="cpms_p2_logo" accept="image/jpeg,image/png,image/webp" />';
		echo '<p class="description">' . esc_html( 'فقط JPEG، PNG یا WebP تا ' . ClinicLogoService::MAX_BYTES / 1048576 . ' مگابایت؛ نوع از محتوای فایل تشخیص داده می‌شود، نه از نام آن. SVG پذیرفته نمی‌شود.' ) . '</p>';
		echo '</td></tr>';
		if ( $has_logo ) {
			echo '<tr><th>' . esc_html( 'برداشتن نشان' ) . '</th><td>';
			echo '<label for="cpms_p2_logo_remove"><input type="checkbox" id="cpms_p2_logo_remove" name="cpms_p2_logo_remove" value="1" /> ' . esc_html( 'نشانِ فعلی برداشته شود' ) . '</label>';
			echo '</td></tr>';
		}
		echo '</table>';
		self::close_form( 'ذخیرهٔ ظاهر' );
	}

	// ---- اجزای مشترکِ فرم ----

	private static function open_form( string $section, int $clinic_id, bool $multipart = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $multipart ? ' enctype="multipart/form-data"' : '' ) . ' data-cpms-p2-form="' . esc_attr( $section ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( $section ) . '" />';
		echo '<input type="hidden" name="cpms_p2_clinic" value="' . esc_attr( (string) $clinic_id ) . '" />';
		wp_nonce_field( self::nonce_action( $section, $clinic_id ), 'cpms_p2_nonce' );
	}

	private static function close_form( string $label, bool $reset = false ): void {
		submit_button( $label );
		if ( $reset ) {
			// 067 — «بازنشانی به پیش‌فرض»: کلیدِ جدا با تأییدِ کاربر؛ در
			// handle_save به dispatch_reset می‌رود، نه به مسیرِ ذخیرهٔ عادی.
			echo '<button type="submit" name="cpms_p2_reset" value="1" class="button" onclick="return confirm(\'همهٔ مقادیر این بخش به پیش‌فرض برگردد؟\')">' . esc_html( 'بازنشانی به پیش‌فرض' ) . '</button>';
		}
		echo '</form>';
	}

	public static function nonce_action( string $section, int $clinic_id ): string {
		return self::ACTION . ':' . $section . ':' . $clinic_id;
	}

	/** نشانیِ خواندنِ نشان — مسیرِ محافظت‌شدهٔ REST، با nonce همین نشست. */
	public static function logo_url( int $clinic_id ): string {
		return add_query_arg(
			array( '_wpnonce' => wp_create_nonce( 'wp_rest' ) ),
			rest_url( 'clinic/v1/practice/logo/' . $clinic_id )
		);
	}

	/** «JPEG — ۳۲۰×۱۲۰ پیکسل — ۴۵ کیلوبایت» از خودِ بایت‌های تأییدشده. */
	private static function logo_meta( string $bytes ): string {
		$info = ClinicLogoService::inspect( $bytes );
		if ( null === $info ) {
			return 'تصویرِ ذخیره‌شده قابل خواندن نیست.';
		}

		$labels = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/webp' => 'WebP',
		);
		$mime   = (string) $info['mime'];
		$size   = strlen( $bytes );

		return sprintf(
			'%s — %s×%s پیکسل — %s',
			$labels[ $mime ] ?? $mime,
			PersianDigits::format_int( (int) $info['width'] ),
			PersianDigits::format_int( (int) $info['height'] ),
			PersianDigits::format_int( $size ) . ' بایت'
		);
	}

	private static function aggregate_label( string $type ): string {
		$labels = array(
			'revenue'         => 'درآمد',
			'payment_methods' => 'روش‌های پرداخت',
			'open_balances'   => 'مطالبات باقی‌مانده',
		);

		return $labels[ $type ] ?? $type;
	}

	// ================= ذخیره =================

	/**
	 * پردازشِ فرمِ هر سه بخش — admin_post.
	 *
	 * ترتیبِ تغییرناپذیر: nonce → کاربرِ واردشده → مطبِ مجاز → دروازهٔ اختیار →
	 * اعتبارسنجی → نوشتن. هر رد، هیچ نوشتنی ندارد.
	 */
	public static function handle_save(): void {
		// nonce پیش از هر خواندنی از $_POST بررسی می‌شود.
		if ( ! isset( $_POST[ self::FIELD ], $_POST['cpms_p2_clinic'], $_POST['cpms_p2_nonce'] ) ) {
			wp_die( esc_html( 'درخواست نامعتبر است' ), '', array( 'response' => 400 ) );
		}

		$section = sanitize_key( wp_unslash( (string) $_POST[ self::FIELD ] ) );
		$clinic  = (int) $_POST['cpms_p2_clinic'];
		$nonce   = sanitize_text_field( wp_unslash( (string) $_POST['cpms_p2_nonce'] ) );

		if ( ! self::handles( $section ) || $clinic <= 0 ) {
			wp_die( esc_html( 'درخواست نامعتبر است' ), '', array( 'response' => 400 ) );
		}
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $section, $clinic ) ) ) {
			wp_die( esc_html( 'اعتبارسنجی ناموفق؛ صفحه را دوباره باز کنید' ), '', array( 'response' => 403 ) );
		}

		$actor = get_current_user_id();
		if ( $actor <= 0 ) {
			wp_die( esc_html( 'احراز هویت لازم است' ), '', array( 'response' => 401 ) );
		}

		// مطب باید صریحاً برای همین کاربر مجاز باشد؛ عددِ فرم به‌تنهایی مجوز نیست.
		// AdminClinicSelector::establish وقتی clinic_id صریح می‌گیرد یا دقیقاً همان مطب
		// را برمی‌گرداند یا null؛ پس null بودن به‌تنهایی یعنی «مجاز نیست» و نیازی به
		// مقایسهٔ دوبارهٔ شناسه نیست.
		$scope = AdminClinicSelector::establish( $actor, $clinic, PracticeSettingsAuthority::CAPABILITY );
		if ( null === $scope ) {
			wp_die( esc_html( 'دسترسی لازم را برای این مطب ندارید' ), '', array( 'response' => 403 ) );
		}

		$notice = 'saved';
		try {
			// همهٔ خواندن‌های $_POST/$_FILES همین‌جا و **پس از** wp_verify_nonceِ بالا
			// انجام می‌شود (هم‌تابع بودن، شرطِ تشخیصِ nonce در WPCS است)؛
			// dispatch_save فقط آرایهٔ آماده می‌گیرد و خودش به درخواست دست نمی‌زند.
			$is_reset = isset( $_POST['cpms_p2_reset'] ) && '1' === (string) $_POST['cpms_p2_reset'];
			$input    = array();
			if ( 'files' === $section ) {
				if ( isset( $_POST['cpms_p2_max_mb'] ) ) {
					$input['max_bytes'] = (int) $_POST['cpms_p2_max_mb'] * 1048576;
				}
				$types          = isset( $_POST['cpms_p2_types'] ) && is_array( $_POST['cpms_p2_types'] )
					? map_deep( wp_unslash( $_POST['cpms_p2_types'] ), 'sanitize_key' )
					: array();
				$input['types'] = is_array( $types ) ? array_values( $types ) : array();
			} elseif ( 'fees' === $section ) {
				foreach ( array( 'max_range_days', 'export_max_rows', 'export_retention_days' ) as $field ) {
					if ( isset( $_POST[ 'cpms_p2_' . $field ] ) ) {
						$input[ $field ] = (int) $_POST[ 'cpms_p2_' . $field ];
					}
				}
				// 067 — واحدِ نمایشِ مبالغ؛ مقدارِ ناشناخته نادیده گرفته می‌شود.
				$input['currency'] = isset( $_POST['cpms_p2_currency'] ) ? sanitize_key( wp_unslash( (string) $_POST['cpms_p2_currency'] ) ) : '';
			} else {
				$input['remove'] = isset( $_POST['cpms_p2_logo_remove'] ) && '1' === (string) $_POST['cpms_p2_logo_remove'];
				$input['file']   = isset( $_FILES['cpms_p2_logo'] ) && is_array( $_FILES['cpms_p2_logo'] ) ? $_FILES['cpms_p2_logo'] : array();
			}

			if ( $is_reset ) {
				self::dispatch_reset( $section, $actor, $clinic );
			} else {
				self::dispatch_save( $section, $actor, $clinic, $input );
			}
		} catch ( PracticeSettingsException $e ) {
			$notice = 'error:' . rawurlencode( $e->getMessage() );
		} catch ( Throwable $e ) {
			$notice = 'error:' . rawurlencode( 'ذخیره انجام نشد' );
		}

		wp_safe_redirect( add_query_arg( 'cpms_p2_notice', $notice, self::section_url( $section, $clinic ) ) );
		exit;
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws PracticeSettingsException
	 */
	private static function dispatch_save( string $section, int $actor, int $clinic, array $input ): void {
		if ( 'files' === $section ) {
			PracticeFileSettingsService::create()->save( $actor, $clinic, $input );

			return;
		}

		if ( 'fees' === $section ) {
			PracticeReportSettingsService::for_clinic( $clinic )->save( $actor, $clinic, $input );
			// 067 — واحدِ نمایشِ مبلغ: کلیدِ «ui.currency» از همین فرم؛ نوشتن با
			// Setting Store (با Audit)؛ مقدارِ ناشناخته/خالی یعنی بدونِ تغییر.
			$currency = isset( $input['currency'] ) && is_string( $input['currency'] ) ? $input['currency'] : '';
			if ( 'rial' === $currency || 'toman' === $currency ) {
				App::settingsFactory()->forClinic( $clinic )->set( 'ui.currency', $currency, $actor );
			}

			return;
		}

		$logos = ClinicLogoService::create();
		if ( true === ( $input['remove'] ?? false ) ) {
			$logos->remove( $actor, $clinic );

			return;
		}
		$file = isset( $input['file'] ) && is_array( $input['file'] ) ? $input['file'] : array();
		$logos->save_upload( $actor, $clinic, $file );
	}

	/**
	 * 067 — «بازنشانی به پیش‌فرض» برای بخش‌هایِ فایل‌ها و مالی؛ همان nonce و
	 * همان دروازه‌هایِ handle_save. نوشتنِ مستقیم با set_many تا مقدارِ
	 * پیش‌فرضِ Settings::DEFAULTS عیناً برگردد (حتی وقتی کرانِ فرم از آن
	 * فراتر است)؛ واحدِ نمایشِ مبلغ هم به ریال برمی‌گردد.
	 *
	 * @throws PracticeSettingsException
	 */
	private static function dispatch_reset( string $section, int $actor, int $clinic ): void {
		if ( 'files' === $section ) {
			$safe      = PracticeFileSettingsService::safe_types();
			$all_types = array();
			foreach ( array_keys( PracticeFileSettingsService::TYPE_LABELS ) as $extension ) {
				if ( in_array( $extension, $safe, true ) ) {
					$all_types[] = $extension;
				}
			}
			App::settingsFactory()->forClinic( $clinic )->set_many(
				array(
					PracticeFileSettingsService::KEY_MAX_BYTES     => PracticeFileSettingsService::DEFAULT_MAX_BYTES,
					PracticeFileSettingsService::KEY_ALLOWED_TYPES => $all_types,
				),
				$actor
			);

			return;
		}

		if ( 'fees' === $section ) {
			App::settingsFactory()->forClinic( $clinic )->set_many(
				array(
					'reports.max_range_days'        => Settings::DEFAULTS['reports.max_range_days'],
					'reports.export_max_rows'       => Settings::DEFAULTS['reports.export_max_rows'],
					'reports.export_retention_days' => Settings::DEFAULTS['reports.export_retention_days'],
					'ui.currency'                   => Settings::DEFAULTS['ui.currency'],
				),
				$actor
			);

			return;
		}

		throw PracticeSettingsException::of(
			PracticeSettingsException::VALIDATION_FAILED,
			'این بخش پیش‌فرضِ بازنشانی ندارد',
			400
		);
	}

	/** پیامِ نتیجه پس از بازگشت از ذخیره (فقط‌خواندنی، بدونِ اثرِ جانبی). */
	public static function render_notice( string $notice ): void {
		if ( '' === $notice ) {
			return;
		}
		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success inline" data-cpms-p2-notice="saved"><p>' . esc_html( 'تنظیمات ذخیره شد.' ) . '</p></div>';

			return;
		}
		$prefix = 'error:';
		$text   = str_starts_with( $notice, $prefix ) ? rawurldecode( substr( $notice, strlen( $prefix ) ) ) : $notice;
		echo '<div class="notice notice-error inline" data-cpms-p2-notice="error"><p>' . esc_html( $text ) . '</p></div>';
	}
}
