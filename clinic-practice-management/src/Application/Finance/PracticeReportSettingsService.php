<?php

declare(strict_types=1);

namespace ClinicCore\Application\Finance;

use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Application\Settings\PracticeSettingsException;
use ClinicCore\Settings\Settings;
use ClinicCore\Bootstrap\App;
use Throwable;

/**
 * «مالی» در تنظیماتِ مطب — مرزهای گزارش/خروجی + نمای فقط‌خواندنیِ مجموع‌های دوره.
 *
 * تصمیمِ مالک (جعبهٔ CPMS-20261224-028): «نوشتن‌های مالی برای مدیر همچنان رد است
 * (مالی برای این نقش فقط‌خواندنی است).» پس در این بسته **هیچ کنترلِ نوشتنیِ مالی
 * ساخته نمی‌شود**: نه قیمتِ خدمت، نه فاکتور، نه پرداخت. آنچه اینجا هست دو چیز است:
 *
 *  ۱. سه مرزِ گزارش‌دهی که **کدِ واقعی پشتشان هست** و هم‌اکنون اعمال می‌شوند:
 *       reports.max_range_days        → ReportService::resolveRange()
 *       reports.export_max_rows       → ExportService (سقفِ ردیفِ خروجی)
 *       reports.export_retention_days → ExportService (مدتِ نگهداریِ فایلِ خروجی)
 *     این‌ها «نوشتنِ مالی» نیستند؛ تنظیمِ per-Clinic هستند و پشتشان `cpms_config`
 *     است، یعنی دقیقاً همان چیزی که مالک به مدیرِ مطب داده است.
 *
 *  ۲. نمای **فقط‌خواندنیِ** مجموع‌های دوره، بدونِ نامِ بیمار — با فراخوانیِ همان
 *     `ReportService::run()` که از پیش نوع‌های `revenue` / `payment_methods` /
 *     `open_balances` را با قراردادِ D-8 (Aggregate⊥Detail، «بدون نام بیمار») دارد.
 *     هیچ پرس‌وجوی تازه‌ای روی فاکتور/پرداخت نوشته نشده است.
 *
 * چرا این تفکیک: `MANAGER_CAPS` (RolesAndCapabilities) هیچ‌یک از
 * cpms_invoice_create / _adjust / _void و cpms_payment_create / _void / _refund را
 * ندارد، پس «مالی فقط‌خواندنی» همین حالا هم برقرار است و تستِ این بسته آن را
 * قفل می‌کند. در مقابل، ویرایشِ فهرستِ خدمات/تعرفه از مسیرِ `/config/services` با
 * `cpms_config` انجام می‌شود و تست‌های سبزِ موجود
 * (`FinanceConfigWriteRoleMatrixTest`) صریحاً مدیر را برای آن **مجاز** می‌دانند؛
 * پس این بسته آن را نمی‌شکند و به‌عنوان یک پرسشِ محصولی گزارش می‌شود.
 */
final class PracticeReportSettingsService {

	/** بیشترین بازهٔ گزارش (روز). */
	public const KEY_MAX_RANGE_DAYS = 'reports.max_range_days';

	/** بیشترین ردیفِ یک خروجی. */
	public const KEY_EXPORT_MAX_ROWS = 'reports.export_max_rows';

	/** مدتِ نگهداریِ فایلِ خروجی (روز). */
	public const KEY_EXPORT_RETENTION_DAYS = 'reports.export_retention_days';

	/** @var array<string, array{0: int, 1: int}> کلید => [کمینه، بیشینه] */
	public const BOUNDS = array(
		self::KEY_MAX_RANGE_DAYS        => array( 1, 366 ),
		self::KEY_EXPORT_MAX_ROWS       => array( 100, 100000 ),
		self::KEY_EXPORT_RETENTION_DAYS => array( 1, 30 ),
	);

	/** نوع‌های گزارشِ تجمیعیِ مجاز در نمای فقط‌خواندنی — بدونِ هیچ نامِ بیماری. */
	public const AGGREGATE_TYPES = array( 'revenue', 'payment_methods', 'open_balances' );

	public function __construct( private readonly Settings $settings ) {
	}

	// ================= اعتبارسنجی =================

	/**
	 * اعتبارسنجیِ خالص — بدونِ DB و بدونِ نوشتن.
	 *
	 * @param array<string, mixed> $input
	 * @return array{values: array<string, int>, errors: array<string, string>}
	 */
	public static function validate( array $input ): array {
		$errors = array();
		$values = array();

		$fields = array(
			'max_range_days'        => self::KEY_MAX_RANGE_DAYS,
			'export_max_rows'       => self::KEY_EXPORT_MAX_ROWS,
			'export_retention_days' => self::KEY_EXPORT_RETENTION_DAYS,
		);

		foreach ( $fields as $field => $key ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$raw = $input[ $field ];
			if ( ! is_scalar( $raw ) || ! is_numeric( (string) $raw ) ) {
				$errors[ $field ] = 'مقدار باید عددی باشد';
				continue;
			}
			$number            = (int) $raw;
			list( $min, $max ) = self::BOUNDS[ $key ];
			if ( $number < $min || $number > $max ) {
				$errors[ $field ] = 'مقدار باید بین ' . $min . ' و ' . $max . ' باشد';
				continue;
			}
			$values[ $key ] = $number;
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	// ================= خواندن =================

	/**
	 * مقدارهای فعلیِ همین مطب، به همراه کرانِ هرکدام برای نمایشِ صادقانه.
	 *
	 * @return array<string, array{value: int, min: int, max: int}>
	 */
	public function current(): array {
		$out = array();
		foreach ( self::BOUNDS as $key => $bound ) {
			$stored      = $this->settings->get( $key );
			$value       = is_numeric( $stored ) ? (int) $stored : (int) ( Settings::DEFAULTS[ $key ] ?? 0 );
			$out[ $key ] = array(
				'value' => $value,
				'min'   => $bound[0],
				'max'   => $bound[1],
			);
		}

		return $out;
	}

	// ================= نوشتن =================

	/**
	 * ذخیرهٔ مرزهای گزارش/خروجیِ همین مطب.
	 *
	 * @param array<string, mixed> $input
	 * @return array{values: array<string, int>, noop: bool}
	 * @throws PracticeSettingsException
	 */
	public function save( int $actor_user_id, int $clinic_id, array $input ): array {
		PracticeSettingsAuthority::assert_may_change( $actor_user_id, $clinic_id );

		$checked = self::validate( $input );
		if ( array() !== $checked['errors'] ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::VALIDATION_FAILED,
				'مقدار واردشده پذیرفته نشد',
				400,
				array( 'fields' => $checked['errors'] )
			);
		}
		if ( array() === $checked['values'] ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::VALIDATION_FAILED,
				'هیچ مقداری برای ذخیره فرستاده نشد',
				400
			);
		}

		$before = array();
		foreach ( array_keys( $checked['values'] ) as $key ) {
			$before[ $key ] = $this->settings->get( $key );
		}

		$this->settings->set_many( $checked['values'], $actor_user_id );

		$noop = true;
		foreach ( $checked['values'] as $key => $value ) {
			if ( $before[ $key ] !== $value ) {
				$noop = false;
			}
		}

		return array(
			'values' => $checked['values'],
			'noop'   => $noop,
		);
	}

	// ================= نمای فقط‌خواندنی =================

	/**
	 * مجموع‌های مالیِ یک دوره، **بدونِ هیچ نامِ بیماری** (D-8).
	 *
	 * هیچ پرس‌وجوی تازه‌ای نوشته نشده: همان `ReportService::run()` فراخوانی می‌شود که
	 * از پیش برای `revenue` / `payment_methods` / `open_balances` تجمیعی است و
	 * `cpms_finance_read` + `cpms_report_read` می‌خواهد — هر دو در `MANAGER_CAPS` هستند.
	 * خروجی فقط عدد و برچسب است؛ نه نام، نه شمارهٔ پرونده، نه شناسهٔ بیمار.
	 *
	 * @return array<string, mixed> در خطا: array{error: string}
	 */
	public function period_totals( int $actor_user_id, string $type, ?string $from = null, ?string $to = null ): array {
		if ( ! in_array( $type, self::AGGREGATE_TYPES, true ) ) {
			return array( 'error' => 'only_aggregate_types' );
		}
		if ( $actor_user_id <= 0 ) {
			return array( 'error' => 'auth_required' );
		}

		try {
			$result = App::reportService()->run( $actor_user_id, $type, $from, $to );
		} catch ( Throwable $e ) {
			return array( 'error' => $e->getMessage() );
		}

		return self::without_patient_identity( $result );
	}

	/**
	 * حذفِ هر کلیدِ هویتی از خروجیِ گزارش — کمینه‌سازیِ داده در مرزِ نمایش.
	 *
	 * ReportService خودش برای این سه نوع نامِ بیمار برنمی‌گرداند؛ این پالایش لایهٔ دوم
	 * است تا اگر روزی ستونی اضافه شد، از این مسیر بیرون نرود.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function without_patient_identity( array $row ): array {
		$forbidden = array(
			'patient_name',
			'patient_id',
			'mrn',
			'national_id',
			'mobile',
			'phone',
			'full_name',
			'first_name',
			'last_name',
		);

		$clean = array();
		foreach ( $row as $key => $value ) {
			if ( in_array( strtolower( (string) $key ), $forbidden, true ) ) {
				continue;
			}
			$clean[ $key ] = is_array( $value ) ? self::without_patient_identity( $value ) : $value;
		}

		return $clean;
	}

	/** نمونهٔ آماده برای یک مطبِ صریح. */
	public static function for_clinic( int $clinic_id ): self {
		return new self( App::settingsFactory()->forClinic( $clinic_id ) );
	}
}
