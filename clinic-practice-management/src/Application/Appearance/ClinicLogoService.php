<?php

declare(strict_types=1);

namespace ClinicCore\Application\Appearance;

use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Application\Settings\PracticeSettingsException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\SettingsFactory;

/**
 * «ظاهر» — نشانِ (لوگوی) مطب. تصمیمِ مالک (جعبهٔ CPMS-20261224-028):
 * «ظاهر فقط لوگوی مطب است؛ انتخابِ پوسته به‌عنوان «بدهی» ثبت می‌شود.»
 *
 * دامنه عمداً همین‌قدر کوچک است: یک تصویر برای همین مطب، بدونِ رنگ، بدونِ پوسته،
 * بدونِ CSSِ دلخواه. انتخابِ پوسته/رنگ در همین بسته ساخته **نشده** و به‌عنوان بدهی
 * ثبت شده است (به گزارشِ همین مأموریت نگاه کنید).
 *
 * security-by-reuse: اعتبارسنجی و ذخیرهٔ تصویر عیناً به سرویسِ موجود و آزموده‌شدهٔ
 * `ClinicianPhotoService` سپرده می‌شود — همان خط لوله‌ای که مالک برای عکسِ پزشک
 * پذیرفته است (تصمیمِ D10):
 *   - نوع فقط از **محتوا**: امضای بایتی + `getimagesizefromstring()`؛ نه نامِ فایل و
 *     نه نوعِ اعلام‌شدهٔ مرورگر.
 *   - فقط JPEG / PNG / WebP. SVG عمداً پذیرفته نمی‌شود (سندِ XML با اسکریپتِ درونی،
 *     بردارِ XSS در نمایشِ عمومی).
 *   - بدون GD/Imagick: هیچ بایتی دوباره کُد نمی‌شود.
 *   - نامِ ذخیره تصادفی و بیرون از DocumentRoot؛ DB فقط کلیدِ نسبی را نگه می‌دارد.
 *   - `key_belongs_to()` تضمین می‌کند کلیدِ خوانده‌شده واقعاً مالِ همین مطب است.
 *
 * کران‌های تصویرِ لوگو همان کران‌های همین خط لوله‌اند (۲ مگابایت، ضلع ۱۰۰ تا ۴۰۰۰
 * پیکسل) تا یک سیاستِ تصویرِ دوم و واگرا ساخته نشود.
 *
 * کلید در همان جدولِ تنظیماتِ per-Clinic (`cpms_settings`) نگه داشته می‌شود؛ پس این
 * تغییر **هیچ مهاجرتِ پایگاه داده‌ای ندارد**.
 */
final class ClinicLogoService {

	/** کلیدِ تنظیمِ per-Clinic که کلیدِ نسبیِ تصویر را نگه می‌دارد. */
	public const SETTING_KEY = 'appearance.logo_key';

	/** سقفِ حجم — همان خط لولهٔ تصویرِ موجود. */
	public const MAX_BYTES = ClinicianPhotoService::MAX_BYTES;

	/** @var array<int, string> پسوندهای پذیرفته‌شده، به ترتیبِ نمایش. */
	public const ALLOWED_EXTENSIONS = array( 'jpg', 'png', 'webp' );

	public function __construct(
		private readonly SettingsFactory $settings_factory,
		private readonly ClinicianPhotoService $photos
	) {
	}

	// ================= اعتبارسنجی (بدونِ نوشتن) =================

	/**
	 * بازرسیِ محتوای یک تصویرِ لوگو — خالص و بدونِ هیچ نوشتنی روی دیسک یا DB.
	 *
	 * @return array{extension: string, mime: string, width: int, height: int}|null
	 *         null یعنی «تصویرِ مجاز نیست».
	 */
	public static function inspect( string $bytes ): ?array {
		$info = ClinicianPhotoService::inspect( $bytes );
		if ( null === $info ) {
			return null;
		}
		if ( ! in_array( $info['extension'], self::ALLOWED_EXTENSIONS, true ) ) {
			return null;
		}

		return $info;
	}

	// ================= خواندن =================

	/** کلیدِ نسبیِ ذخیره‌شده برای این مطب، یا '' وقتی لوگویی ثبت نشده است. */
	public function logo_key( int $clinic_id ): string {
		if ( $clinic_id <= 0 ) {
			return '';
		}
		$stored = $this->settings_factory->forClinic( $clinic_id )->get( self::SETTING_KEY, '' );

		return is_string( $stored ) && '' !== $stored ? $stored : '';
	}

	/** آیا این مطب لوگویی ثبت‌شده دارد؟ */
	public function has_logo( int $clinic_id ): bool {
		$key = $this->logo_key( $clinic_id );

		return '' !== $key && ClinicianPhotoService::key_belongs_to( $clinic_id, $key );
	}

	/** بایت‌های لوگو برای نمایش، یا null (نبودِ فایل = ۴۰۴، نه خطا). */
	public function read( int $clinic_id ): ?string {
		$key = $this->logo_key( $clinic_id );
		if ( '' === $key ) {
			return null;
		}

		return $this->photos->read( $clinic_id, $key );
	}

	/** MIMEِ واقعیِ بایت‌ها برای هدرِ پاسخ — از محتوا، نه از ستونِ DB. */
	public static function mime_type( string $bytes ): string {
		return ClinicianPhotoService::mime_type( $bytes );
	}

	// ================= نوشتن =================

	/**
	 * ثبت/جایگزینیِ لوگوی همین مطب.
	 *
	 * ترتیب: مجوز → اعتبارسنجیِ محتوا → ذخیره روی دیسک → نوشتنِ کلید در تنظیمات.
	 * هر شکلی از رد، هیچ فایلی روی دیسک و هیچ ردیفی در تنظیمات باقی نمی‌گذارد.
	 *
	 * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file از $_FILES
	 * @return array{key: string, replaced: bool}
	 * @throws PracticeSettingsException
	 */
	public function save_upload( int $actor_user_id, int $clinic_id, array $file ): array {
		PracticeSettingsAuthority::assert_may_change( $actor_user_id, $clinic_id );

		$stored = $this->photos->store_upload( $clinic_id, $file );
		if ( 'absent' === $stored['status'] ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::VALIDATION_FAILED,
				'فایلی برای بارگذاری دریافت نشد',
				400
			);
		}
		if ( 'stored' !== $stored['status'] ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::VALIDATION_FAILED,
				(string) $stored['error'],
				400
			);
		}

		$new_key  = (string) $stored['key'];
		$previous = $this->logo_key( $clinic_id );

		try {
			$this->settings_factory->forClinic( $clinic_id )->set( self::SETTING_KEY, $new_key, $actor_user_id );
		} catch ( \Throwable ) {
			// کلیدِ تازه روی دیسک نشسته ولی در تنظیمات ثبت نشد: همان فایل برداشته می‌شود
			// تا هیچ بایتِ بی‌صاحب روی دیسک نمانَد (سازگاری با رفتارِ اتمیکِ پروژه).
			$this->photos->delete_key( $clinic_id, $new_key );
			throw PracticeSettingsException::of(
				PracticeSettingsException::STORAGE_FAILED,
				'ثبت نشانِ مطب ممکن نشد',
				500
			);
		}

		// فایلِ قبلی تنها **پس از** ثبتِ موفقِ کلیدِ تازه حذف می‌شود.
		$replaced = '' !== $previous && $previous !== $new_key;
		if ( $replaced ) {
			$this->photos->delete_key( $clinic_id, $previous );
		}

		return array(
			'key'      => $new_key,
			'replaced' => $replaced,
		);
	}

	/**
	 * برداشتنِ لوگوی همین مطب.
	 *
	 * @throws PracticeSettingsException
	 */
	public function remove( int $actor_user_id, int $clinic_id ): bool {
		PracticeSettingsAuthority::assert_may_change( $actor_user_id, $clinic_id );

		$previous = $this->logo_key( $clinic_id );
		if ( '' === $previous ) {
			return false;
		}

		$this->settings_factory->forClinic( $clinic_id )->set( self::SETTING_KEY, '', $actor_user_id );
		$this->photos->delete_key( $clinic_id, $previous );

		return true;
	}

	/** نمونهٔ آماده با وابستگی‌های پیش‌فرض (همان ریشهٔ ذخیرهٔ فایل‌های بالینی). */
	public static function create(): self {
		return new self( App::settingsFactory(), App::clinician_photo_service() );
	}
}
