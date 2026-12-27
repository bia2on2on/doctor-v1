<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinical;

use ClinicCore\Application\Settings\PracticeSettingsAuthority;
use ClinicCore\Application\Settings\PracticeSettingsException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Settings\SettingsFactory;

/**
 * تنظیماتِ «پرونده و فایل‌ها» برای یک مطب — سقفِ حجم و نوع‌های مجاز.
 *
 * دو تصمیمِ مالک (جعبهٔ CPMS-20261224-028) اینجا اجرا می‌شوند:
 *
 *  ۱. «سقفِ آپلود = کوچک‌ترِ مقدارِ مطب و سقفِ میزبان؛ پیام، سقفِ واقعی را نام می‌برد.»
 *     مقدارِ مؤثر همیشه `min(مقدارِ مطب، upload_max_filesize، post_max_size − سربار)` است،
 *     و `effective_max_bytes()` می‌گوید کدام‌یک محدودکننده بوده است.
 *
 *  ۲. «نوع‌های فایل: فقط زیرمجموعهٔ انتخاب‌شده از فهرستِ امنِ موجود.»
 *     سقفِ مطلق همان `MedicalFileService::safe_types()` است (PDF/JPEG/PNG/WebP با
 *     تشخیصِ محتوایی). هیچ مقداری خارج از آن فهرست پذیرفته نمی‌شود — نه در نوشتن و
 *     نه در خواندن؛ بنابراین یک ردیفِ دست‌کاری‌شده در DB هم نمی‌تواند نوعِ تازه‌ای
 *     را فعال کند.
 *
 * پیش‌فرض‌ها عمداً همان رفتارِ امروز‌اند: مطبی که هیچ ردیفی ندارد، سقفِ ۱۰ مگابایت و
 * هر چهار نوعِ مجاز را دارد؛ پس نصب‌های موجود با این تغییر رفتارشان عوض نمی‌شود.
 */
final class PracticeFileSettingsService {

	/** کلیدِ تنظیمِ per-Clinic برای سقفِ حجم. */
	public const KEY_MAX_BYTES = 'files.max_upload_bytes';

	/** کلیدِ تنظیمِ per-Clinic برای نوع‌های مجاز (فهرستِ پسوندها). */
	public const KEY_ALLOWED_TYPES = 'files.allowed_types';

	/** همان پیش‌فرضی که MedicalFileService امروز می‌خواند (بایت). */
	public const DEFAULT_MAX_BYTES = 10485760;

	/** کمترین سقفِ قابل انتخاب برای مطب: ۶۴ کیلوبایت. */
	public const MIN_BYTES = 65536;

	/** بیشترین سقفِ قابل انتخاب برای مطب: ۶۴ مگابایت (بالاتر از آن را میزبان تعیین می‌کند). */
	public const MAX_BYTES = 67108864;

	/**
	 * سربارِ multipart برای یک فایلِ تنها.
	 *
	 * `post_max_size` کلِ بدنهٔ درخواست را می‌سنجد، نه فقط بایت‌های فایل را؛ پس سهمِ
	 * خودِ فایل همیشه کمی کمتر از آن است. ۶۴ کیلوبایت برای هدرهای بخش‌های multipart
	 * و فیلدهای همراه کافی است و عدد را محافظه‌کار نگه می‌دارد.
	 */
	public const POST_OVERHEAD_BYTES = 65536;

	/** @var array<string, string> پسوند => برچسبِ فارسی (ترتیبِ نمایش). */
	public const TYPE_LABELS = array(
		'pdf'  => 'PDF',
		'jpg'  => 'JPEG',
		'png'  => 'PNG',
		'webp' => 'WebP',
	);

	public function __construct( private readonly SettingsFactory $settings_factory ) {
	}

	/** تنظیماتِ همین مطب — از کارخانه، با شناسهٔ صریح. */
	private function settings_for( int $clinic_id ): Settings {
		return $this->settings_factory->forClinic( $clinic_id );
	}

	// ================= سقفِ حجم =================

	/**
	 * سقف‌های میزبان، به بایت.
	 *
	 * `0` در PHP یعنی «بی‌سقف» و null یعنی «قابل خواندن نبود»؛ هر دو یعنی از سمتِ
	 * میزبان محدودیتی اعمال نمی‌شود — عددی اختراع نمی‌شود (رفتارِ خودِ PHP).
	 *
	 * @return array{upload: int|null, post: int|null, effective: int|null}
	 */
	public static function host_limits( ?string $upload_max = null, ?string $post_max = null ): array {
		$raw_upload = null !== $upload_max ? $upload_max : (string) ini_get( 'upload_max_filesize' );
		$raw_post   = null !== $post_max ? $post_max : (string) ini_get( 'post_max_size' );

		$upload = self::parse_ini_bytes( $raw_upload );
		$post   = self::parse_ini_bytes( $raw_post );

		$candidates = array();
		if ( null !== $upload && $upload > 0 ) {
			$candidates[] = $upload;
		}
		if ( null !== $post && $post > 0 ) {
			// سهمِ خودِ فایل از بدنهٔ درخواست، پس از سربارِ multipart.
			$candidates[] = max( 1, $post - self::POST_OVERHEAD_BYTES );
		}

		return array(
			'upload'    => $upload,
			'post'      => $post,
			'effective' => array() === $candidates ? null : min( $candidates ),
		);
	}

	/**
	 * تجزیهٔ یک مقدارِ حجمِ php.ini («2M»، «8M»، «512K»، «0»، «-1»).
	 *
	 * @return int|null بایت؛ null یعنی قابل خواندن نبود؛ 0 یعنی صریحاً بی‌سقف.
	 */
	public static function parse_ini_bytes( string $value ): ?int {
		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( '0' === $trimmed || '-1' === $trimmed ) {
			return 0;
		}

		$unit       = strtolower( substr( $trimmed, -1 ) );
		$number     = $trimmed;
		$multiplier = 1;
		if ( ctype_alpha( $unit ) ) {
			$number     = trim( substr( $trimmed, 0, -1 ) );
			$multiplier = match ( $unit ) {
				'g' => 1024 * 1024 * 1024,
				'm' => 1024 * 1024,
				'k' => 1024,
				default => 0,
			};
			if ( 0 === $multiplier ) {
				return null;
			}
		}
		if ( ! is_numeric( $number ) ) {
			return null;
		}
		$bytes = (int) round( (float) $number * $multiplier );

		return $bytes < 0 ? null : $bytes;
	}

	/**
	 * کوچک‌ترِ مقدارِ مطب و سقفِ میزبان — تابعِ خالص و قابلِ Unit-test.
	 *
	 * @param int      $practice_bytes مقدارِ انتخابیِ مطب
	 * @param int|null $host_effective سقفِ مؤثرِ میزبان (null = نامشخص/بی‌سقف)
	 * @return array{bytes: int, limited_by: string} limited_by: practice | host
	 */
	public static function clamp_to_host( int $practice_bytes, ?int $host_effective ): array {
		$practice = max( 1, $practice_bytes );
		if ( null === $host_effective || $host_effective <= 0 ) {
			return array(
				'bytes'      => $practice,
				'limited_by' => 'practice',
			);
		}
		if ( $host_effective < $practice ) {
			return array(
				'bytes'      => $host_effective,
				'limited_by' => 'host',
			);
		}

		return array(
			'bytes'      => $practice,
			'limited_by' => 'practice',
		);
	}

	/**
	 * مقدارِ خامِ ذخیره‌شدهٔ مطب (بدونِ اعمالِ سقفِ میزبان).
	 *
	 * هر مقدارِ عددیِ ذخیره‌شده همان‌طور که هست خوانده می‌شود و تنها کفِ `۱` دارد —
	 * دقیقاً همان رفتارِ پیشینِ `MedicalFileService`. کران‌های MIN/MAX فقط برای
	 * **ورودیِ تازهٔ مدیر** در `validate()` هستند، نه برای خواندنِ مقدارِ ذخیره‌شده:
	 * اگر اینجا مقداری کوچک‌تر از MIN_bytes «نامعتبر» شمرده و با پیش‌فرض جایگزین
	 * می‌شد، سقفِ کوچک‌ترِ ثبت‌شده (مثلاً ۱۰۲۴ بایت) بی‌صدا نادیده گرفته می‌شد و
	 * فایلِ بزرگ‌تر پذیرفته می‌شد — رگرسیونی که تست‌های موجود گرفتند.
	 */
	public function practice_max_bytes( int $clinic_id ): int {
		$stored = $this->settings_for( $clinic_id )->get( self::KEY_MAX_BYTES, self::DEFAULT_MAX_BYTES );
		if ( ! is_numeric( $stored ) ) {
			return self::DEFAULT_MAX_BYTES;
		}

		return max( 1, (int) $stored );
	}

	/**
	 * سقفِ مؤثرِ آپلودِ این مطب، به همراهِ اینکه کدام محدودکننده بوده است.
	 *
	 * @return array{bytes: int, limited_by: string}
	 */
	public function effective_max_bytes( int $clinic_id, ?int $host_effective = null ): array {
		if ( null === $host_effective ) {
			$host_effective = self::host_limits()['effective'];
		}

		return self::clamp_to_host( $this->practice_max_bytes( $clinic_id ), $host_effective );
	}

	// ================= نوع‌های مجاز =================

	/**
	 * فهرستِ امنِ مطلق — از خودِ سرویسِ فایل‌های پزشکی می‌آید تا یک منبعِ حقیقت بیشتر نباشد.
	 *
	 * @return array<string, string> MIME => پسوند
	 */
	public static function safe_types(): array {
		return MedicalFileService::safe_types();
	}

	/**
	 * نرمال‌سازیِ مقدارِ ذخیره‌شده به زیرمجموعهٔ معتبر — تابعِ خالص و قابلِ Unit-test.
	 *
	 * هر مقداری که در فهرستِ امن نباشد دور ریخته می‌شود؛ اگر هیچ نوعِ معتبری باقی
	 * نمانَد، **کلِ** فهرستِ امن برمی‌گردد (یعنی رفتارِ امروز، نه «هیچ نوعی مجاز نیست»).
	 *
	 * @param mixed $stored مقدارِ خامِ Setting
	 * @return array<string, string> MIME => پسوند، به ترتیبِ فهرستِ امن
	 */
	public static function normalize_type_selection( mixed $stored ): array {
		$safe = self::safe_types();
		if ( ! is_array( $stored ) || array() === $stored ) {
			return $safe;
		}

		$chosen = array();
		foreach ( $stored as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$item = strtolower( trim( $item ) );
			foreach ( $safe as $mime => $extension ) {
				// هم پسوند پذیرفته می‌شود و هم MIMEِ کامل؛ شکلِ ذخیره پسوند است.
				if ( $item === $extension || $item === strtolower( $mime ) ) {
					$chosen[ $mime ] = $extension;
				}
			}
		}

		return array() === $chosen ? $safe : array_intersect_key( $safe, $chosen );
	}

	/**
	 * نوع‌های مجازِ همین مطب — همیشه زیرمجموعهٔ فهرستِ امن.
	 *
	 * @return array<string, string> MIME => پسوند
	 */
	public function allowed_types( int $clinic_id ): array {
		$stored = $this->settings_for( $clinic_id )->get( self::KEY_ALLOWED_TYPES, null );

		return self::normalize_type_selection( $stored );
	}

	/** آیا این MIME برای همین مطب مجاز است؟ */
	public function is_allowed_type( int $clinic_id, string $mime ): bool {
		$allowed = $this->allowed_types( $clinic_id );

		return isset( $allowed[ strtolower( $mime ) ] );
	}

	// ================= نوشتن =================

	/**
	 * اعتبارسنجیِ خالصِ ورودی — بدونِ هیچ نوشتنی و بدونِ DB.
	 *
	 * @param array<string, mixed> $input {max_bytes?: mixed, types?: mixed}
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function validate( array $input ): array {
		$errors = array();
		$values = array();

		if ( array_key_exists( 'max_bytes', $input ) ) {
			$raw = $input['max_bytes'];
			if ( ! is_scalar( $raw ) || ! is_numeric( (string) $raw ) ) {
				$errors['max_bytes'] = 'سقح حجم باید عددی بر حسب بایت باشد';
			} else {
				$bytes = (int) $raw;
				if ( $bytes < self::MIN_BYTES ) {
					$errors['max_bytes'] = 'سقف حجم نباید کمتر از ' . self::format_mb( self::MIN_BYTES ) . ' باشد';
				} elseif ( $bytes > self::MAX_BYTES ) {
					$errors['max_bytes'] = 'سقف حجم نباید بیشتر از ' . self::format_mb( self::MAX_BYTES ) . ' باشد';
				} else {
					$values[ self::KEY_MAX_BYTES ] = $bytes;
				}
			}
		}

		if ( array_key_exists( 'types', $input ) ) {
			$raw    = $input['types'];
			$safe   = self::safe_types();
			$picked = array();
			if ( is_array( $raw ) ) {
				foreach ( $raw as $item ) {
					if ( ! is_string( $item ) ) {
						continue;
					}
					$item = strtolower( trim( $item ) );
					if ( isset( self::TYPE_LABELS[ $item ] ) && in_array( $item, $safe, true ) ) {
						$picked[] = $item;
					}
				}
			}
			$picked = array_values( array_unique( $picked ) );
			if ( array() === $picked ) {
				$errors['types'] = 'دست‌کم یک نوع فایل باید انتخاب شود';
			} else {
				// ترتیبِ ثابت و قابل پیش‌بینی، مستقل از ترتیبِ ارسالِ فرم.
				$ordered = array();
				foreach ( array_keys( self::TYPE_LABELS ) as $extension ) {
					if ( in_array( $extension, $picked, true ) ) {
						$ordered[] = $extension;
					}
				}
				$values[ self::KEY_ALLOWED_TYPES ] = $ordered;
			}
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * ذخیرهٔ تنظیماتِ فایل‌های یک مطب.
	 *
	 * ترتیب عمدی است: اول مجوز (عضویت فعال + CONFIG همان مطب + مجوزِ سه‌مرحله‌ای)،
	 * بعد اعتبارسنجی، و تنها سپس نوشتنِ اتمیک — پس یک درخواستِ نامعتبر یا غیرمجاز
	 * هیچ ردیفی نمی‌نویسد و هیچ Auditی نمی‌سازد.
	 *
	 * @param array<string, mixed> $input {max_bytes?: mixed, types?: mixed}
	 * @return array{values: array<string, mixed>, effective_max_bytes: array{bytes: int, limited_by: string}, allowed_types: array<string, string>, noop: bool}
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

		$settings = $this->settings_for( $clinic_id );
		$before   = array();
		foreach ( array_keys( $checked['values'] ) as $key ) {
			$before[ $key ] = $settings->get( $key );
		}

		$settings->set_many( $checked['values'], $actor_user_id );

		$noop = true;
		foreach ( $checked['values'] as $key => $value ) {
			if ( $before[ $key ] !== $value ) {
				$noop = false;
			}
		}

		return array(
			'values'              => $checked['values'],
			'effective_max_bytes' => $this->effective_max_bytes( $clinic_id ),
			'allowed_types'       => $this->allowed_types( $clinic_id ),
			'noop'                => $noop,
		);
	}

	// ================= نمایش =================

	/**
	 * «۲ مگابایت» — برای پیام‌های فارسی؛ عدد هرگز گرد و پنهان نمی‌شود.
	 *
	 * رقم‌ها فارسی‌اند، همان قراردادی که `PersianDigits` در کلِ محصول دارد
	 * (`fileSizeLabel` در پورتال هم «۱٫۵ مگابایت» برمی‌گرداند). خودِ عدد همان مقدارِ
	 * واقعی است و گرد نمی‌شود.
	 */
	public static function format_mb( int $bytes ): string {
		if ( $bytes >= 1048576 && 0 === $bytes % 1048576 ) {
			return PersianDigits::format_int( (int) ( $bytes / 1048576 ) ) . ' مگابایت';
		}
		if ( $bytes >= 1024 && 0 === $bytes % 1024 ) {
			return PersianDigits::format_int( (int) ( $bytes / 1024 ) ) . ' کیلوبایت';
		}

		return PersianDigits::format_int( $bytes ) . ' بایت';
	}

	/**
	 * پیامِ فارسیِ «سقفِ واقعی» — همان چیزی که مالک خواست در پیام نام برده شود.
	 *
	 * @param array{bytes: int, limited_by: string} $effective
	 */
	public static function limit_message( array $effective ): string {
		$amount = self::format_mb( (int) $effective['bytes'] );
		if ( 'host' === $effective['limited_by'] ) {
			return 'بیشترین حجم مجاز برای هر فایل ' . $amount . ' است؛ این سقف را میزبانِ سامانه تعیین می‌کند.';
		}

		return 'بیشترین حجم مجاز برای هر فایل ' . $amount . ' است.';
	}

	/** نمونهٔ آمادهٔ سرویس با وابستگی‌های پیش‌فرض. */
	public static function create(): self {
		return new self( App::settingsFactory() );
	}
}
